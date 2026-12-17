<?php

namespace App\Support\Upload18;

use App\Models\Video;
use App\Support\MediaBinary;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Thumbnails the server makes from a video's own local file, when one is still on disk.
 *
 * AVDBCMS 1.3.0 retired server thumbnails from the Upload18 stream: the playback hosts are behind Cloudflare challenges
 * and the HLS URLs are signed and bound to the viewer's IP, so the server can no longer fetch frames from a remote
 * Upload18 video. Browsers now capture their own frames while uploading. This class therefore only captures frames from a
 * local file still on disk (the server-side fallback keeps the merged file while it works); when there is no local file,
 * it returns nothing ("unavailable") rather than reaching out to Upload18.
 */
final class ServerThumbnails
{
    /**
     * Up to $count JPEG pictures (bytes) from the video's local file, each at most $maxThumbnailBytes; empty when there is
     * no local file on disk or this server cannot run ffmpeg.
     *
     * @return list<string>
     */
    public function generate(Video $video, int $count, int $maxThumbnailBytes): array
    {
        $count = max(1, min(5, $count));
        $relative = $video->file ? Video::VIDEO_FOLDER.'/'.$video->file : null;

        if ($relative === null || ! Storage::disk('local')->exists($relative)) {
            return [];
        }

        if (! MediaBinary::canRunProcesses() || ! MediaBinary::hasFfmpeg()) {
            return [];
        }

        $path = Storage::disk('local')->path($relative);
        $positions = $this->thumbnailPositions($this->probeDuration($path), $count);
        $tempDir = storage_path('app/tmp/server-thumbnails/'.$video->id.'-'.Str::uuid());

        if (! is_dir($tempDir) && ! mkdir($tempDir, 0775, true)) {
            return [];
        }

        $images = [];

        try {
            foreach ($positions as $index => $position) {
                if (count($images) >= $count) {
                    break;
                }

                $output = $tempDir.DIRECTORY_SEPARATOR.'thumb-'.($index + 1).'.jpg';

                if (! $this->captureThumbnail($path, $position, $output)) {
                    continue;
                }

                $imageData = $this->readGeneratedJpeg($output, $maxThumbnailBytes);

                if ($imageData !== null) {
                    $images[] = $imageData;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Server thumbnail capture exception for video '.$video->id.': '.$e->getMessage());
        } finally {
            $this->deleteDirectory($tempDir);
        }

        return $images;
    }

    private function probeDuration(string $path): ?float
    {
        if (! MediaBinary::canRunProcesses() || ! MediaBinary::hasFfprobe()) {
            return null;
        }

        $process = new Process([
            MediaBinary::ffprobe(),
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $path,
        ]);
        $process->setTimeout(60);

        try {
            $process->run();
        } catch (\Throwable) {
            return null;
        }

        if (! $process->isSuccessful()) {
            return null;
        }

        $duration = (float) trim($process->getOutput());

        return $duration > 0 ? $duration : null;
    }

    /** @return list<float> */
    private function thumbnailPositions(?float $duration, int $count): array
    {
        if ($duration === null || $duration <= 1) {
            return array_slice([0.75, 1.5, 2.25, 3.0, 4.0], 0, $count);
        }

        $positions = [];
        $safeDuration = max(1.0, $duration - 0.5);

        for ($i = 1; $i <= $count; $i++) {
            $positions[] = max(0.5, min($safeDuration, $duration * ($i / ($count + 1))));
        }

        return $positions;
    }

    private function captureThumbnail(string $input, float $position, string $output): bool
    {
        if (! MediaBinary::canRunProcesses() || ! MediaBinary::hasFfmpeg()) {
            return false;
        }

        $process = new Process([
            MediaBinary::ffmpeg(),
            '-y',
            '-hide_banner',
            '-loglevel', 'error',
            '-ss', number_format($position, 3, '.', ''),
            '-i', $input,
            '-frames:v', '1',
            '-an',
            '-vf', 'scale=640:-2',
            '-q:v', '3',
            $output,
        ]);
        $process->setTimeout(120);

        try {
            $process->run();
        } catch (\Throwable) {
            return false;
        }

        return $process->isSuccessful() && is_file($output) && filesize($output) > 1024;
    }

    private function readGeneratedJpeg(string $path, int $maxThumbnailBytes): ?string
    {
        $imageData = @file_get_contents($path);

        if (! is_string($imageData) || $imageData === '' || strlen($imageData) > $maxThumbnailBytes || ! str_starts_with($imageData, "\xff\xd8")) {
            return null;
        }

        return $imageData;
    }

    private function deleteDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($path);
    }
}
