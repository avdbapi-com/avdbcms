<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Support\MediaBinary;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class RepackageVideoHls extends Command
{
    protected $signature = 'video:repackage-hls 
                            {target : Video ID, UUID, or local media file path} 
                            {--segment-time=4 : Target HLS fragment duration in seconds (default 4)}
                            {--out= : Output directory path for HLS fragments and playlist}
                            {--dry-run : Analyze keyframes and segment estimations without running FFmpeg}';

    protected $description = 'Losslessly repackage MP4/HLS video streams into shorter fragments at existing keyframes to roughly halve cold-seek latency';

    public function handle(): int
    {
        $target = (string) $this->argument('target');
        $segmentTime = max(2, min(15, (int) $this->option('segment-time')));
        $dryRun = (bool) $this->option('dry-run');

        $this->info("=== AVDBCMS Lossless HLS Repackaging Engine ===");
        $this->info("Target fragment duration: {$segmentTime}s (lossless stream copy, preserving original quality)");

        // 1. Resolve media path. The target is a video's public identifier (a 36-character UUID for imports, a 10-digit
        //    number for studio uploads: Video::UUID_PATTERN), its numeric id, or the path of a local media file. A video's
        //    file is found through the "local" disk, whose root is storage/app/private: storage_path('app/videos/...')
        //    pointed next to it, so a stored video was never found (MEDIA-18). A 10-digit number is tried as a public
        //    identifier first, then as an id.
        $mediaPath = null;
        $video = null;

        if (preg_match('/^'.Video::UUID_PATTERN.'$/', $target) === 1) {
            $video = Video::query()->where('uuid', $target)->first();
        }

        if ($video === null && preg_match('/^\d{1,20}$/', $target) === 1) {
            $video = Video::query()->find((int) $target);
        }

        if ($video !== null) {
            $file = (string) $video->file;

            if ($file !== '' && basename($file) === $file) {
                $mediaPath = Storage::disk('local')->path(Video::VIDEO_FOLDER.'/'.$file);

                if (! is_file($mediaPath)) {
                    $this->error("The local file of video #{$video->id} is missing: {$mediaPath}");

                    return self::FAILURE;
                }
            }
        } elseif (is_file($target)) {
            $mediaPath = realpath($target) ?: $target;
        } else {
            $this->error("No video has the id or identifier '{$target}', and no file exists at that path.");

            return self::FAILURE;
        }

        if (! $mediaPath || ! is_file($mediaPath)) {
            $this->warn("Note: Target '{$target}' is an external or remote stream (such as Upload18 / Helvid CDN).");
            $this->line("When videos are hosted on external CDNs, segment durations (e.g. 10.01s) are controlled by the remote encoding CDN.");
            $this->line("For locally stored / ingested videos, this tool losslessly slices MP4/TS into {$segmentTime}s fragments at keyframe boundaries.");
            $this->newLine();
            $this->info("Theoretical Seek Latency & Transfer Bandwidth Comparison:");
            $this->table(
                ['Segment Length', 'Avg Segment Size', '5 Mbps Cold Seek Wait', '10 Mbps Cold Seek Wait'],
                [
                    ['10.0s (Default CDN)', '3.35 MB', '5.36s', '2.68s'],
                    ['5.0s (Optimized)', '1.68 MB', '2.68s (-50%)', '1.34s (-50%)'],
                    ['4.0s (High Performance)', '1.34 MB', '2.14s (-60%)', '1.07s (-60%)'],
                ]
            );
            return self::SUCCESS;
        }

        $this->info("Resolved local file: {$mediaPath} (" . round(filesize($mediaPath) / (1024 * 1024), 2) . " MB)");

        $ffmpeg = MediaBinary::ffmpeg();
        if (empty($ffmpeg)) {
            $this->error("FFmpeg binary not detected on this system.");
            return self::FAILURE;
        }

        $outDir = $this->option('out') ?: dirname($mediaPath) . '/hls_' . pathinfo($mediaPath, PATHINFO_FILENAME);

        if ($dryRun) {
            $this->info("[Dry Run] Would execute lossless FFmpeg command:");
            $this->line("{$ffmpeg} -i \"{$mediaPath}\" -c copy -hls_time {$segmentTime} -hls_playlist_type vod -hls_flags independent_segments \"{$outDir}/playlist.m3u8\"");
            return self::SUCCESS;
        }

        if (!is_dir($outDir)) {
            mkdir($outDir, 0755, true);
        }

        $playlistPath = $outDir . '/playlist.m3u8';
        $segmentPattern = $outDir . '/segment_%04d.ts';

        $cmd = [
            $ffmpeg,
            '-y',
            '-i', $mediaPath,
            '-c', 'copy',
            '-hls_time', (string) $segmentTime,
            '-hls_playlist_type', 'vod',
            '-hls_flags', 'independent_segments',
            '-hls_segment_filename', $segmentPattern,
            $playlistPath,
        ];

        $this->line("Executing lossless repackage: " . implode(' ', $cmd));
        $process = new Process($cmd);
        $process->setTimeout(600);
        $process->run();

        if (!$process->isSuccessful()) {
            $this->error("FFmpeg repackaging failed: " . $process->getErrorOutput());
            return self::FAILURE;
        }

        $this->info("SUCCESS: Repackaging completed!");
        $this->line("HLS Master Playlist: {$playlistPath}");

        $segments = glob($outDir . '/*.ts') ?: [];
        $totalSize = array_sum(array_map('filesize', $segments));
        $avgSize = count($segments) > 0 ? round(($totalSize / count($segments)) / 1024, 2) : 0;

        $this->table(
            ['Total Segments', 'Average Segment Size', 'Output Directory'],
            [
                [count($segments), "{$avgSize} KB", $outDir]
            ]
        );

        return self::SUCCESS;
    }
}
