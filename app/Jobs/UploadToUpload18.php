<?php

namespace App\Jobs;

use App\Enums\ThumbnailStatus;
use App\Enums\VideoStatus;
use App\Events\Video\VideoError;
use App\Helpers\VideoMetadata;
use App\Models\Video;
use App\Services\Upload18Service;
use App\Support\DurationParser;
use App\Support\Upload18\Upload18Error;
use App\Support\Upload18\Upload18Unavailable;
use App\Support\Upload18\UploadClaims;
use App\Support\Upload18\UploadMarker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The server-side fallback upload (AVDBCMS 1.3.0, opt-in with UPLOAD18_ALLOW_SERVER_FALLBACK): the browser sent the file
 * to this site in resumable chunks; this job merges them into one local file, reads the length and makes the thumbnails
 * from it, uploads it to Upload18 from the server (Upload18Service::uploadFile(): direct-to-node pieces, or the origin
 * relay when directupload is refused), then hands the upload to the "never lose a video" machinery as a verified pending
 * draft (UploadClaims::recordServerUpload()), which the scheduler finishes when Upload18 is ready. No in-job polling, so
 * slow transcoding or a node that answered "assembling" without a did can no longer strand the video (MEDIA-6).
 *
 * A passing Upload18 problem never throws the member's upload away (MEDIA-4):
 *  - the merge can be resumed: chunks are appended in order and each one is removed only once its bytes are in the
 *    merged file and recorded (MERGE_CURSOR), so a stopped attempt never loses or doubles a piece, and the disk holds
 *    about one copy of the file at any time (as before);
 *  - the merged file stays until Upload18 has accepted it. An attempt that fails (no answer, 5xx, 429, maintenance, a
 *    key or a setting the owner has to fix) is tried again from it, ATTEMPTS times in all over about six hours
 *    (RETRY_DELAYS, longer when Upload18 asks for it with Retry-After); only an answer no later attempt can change, or
 *    upload data that is gone, fails the draft at once;
 *  - the file is not sent twice: once Upload18 has it, the video names that upload (upload18_vid) before anything else
 *    is written, and nothing after that point can fail the draft; every attempt sends it under the same marker
 *    (stableMarker()), and a later attempt first asks Upload18 whether an earlier one's copy arrived after all (its
 *    answer lost, or the job stopped before writing the did) and hands that copy off instead of sending it again.
 * Only a final failure removes the local copy and marks the draft failed; the member still has the original file.
 */
class UploadToUpload18 implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Attempts in all: the first one and up to nine more, spaced by RETRY_DELAYS (about six hours after the first). */
    public const ATTEMPTS = 10;

    /** Seconds before the next attempt after a failed one, by attempt number; the last value repeats. */
    public const RETRY_DELAYS = [60, 300, 900, 1800, 3600];

    /** The longest wait between two attempts that an Upload18 Retry-After can ask for. */
    private const MAX_RETRY_DELAY = 3600;

    /** Upload18 answers no later attempt can change: the request this server sends is refused as such. */
    private const PERMANENT_ERRORS = ['storage_chunk_too_large', 'invalid_expires_in', 'credential_in_query'];

    /** The merge progress inside the chunk folder: the merged file's name, the last chunk in it and its size so far. */
    private const MERGE_CURSOR = 'merge.json';

    /** RuntimeException code of localFile(): the upload's data is gone or incomplete, so no later attempt can send it. */
    private const DATA_LOST = 4101;

    /** The most time the thumbnails of one upload may take, in seconds (makeFrames()). */
    private const THUMBNAIL_SECONDS = 240;

    public int $timeout = 1800; // 30 minutes (a large upload from the server can be slow)

    public int $tries = self::ATTEMPTS;

    public bool $deleteWhenMissingModels = true;

    public string $folder;

    public Video $video;

    public string $extension;

    public function __construct(string $folder, Video $video, string $extension)
    {
        $this->folder = $folder;
        $this->video = $video;
        $this->extension = $extension;
        $this->onQueue(config('queue.names.uploads', 'uploads'));
    }

    /**
     * The wait before the next attempt when something unexpected stopped this one. An Upload18 problem or a merge that
     * could not be written is handled in handle() itself, which also honours Upload18's Retry-After.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return self::RETRY_DELAYS;
    }

    public function handle(): void
    {
        // An earlier attempt sent the file already (the video names its Upload18 upload): only what that attempt may not
        // have finished is done now, never a second upload.
        if (filled($this->video->upload18_vid)) {
            $this->finishHandOff();

            return;
        }

        // The member deleted the draft before it reached Upload18: nothing to send, only the local copy to remove.
        if ($this->video->trashed()) {
            $this->discardLocalCopy();
            Log::info("UploadToUpload18: video {$this->video->id} was deleted before it reached Upload18; its local copy was removed.");

            return;
        }

        $marker = $this->stableMarker();

        // A later attempt first asks Upload18 whether an earlier one's copy arrived after all (its answer was lost, or the
        // job stopped between the upload and writing the did): that copy is handed off, the file is not sent again.
        if ($this->attempts() > 1) {
            try {
                $landed = app(Upload18Service::class)->findByMarker($marker);
            } catch (Upload18Unavailable $e) {
                Log::warning(sprintf(
                    'UploadToUpload18: attempt %d of %d for video %d could not ask Upload18 whether an earlier attempt arrived: %s',
                    $this->attempts(),
                    self::ATTEMPTS,
                    $this->video->id,
                    $e->getMessage()
                ), $e->error()?->logContext() ?? []);

                $this->retryOrFail($e, false, $e->error()?->retryAfter);

                return;
            }

            if ($landed !== null) {
                $this->video->update(['upload18_vid' => $landed->did]);
                Log::info("UploadToUpload18: an earlier attempt's copy of video {$this->video->id} is on Upload18 (did {$landed->did}); it was not sent again.");
                $this->finishHandOff();

                return;
            }
        }

        try {
            $local = $this->localFile();
        } catch (RuntimeException $e) {
            Log::warning(sprintf(
                'UploadToUpload18: the file of video %d could not be prepared (attempt %d of %d): %s',
                $this->video->id,
                $this->attempts(),
                self::ATTEMPTS,
                $e->getMessage()
            ));

            $this->retryOrFail($e, $e->getCode() === self::DATA_LOST);

            return;
        }

        $seconds = $this->useLocalFile($local);

        // Upload18 gets the file as "<marker>.<ext>" only (ADDENDUM A1: its public feed is searchable by name): the merged
        // file's own name (random characters plus the extension) is handed over for the extension alone, never the
        // member's original file name, which stays the site's title only. The marker is this upload's own on every
        // attempt (stableMarker()), so the relay's Idempotency-Key repeats and a later attempt can find the copy.
        try {
            $result = app(Upload18Service::class)->uploadFile($local['path'], $local['name'], ['size' => $local['size'], 'marker' => $marker]);
        } catch (Upload18Unavailable $e) {
            $error = $e->error();

            Log::warning(sprintf(
                'UploadToUpload18: attempt %d of %d to send video %d to Upload18 failed: %s',
                $this->attempts(),
                self::ATTEMPTS,
                $this->video->id,
                $e->getMessage()
            ), $error?->logContext() ?? []);

            $this->retryOrFail($e, $error !== null && in_array($error->code, self::PERMANENT_ERRORS, true), $error?->retryAfter);

            return;
        }

        $did = is_string($result['did'] ?? null) && $result['did'] !== '' ? $result['did'] : null;
        $marker = (string) ($result['marker'] ?? '');

        if ($did === null && ! UploadMarker::isValid($marker)) {
            // uploadFile() always answers a did or its own valid marker; without either the upload cannot be followed.
            $this->retryOrFail(new RuntimeException("Upload18 accepted video {$this->video->id} without a did or a marker."), true);

            return;
        }

        // The first write once Upload18 has the file: the video names that upload from now on, so no later attempt sends
        // it again ("pending:<marker>" while the node is still assembling it; the scheduler swaps in the real did).
        $this->video->update(['upload18_vid' => $did ?? UploadMarker::pendingDid($marker)]);

        Log::info("UploadToUpload18: video {$this->video->id} was sent to Upload18 (".($did !== null ? "did {$did}" : 'still assembling, no did yet').'); the scheduler finishes it when Upload18 is ready.');

        $this->finishHandOff($local['size'], $seconds !== null ? (float) $seconds : null);
    }

    /**
     * The upload gave up for good: an answer no later attempt can change, upload data that is gone, or every attempt
     * used. The local copy kept for the retries is removed, and a draft Upload18 never received is marked failed (the
     * member still has the original file and can upload it again). A draft an earlier attempt did send is left to the
     * scheduler, which finishes it like any other.
     */
    public function failed(?Throwable $exception = null): void
    {
        Log::error(
            "UploadToUpload18: gave up on video {$this->video->id}: ".($exception?->getMessage() ?? 'no reason given'),
            Upload18Error::fromThrowable($exception)?->logContext() ?? []
        );

        $this->discardLocalCopy();

        if (filled($this->video->upload18_vid) || $this->video->trashed()) {
            return;
        }

        $this->video->update(['status' => VideoStatus::FAILED]);
        VideoError::dispatch($this->video);
    }

    /**
     * After Upload18 has the file: the local copy goes (the length and the thumbnails were read from it before it was
     * sent) and the draft's claim is recorded, so the scheduler finishes it like any other upload. A retry does the same
     * when an earlier attempt sent the file but stopped before this.
     */
    private function finishHandOff(?int $size = null, ?float $duration = null): void
    {
        $claimDid = (string) $this->video->upload18_vid;
        $marker = UploadMarker::fromPendingDid($claimDid);
        $did = $marker === null ? $claimDid : null;

        if ($size === null && (int) $this->video->size > 0) {
            $size = (int) $this->video->size;
        }

        if ($duration === null) {
            $seconds = DurationParser::toSeconds($this->video->getRawOriginal('duration'));
            $duration = $seconds !== null && $seconds > 0 ? (float) $seconds : null;
        }

        $this->discardLocalCopy();

        $state = $this->recordClaim($claimDid, $did, $marker, $size, $duration);

        if ($state === 'taken') {
            // Upload18 answered with a did another draft already holds: this upload cannot be attached, so the draft does
            // not wait for it forever.
            Log::error("UploadToUpload18: Upload18 answered video {$this->video->id} with a did another upload already holds; the draft was marked failed.", ['did' => $did]);
            $this->video->update(['status' => VideoStatus::FAILED]);
            VideoError::dispatch($this->video);

            return;
        }

        if ($state === 'not_now') {
            // Between an update's file swap and its Finish there is no claims table yet: a later attempt records the claim
            // (the file is not sent again).
            if ($this->mayRetry()) {
                $this->release($this->retryDelay(null));

                return;
            }

            Log::error("UploadToUpload18: video {$this->video->id} is on Upload18, but its pending draft could not be recorded, so it is not finished by itself.", ['did' => $did]);
        }
    }

    /**
     * The draft's claim: recorded (now or by an earlier attempt), not possible now (no claims table yet, or the row could
     * not be written), or taken (the did belongs to another upload).
     *
     * @return 'recorded'|'not_now'|'taken'
     */
    private function recordClaim(string $claimDid, ?string $did, ?string $marker, ?int $size, ?float $duration): string
    {
        if (! UploadClaims::available()) {
            return 'not_now';
        }

        $claim = UploadClaims::forDid($claimDid);

        if ($claim === null) {
            UploadClaims::recordServerUpload($this->video, $did, (string) $marker, $size, $duration);
            $claim = UploadClaims::forDid($claimDid);
        }

        if ($claim === null) {
            return 'not_now';
        }

        return (int) $claim->video_id === (int) $this->video->id ? 'recorded' : 'taken';
    }

    /**
     * The marker this upload carries on Upload18 ("<marker>.<ext>", UploadMarker): the same on every attempt, so a later
     * attempt finds a copy an earlier one sent (Upload18Service::findByMarker()) instead of sending the file twice, and
     * the relay's Idempotency-Key repeats. It is derived from the video with the application key, so it cannot be worked
     * out from the video's id alone (a stored name that starts with a marker is what ties an Upload18 video to its upload).
     */
    private function stableMarker(): string
    {
        $key = (string) config('app.key');
        $hash = hash_hmac('sha256', 'upload18-server-upload|'.$this->video->getKey().'|'.$this->video->uuid, $key !== '' ? $key : 'avdbcms-upload18');

        return UploadMarker::PREFIX.substr($hash, 0, UploadMarker::LENGTH - strlen(UploadMarker::PREFIX));
    }

    /** Try again later (the merged file stays for it), or give up when this cannot get better or no attempt is left. */
    private function retryOrFail(Throwable $e, bool $permanent, ?int $retryAfter = null): void
    {
        if ($permanent || ! $this->mayRetry()) {
            $this->fail($e);

            return;
        }

        $this->release($this->retryDelay($retryAfter));
    }

    /** Another attempt is possible: a real queue (the sync driver cannot wait) with attempts left. */
    private function mayRetry(): bool
    {
        return $this->job !== null && ! $this->job instanceof SyncJob && $this->attempts() < self::ATTEMPTS;
    }

    /** The wait before the next attempt: RETRY_DELAYS by attempt, or Upload18's Retry-After when it asks for longer. */
    private function retryDelay(?int $retryAfter): int
    {
        $delay = self::RETRY_DELAYS[min(max(1, $this->attempts()), count(self::RETRY_DELAYS)) - 1];

        if ($retryAfter !== null && $retryAfter > $delay) {
            $delay = min(self::MAX_RETRY_DELAY, $retryAfter);
        }

        return $delay;
    }

    /**
     * The merged file to send: a merge an earlier attempt finished as it is, otherwise the chunks merged now (or the rest
     * of them, after a merge a stopped attempt began).
     *
     * @return array{name: string, path: string, size: int}
     *
     * @throws RuntimeException code DATA_LOST when the upload's data is gone or incomplete; any other code when it could
     *                          not be written now (a later attempt may succeed: a full disk, a file held open elsewhere)
     */
    private function localFile(): array
    {
        $folder = $this->chunkFolder();
        $cursorPath = $folder !== null ? Storage::disk('local')->path($folder.'/'.self::MERGE_CURSOR) : null;
        $cursor = $cursorPath !== null ? $this->readCursor($cursorPath) : null;

        // A merge an earlier attempt finished (the file holds the whole upload and no merge is under way): it is sent as
        // it is. Chunks that arrived again after it (a browser repeating its last request) are strays.
        if ($cursor === null && ($finished = $this->finishedMerge()) !== null) {
            if ($folder !== null) {
                Storage::disk('local')->deleteDirectory($folder);
            }

            return $finished;
        }

        $chunks = $folder !== null ? $this->chunkFiles($folder) : [];

        if ($folder === null || ($chunks === [] && $cursor === null)) {
            throw new RuntimeException("no chunks and no merged file are left for video {$this->video->id}", self::DATA_LOST);
        }

        // A merge record that cannot be read is safe to ignore only while no chunk has been removed yet (the first one is
        // still there): the merge then simply starts again.
        if ($cursor === null && is_file($cursorPath) && ! isset($chunks[1])) {
            throw new RuntimeException("the merge progress of video {$this->video->id} cannot be read", self::DATA_LOST);
        }

        return $this->merge($folder, $chunks, $cursor);
    }

    /**
     * The merged file an earlier attempt finished: the video's file, on disk, with the size the browser declared.
     *
     * @return array{name: string, path: string, size: int}|null
     */
    private function finishedMerge(): ?array
    {
        $name = self::usableFileName($this->video->file);

        if ($name === null) {
            return null;
        }

        $path = Storage::disk('local')->path(Video::VIDEO_FOLDER.'/'.$name);
        clearstatcache(true, $path);
        $size = is_file($path) ? (int) filesize($path) : 0;
        $declared = (int) $this->video->size;

        if ($size <= 0 || ($declared > 0 && $size !== $declared)) {
            return null;
        }

        // Without a declared size a file only counts as finished once no chunk is left to merge.
        if ($declared <= 0 && ($folder = $this->chunkFolder()) !== null && $this->chunkFiles($folder) !== []) {
            return null;
        }

        return ['name' => $name, 'path' => $path, 'size' => $size];
    }

    /**
     * Merge the chunks in order into the video's file. Each chunk is appended and flushed, the progress is recorded, and
     * only then the chunk is removed; a stopped attempt's extra bytes after the last recorded chunk are cut off first.
     *
     * @param  array<int, string>  $chunks  chunk number => storage path, in chunk order
     * @param  array{file: string, chunk: int, bytes: int}|null  $cursor
     * @return array{name: string, path: string, size: int}
     *
     * @throws RuntimeException
     */
    private function merge(string $folder, array $chunks, ?array $cursor): array
    {
        $disk = Storage::disk('local');
        $name = $cursor['file'] ?? self::usableFileName($this->video->file) ?? $this->newFileName();
        $relative = Video::VIDEO_FOLDER.'/'.$name;
        $path = $disk->path($relative);
        $merged = $cursor['chunk'] ?? 0;
        $bytes = $cursor['bytes'] ?? 0;

        // The name is on the video before the first byte, so deleting the draft meanwhile deletes the file too
        // (VideoObserver), and every later attempt finds it.
        if ($this->video->file !== $name) {
            $this->video->update(['file' => $name]);
        }

        // Chunks a stopped attempt had merged and recorded, but not removed yet.
        foreach ($chunks as $number => $chunk) {
            if ($number <= $merged) {
                $disk->delete($chunk);
                unset($chunks[$number]);
            }
        }

        // The rest must follow on without a gap: the site checked that every chunk had arrived before it queued this job.
        $expected = $merged + 1;

        foreach (array_keys($chunks) as $number) {
            if ($number !== $expected) {
                throw new RuntimeException("chunk {$expected} of video {$this->video->id} is missing", self::DATA_LOST);
            }

            $expected++;
        }

        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('the videos folder could not be created');
        }

        $out = @fopen($path, 'c+b');

        if ($out === false) {
            throw new RuntimeException("{$relative} could not be opened for writing");
        }

        try {
            $stat = fstat($out);
            $current = is_array($stat) ? (int) $stat['size'] : 0;

            // The chunks the record lists must still be in the file: a file cut short meanwhile cannot be completed.
            if ($current < $bytes) {
                throw new RuntimeException("the merged file of video {$this->video->id} is shorter than the chunks already merged into it", self::DATA_LOST);
            }

            // Whatever a stopped attempt appended after the last recorded chunk goes; that chunk is still in the folder.
            if (! ftruncate($out, $bytes) || fseek($out, $bytes) !== 0) {
                throw new RuntimeException("{$relative} could not be prepared for the merge");
            }

            foreach ($chunks as $number => $chunk) {
                $bytes += $this->appendChunk($out, $disk->path($chunk), $relative);
                $this->writeCursor($disk->path($folder.'/'.self::MERGE_CURSOR), $name, $number, $bytes);
                $disk->delete($chunk);
            }
        } finally {
            fclose($out);
        }

        clearstatcache(true, $path);
        $size = is_file($path) ? (int) filesize($path) : 0;
        $declared = (int) $this->video->size;

        if ($size <= 0 || $size !== $bytes || ($declared > 0 && $size !== $declared)) {
            throw new RuntimeException("the merged file of video {$this->video->id} has {$size} bytes where {$declared} were uploaded", self::DATA_LOST);
        }

        $disk->deleteDirectory($folder);

        Log::info("UploadToUpload18: merged the upload of video {$this->video->id} (".round($size / 1048576, 1).' MB).');

        return ['name' => $name, 'path' => $path, 'size' => $size];
    }

    /**
     * Append one chunk to the merged file and flush it. Returns its byte count: all of it, or it throws (a short write is
     * a full disk; the chunk stays for the next attempt).
     *
     * @param  resource  $out
     */
    private function appendChunk($out, string $chunkPath, string $relative): int
    {
        clearstatcache(true, $chunkPath);
        $length = @filesize($chunkPath);
        $in = @fopen($chunkPath, 'rb');

        if ($length === false || $in === false) {
            if (is_resource($in)) {
                fclose($in);
            }

            throw new RuntimeException("a chunk of video {$this->video->id} could not be read");
        }

        try {
            $copied = stream_copy_to_stream($in, $out);
        } finally {
            fclose($in);
        }

        if ($copied !== $length || ! fflush($out)) {
            throw new RuntimeException("{$relative} could not be written (is the disk full?)");
        }

        return $copied;
    }

    /** Record the merge progress (a whole new file moved over the old one, so it is never half written). */
    private function writeCursor(string $cursorPath, string $name, int $chunk, int $bytes): void
    {
        $json = json_encode(['file' => $name, 'chunk' => $chunk, 'bytes' => $bytes]);
        $temp = $cursorPath.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (! is_string($json) || @file_put_contents($temp, $json) !== strlen($json) || ! self::moveOver($temp, $cursorPath)) {
            @unlink($temp);

            throw new RuntimeException("the merge progress of video {$this->video->id} could not be recorded");
        }
    }

    /**
     * The merge progress a stopped attempt recorded, or null when there is none or it cannot be read.
     *
     * @return array{file: string, chunk: int, bytes: int}|null
     */
    private function readCursor(string $cursorPath): ?array
    {
        if (! is_file($cursorPath)) {
            return null;
        }

        $raw = @file_get_contents($cursorPath);
        $data = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true) : null;

        if (! is_array($data)) {
            return null;
        }

        $file = self::usableFileName($data['file'] ?? null);
        $chunk = $data['chunk'] ?? null;
        $bytes = $data['bytes'] ?? null;

        if ($file === null || ! is_int($chunk) || $chunk < 1 || ! is_int($bytes) || $bytes < 0) {
            return null;
        }

        return ['file' => $file, 'chunk' => $chunk, 'bytes' => $bytes];
    }

    /**
     * The chunk files of this upload (resumable.js numbers them from 1; the site stores them as 000001.part, ...).
     *
     * @return array<int, string> chunk number => storage path, in chunk order
     */
    private function chunkFiles(string $folder): array
    {
        $chunks = [];

        foreach (Storage::disk('local')->files($folder) as $file) {
            if (preg_match('#(?:^|/)(\d{1,9})\.part$#', $file, $match) === 1) {
                $chunks[(int) $match[1]] = $file;
            }
        }

        ksort($chunks, SORT_NUMERIC);

        return $chunks;
    }

    /**
     * The length, the type and the thumbnails come from the local file, before it is sent (ffprobe / ffmpeg on this
     * server; without them the upload goes on without). Only thumbnails still waiting are made: frames the browser sent
     * meanwhile are kept. They are made here, one after the other, so the local copy can go as soon as Upload18 has the
     * file, whichever queues the site's worker serves.
     *
     * @param  array{name: string, path: string, size: int}  $local
     * @return int|null the length in seconds, when it could be read
     */
    private function useLocalFile(array $local): ?int
    {
        $attributes = [
            'file' => $local['name'],
            'original_mimetype' => $this->mimeType($local['name']),
            'size' => $local['size'],
        ];
        $seconds = null;
        $frames = [];

        try {
            $duration = max(0.0, (float) VideoMetadata::getDuration($local['path']));
            $seconds = $duration > 0 ? (int) round($duration) : null;
            // At 1 second (the frame GenerateThumbnail makes the active one), the middle and the last whole second; a clip
            // of a second or less only has frames at 0.
            $end = max(0, (int) floor($duration) - 1);
            $thumbnails = $this->video->thumbnails()->orderBy('id')->get();

            foreach ([$duration > 1.0 ? 1 : 0, (int) floor($duration / 2), $end] as $index => $time) {
                $thumbnail = $thumbnails->get($index);

                if ($thumbnail !== null && $thumbnail->status === ThumbnailStatus::PENDING) {
                    $frames[] = [$thumbnail, $time];
                }
            }

            if ($seconds !== null) {
                $attributes['duration'] = $seconds;
            }
        } catch (Throwable $e) {
            Log::warning("UploadToUpload18: the length of video {$this->video->id} could not be read from its file (".class_basename($e).'): '.$e->getMessage());
        }

        $this->video->update($attributes);

        if ($frames !== []) {
            $this->makeFrames($frames);
        }

        return $seconds;
    }

    /**
     * Make the waiting thumbnails, one after the other, within THUMBNAIL_SECONDS in all (ffmpeg on a damaged file can
     * hang; here no queue timeout of the thumbnail job stops it): frames left when the time is up are marked failed, as
     * a failed thumbnail job marks them. Then a thumbnail with a picture is the active one whenever any was made.
     *
     * @param  list<array{0: \App\Models\Thumbnail, 1: int}>  $frames
     */
    private function makeFrames(array $frames): void
    {
        $deadline = microtime(true) + self::THUMBNAIL_SECONDS;

        foreach ($frames as [$thumbnail, $time]) {
            $frame = new GenerateThumbnail($thumbnail, $time);

            try {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('no time was left to make this thumbnail');
                }

                $frame->handle();
            } catch (Throwable $e) {
                Log::warning("UploadToUpload18: a thumbnail of video {$this->video->id} could not be made (".class_basename($e).').');
                rescue(fn () => $frame->failed($e), null, false);
            }
        }

        rescue(function (): void {
            $usable = [ThumbnailStatus::GENERATED, ThumbnailStatus::UPLOADED];

            if ($this->video->thumbnails()->where('is_active', true)->whereIn('status', $usable)->exists()) {
                return;
            }

            // None that has a picture is active (the frame at 1 second failed, or the clip is too short for it): the first
            // one that has a picture becomes the active one, alone.
            $first = $this->video->thumbnails()->whereIn('status', $usable)->orderBy('id')->first();

            if ($first !== null) {
                $this->video->thumbnails()->whereKeyNot($first->getKey())->update(['is_active' => false]);
                $first->update(['is_active' => true]);
            }
        }, null, false);
    }

    /** Remove this upload's local data: the merged file, the chunks, and the video's link to the file. */
    private function discardLocalCopy(): void
    {
        $disk = Storage::disk('local');
        $name = self::usableFileName($this->video->file);
        $folder = $this->chunkFolder();

        try {
            if ($name !== null) {
                $disk->delete(Video::VIDEO_FOLDER.'/'.$name);
            }

            if ($folder !== null) {
                $disk->deleteDirectory($folder);
            }
        } catch (Throwable $e) {
            Log::warning("UploadToUpload18: the local copy of video {$this->video->id} could not be removed (".class_basename($e).').');
        }

        if ($this->video->file !== null) {
            $this->video->update(['file' => null]);
        }
    }

    /**
     * The storage folder of this upload's chunks (VideoController::uploadChunk(): "<member id>/<sha256 of the browser's
     * identifier>"), or null when the job names no safe relative folder.
     */
    private function chunkFolder(): ?string
    {
        $folder = trim(str_replace('\\', '/', $this->folder), '/');

        return preg_match('#^[A-Za-z0-9_-]{1,64}(?:/[A-Za-z0-9_-]{1,128})?$#', $folder) === 1
            ? Video::CHUNK_FOLDER.'/'.$folder
            : null;
    }

    /** A fresh name for the merged file: random characters and the upload's extension (lower case, else "mp4"). */
    private function newFileName(): string
    {
        return bin2hex(random_bytes(10)).'.'.UploadMarker::extension('upload.'.$this->extension);
    }

    private function mimeType(string $name): string
    {
        try {
            $type = Storage::disk('local')->mimeType(Video::VIDEO_FOLDER.'/'.$name);
        } catch (Throwable) {
            $type = null;
        }

        return is_string($type) && $type !== '' ? $type : Video::MIMETYPE;
    }

    /** A file name this job may use under videos/: letters, digits, dots, dashes and underscores, no path, no "..". */
    private static function usableFileName(mixed $name): ?string
    {
        return is_string($name) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/', $name) === 1 && ! str_contains($name, '..')
            ? $name
            : null;
    }

    /** Move a file over another; on Windows a rename does not replace a file held open elsewhere, so once more after removing it. */
    private static function moveOver(string $from, string $to): bool
    {
        if (@rename($from, $to)) {
            return true;
        }

        @unlink($to);

        return @rename($from, $to);
    }
}
