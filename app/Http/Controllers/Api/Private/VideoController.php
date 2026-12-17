<?php

namespace App\Http\Controllers\Api\Private;

use App\Data\UploadSettings;
use App\Enums\ThumbnailStatus;
use App\Enums\VideoStatus;
use App\Helpers\Number;
use App\Http\Requests\Video\CompleteUploadRequest;
use App\Http\Requests\Video\FileRequest;
use App\Http\Requests\Video\PendingUploadRequest;
use App\Jobs\UploadToUpload18;
use App\Models\Setting;
use App\Models\Upload18Claim;
use App\Models\Video;
use App\Providers\RouteServiceProvider;
use App\Services\Upload18Service;
use App\Support\Upload18\ClaimRefused;
use App\Support\Upload18\GeneratedThumbnails;
use App\Support\Upload18\NodeUploadSession;
use App\Support\Upload18\Upload18Error;
use App\Support\Upload18\Upload18Item;
use App\Support\Upload18\Upload18Unavailable;
use App\Support\Upload18\UploadClaims;
use App\Support\Upload18\UploadMarker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VideoController
{
    /** Upload configs (each one mints a real Upload18 /directupload URL) a member may ask for per hour (ADDENDUM A2). */
    private const CONFIG_MINTS_PER_HOUR = 30;

    /**
     * MEDIA-15: the draft page polls createStatus() every 10 s (overlapping polls when one is slow) and the upload window
     * polls getUploadStatus(); while Upload18 hangs, every such request that calls it holds a PHP worker for the call's
     * whole timeout, and a small pool stops serving visitors. So a web poll asks Upload18 only when:
     *  - Upload18 did not just fail another web poll (UPLOAD18_DOWN_FLAG, for UPLOAD18_DOWN_SECONDS, or as long as its
     *    Retry-After asked, at most UPLOAD18_DOWN_MAX_SECONDS); meanwhile the poll answers what the site knows;
     *  - for a draft: no other web request is checking a draft right now (WEB_CHECK_LOCK: at most one worker waits on
     *    Upload18 for the draft pages), and this poll won the draft's check with one atomic update that moves its next
     *    check WEB_CHECK_LEASE_SECONDS ahead (an overlapping poll of the same draft finds it not due). The real next
     *    check is written once Upload18 answered (UploadClaims::settle() / waitForUpload18()).
     * The scheduler's finisher is not held back by any of this: it has its own pass (PendingUploadFinisher).
     */
    private const WEB_CHECK_LEASE_SECONDS = 30;

    private const WEB_CHECK_LOCK = 'upload18:web-draft-check';

    private const WEB_CHECK_LOCK_SECONDS = 30;

    private const UPLOAD18_DOWN_FLAG = 'upload18:web-polls-down';

    private const UPLOAD18_DOWN_SECONDS = 30;

    private const UPLOAD18_DOWN_MAX_SECONDS = 300;

    /**
     * The upload session for a member's browser (AVDBCMS 1.3.0, CONTRACT_130 §2). The browser never gets the site's key
     * or a token: the server asks Upload18 for a signed storage-node upload URL (NodeUploadSession) that is not IP-bound
     * and that the browser POSTs the file to directly. One marker is minted per call; the browser sends the file as
     * "<marker>.<ext>" and nothing else (ADDENDUM A1: Upload18's public feed is searchable by name), so the server can
     * always find the upload again (CONTRACT_130 §1). The route's auth, verified-email, upload-permission and quota checks
     * (the "upload" policy) run before this; then a per-member limit of 30 configs per hour (RateLimiter key
     * upload18-config:<user id>, ADDENDUM A2) is checked before anything is minted. Every mint is logged at info level
     * with the member, the node host and the expiry only.
     */
    public function getUploadConfig(): JsonResponse
    {
        if (! config('site.allow_uploads', true)) {
            return $this->uploadConfigError(__('Uploads are currently disabled.'), 'uploads_disabled', 403);
        }

        $rateKey = 'upload18-config:'.(int) Auth::id();

        if (RateLimiter::tooManyAttempts($rateKey, self::CONFIG_MINTS_PER_HOUR)) {
            $retryAfter = max(1, RateLimiter::availableIn($rateKey));

            // The wait can be most of an hour: the member reads how long, in the same words as the shared upload limit
            // (RouteServiceProvider::uploadConfigResponse()), so either refusal of the config reads the same.
            return $this->uploadConfigError(RouteServiceProvider::waitMessage($retryAfter), 'rate_limited', 429, $retryAfter);
        }

        RateLimiter::hit($rateKey, 3600);

        $uploads = $this->uploadSettings();
        $uploadSettings = UploadSettings::fromSettingsArray($uploads, UploadSettings::fromConfig());
        $service = $this->upload18();
        $allowServerFallback = (bool) config('services.upload18.allow_server_fallback', false);

        $base = [
            'marker' => UploadMarker::generate(),
            'file_field' => 'video',
            'config_url' => route('videos.upload18.config', [], false),
            'status_url' => route('videos.upload18.status', [], false),
            // "Never lose a video": where the browser says Upload18 has the whole file (a private pending draft).
            'pending_url' => route('videos.upload18.pending', [], false),
            'server_chunk_url' => $allowServerFallback ? route('videos.upload18.chunk', [], false) : null,
            'server_chunk_size' => min(5 * 1000 * 1000, $uploadSettings->chunkSizeMb * 1000 * 1000),
            'chunk_size_mb' => $uploadSettings->chunkSizeMb,
            'thumbnail_count' => $uploadSettings->thumbnailCount,
        ];

        if (! $service->hasKey()) {
            if ($allowServerFallback) {
                return response()->json($this->serverUploadPayload($base, $uploadSettings->chunkSizeMb));
            }

            return $this->uploadConfigError(
                (new Upload18Error(503, 'missing_api_key'))->memberMessage(),
                'upload18_key',
                503,
            );
        }

        try {
            $session = NodeUploadSession::issue($service, $uploadSettings->chunkSizeMb * 1000 * 1000);
        } catch (Upload18Unavailable $e) {
            return $this->uploadConfigFromError($e, $allowServerFallback, $base, $uploadSettings->chunkSizeMb);
        }

        // ADDENDUM A2: the owner can follow every mint. Only the member, the node's host and the expiry: never the signed
        // URL (its "key" query is a credential), the marker or the API key.
        Log::info('Upload18 node upload URL minted.', [
            'user_id' => (int) Auth::id(),
            'node_host' => $session->nodeHost,
            'expires_at' => $session->expiresAt,
        ]);

        return response()->json($base + [
            'upload_mode' => 'node',
            'upload_url' => $session->uploadUrl,
            'upload_expires_at' => $session->expiresAt,
            'chunk_size' => $session->chunkSize,
            'max_chunk_size' => $session->maxChunkSize,
            'allow_server_fallback' => $allowServerFallback,
            'direct_only' => ! $allowServerFallback,
        ]);
    }

    /** The server-fallback upload config (no node URL): the browser sends resumable chunks to this site. */
    private function serverUploadPayload(array $base, int $chunkSizeMb): array
    {
        return $base + [
            'upload_mode' => 'server',
            'upload_url' => null,
            'upload_expires_at' => null,
            'chunk_size' => $chunkSizeMb * 1000 * 1000,
            'max_chunk_size' => Upload18Service::HARD_CHUNK,
            'allow_server_fallback' => true,
            'direct_only' => false,
        ];
    }

    /**
     * Upload18 would not mint a node URL: fall back to the server path when the owner allowed it, else turn Upload18's
     * reason into a member-safe error (the owner gets the detail in the log).
     */
    private function uploadConfigFromError(Upload18Unavailable $e, bool $allowServerFallback, array $base, int $chunkSizeMb): JsonResponse
    {
        $error = $e->error();

        Log::warning('Upload18 direct upload config failed: '.$e->getMessage(), $error?->logContext() ?? []);

        if ($allowServerFallback) {
            return response()->json($this->serverUploadPayload($base, $chunkSizeMb));
        }

        if ($error !== null && $error->isKeyProblem()) {
            return $this->uploadConfigError($error->memberMessage(), 'upload18_key', 503);
        }

        if ($error !== null && $error->isRetryable()) {
            return $this->uploadConfigError($error->memberMessage(), 'upload18_busy', 503, $error->retryAfter);
        }

        return $this->uploadConfigError(
            __('The video host is not available right now. Please try again in a minute.'),
            'upload18_busy',
            503,
            $error?->retryAfter,
        );
    }

    /** A member-safe upload config error (CONTRACT_130 §2 shape). */
    private function uploadConfigError(string $message, string $code, int $status, ?int $retryAfter = null): JsonResponse
    {
        return response()->json([
            'error' => $message,
            'code' => $code,
            'retry_after' => $retryAfter,
        ], $status);
    }

    /**
     * Fallback path for large uploads: receive browser chunks locally, then
     * let the queue merge the file, upload it to Upload18, and generate thumbnails.
     */
    public function uploadChunk(FileRequest $request): JsonResponse
    {
        if (!config('services.upload18.allow_server_fallback', false) && $this->directUploadAllowed()) {
            return response()->json([
                'message' => __('Server-side video upload is disabled. Please upload directly to Upload18.'),
            ], 410);
        }

        $chunkNumber = $request->integer('resumableChunkNumber');
        $totalChunks = $request->integer('resumableTotalChunks');
        $identifier = $request->string('resumableIdentifier')->value();
        $filename = $request->string('resumableFilename')->value();
        $totalSize = $request->integer('resumableTotalSize');
        $userId = (int) Auth::id();
        $folder = $userId.'/'.hash('sha256', $identifier);
        $chunkPath = Video::CHUNK_FOLDER.'/'.$folder.'/'.str_pad((string) $chunkNumber, 6, '0', STR_PAD_LEFT).'.part';

        $stream = fopen($request->file('file')->getRealPath(), 'rb');

        try {
            Storage::disk('local')->put($chunkPath, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($chunkNumber < $totalChunks) {
            return response()->json([
                'complete' => false,
                'chunk' => $chunkNumber,
                'total' => $totalChunks,
            ]);
        }

        $completionKey = $this->chunkCompletionKey($userId, $identifier);
        $lock = Cache::lock('upload18:chunk-complete:'.$userId.':'.hash('sha256', $identifier), 300);

        if (! $lock->get()) {
            return response()->json([
                'message' => __('This upload is already being finalized. Please retry shortly.'),
            ], 409);
        }

        try {
            $completed = $this->completedChunkUpload($completionKey, $userId);
            if ($completed) {
                return response()->json([
                    'complete' => true,
                    'route' => route('user.videos.create', $completed),
                    'video_id' => $completed->id,
                    'idempotent' => true,
                ]);
            }

            $missingChunks = collect(range(1, $totalChunks))
                ->reject(fn (int $part): bool => Storage::disk('local')->exists(
                    Video::CHUNK_FOLDER.'/'.$folder.'/'.str_pad((string) $part, 6, '0', STR_PAD_LEFT).'.part'
                ));

            if ($missingChunks->isNotEmpty()) {
                return response()->json([
                    'message' => __('Some upload chunks are missing. Please retry the missing chunks.'),
                    'missing_chunks' => $missingChunks->values()->all(),
                ], 409);
            }

            $actualSize = collect(range(1, $totalChunks))
                ->sum(fn (int $part): int => (int) Storage::disk('local')->size(
                    Video::CHUNK_FOLDER.'/'.$folder.'/'.str_pad((string) $part, 6, '0', STR_PAD_LEFT).'.part'
                ));

            if ($actualSize !== $totalSize) {
                return response()->json([
                    'message' => __('The uploaded chunk sizes do not match the declared file size.'),
                ], 422);
            }

            $extension = pathinfo($filename, PATHINFO_EXTENSION) ?: 'mp4';
            $title = Str::replaceLast('.'.$extension, '', $filename);

            $video = Video::create([
                'uuid' => Number::unique(),
                'title' => $title,
                'slug' => Str::slug($title),
                'original_file_name' => $filename,
                'size' => $totalSize,
                'status' => VideoStatus::DRAFT,
                'user_id' => $userId,
            ]);

            for ($i = 0; $i < Video::generatedThumbnailCount(); $i++) {
                $video->thumbnails()->create([
                    'status' => ThumbnailStatus::PENDING,
                    'is_active' => $i === 0,
                ]);
            }

            try {
                $markerWritten = Storage::disk('local')->put($completionKey, json_encode([
                    'video_id' => $video->id,
                    'completed_at' => now()->toIso8601String(),
                ], JSON_THROW_ON_ERROR));

                if (! $markerWritten) {
                    throw new \RuntimeException('Unable to persist upload completion marker.');
                }

                UploadToUpload18::dispatch($folder, $video, $extension);
            } catch (\Throwable $exception) {
                Storage::disk('local')->delete($completionKey);
                $video->thumbnails()->delete();
                $video->delete();
                throw $exception;
            }

            return response()->json([
                'complete' => true,
                'route' => route('user.videos.create', $video),
                'video_id' => $video->id,
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * The processing status of a member's upload (CONTRACT_130 §5). The browser asks by did (the node gave it one) or by
     * marker (the node answered "assembling" without a did). The did is looked up directly with GET /uploadstatus; a marker
     * is resolved to its real did first (only the member who announced it may ask). The 1.2.3 claims rules stay: a did
     * belongs to its first claimant (S09), and the vid is revealed only to that member or a request that already brings it
     * (R1B-027).
     */
    public function getUploadStatus(Request $request): JsonResponse
    {
        if (! $this->directUploadAllowed()) {
            return response()->json([
                'message' => __('Direct Upload18 uploads are restricted. Please log in to upload.'),
            ], 403);
        }

        $request->validate([
            'did' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+$/'],
            'marker' => ['nullable', 'string', 'regex:/^avd[a-f0-9]{16}$/'],
            'vid' => ['nullable', 'string', 'max:160', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);

        if (! $this->upload18()->hasKey()) {
            return response()->json(['error' => __('The video host is not configured yet.')], 503);
        }

        $did = (string) $request->input('did', '');
        $marker = (string) $request->input('marker', '');

        if ($did === '' && UploadMarker::isValid($marker)) {
            return $this->markerStatus($marker);
        }

        if ($did === '') {
            return response()->json(['message' => __('A video id is required.')], 422);
        }

        // Upload18 just failed another web poll: answer at once instead of holding a worker for its timeout (MEDIA-15).
        if ($this->upload18Down()) {
            return response()->json(['error' => __('Video processing status is not available.')], 502);
        }

        try {
            $status = $this->upload18()->uploadStatus($did);
        } catch (Upload18Unavailable $e) {
            $this->markUpload18Down($e->error()?->retryAfter);

            return response()->json(['error' => __('Video processing status is not available.')], 502);
        }

        $item = $status['found'] ? Upload18Item::fromArray($status) : null;
        $expectedVid = (string) $request->input('vid', '');

        if ($expectedVid !== '' && $status['vid'] !== '' && ! hash_equals($status['vid'], $expectedVid)) {
            return response()->json(['error' => __('Upload18 returned a different video ID.')], 409);
        }

        if ($this->ownedByAnother($did, $item, ['vid' => $expectedVid])) {
            return response()->json([
                'message' => __('This Upload18 video is already claimed by another upload session.'),
            ], 403);
        }

        if (! $this->mayKnowVid($did, $item, $status, $expectedVid)) {
            return response()->json(array_merge($status, [
                'ready' => false,
                'vid' => '',
                'play_url' => null,
                'duration_seconds' => null,
            ]));
        }

        if ($status['found']) {
            $claimKey = $this->upload18ClaimKey($did);
            $claimedBy = Cache::get($claimKey);

            if ($claimedBy !== null && (int) $claimedBy !== (int) Auth::id()) {
                return response()->json([
                    'message' => __('This Upload18 video is already claimed by another upload session.'),
                ], 403);
            }

            Cache::add($claimKey, (int) Auth::id(), now()->addMinutes(30));
            Cache::put(
                $this->upload18PendingKey((int) Auth::id(), $did),
                ['vid' => (string) ($status['vid'] ?? '')],
                now()->addMinutes(30)
            );
        }

        return response()->json($status);
    }

    /**
     * The status of an upload the member announced by its marker (the node had no did yet): resolve the marker to its real
     * did if Upload18 lists it now, then answer as a did status; while the did is still unknown, answer "assembling".
     */
    private function markerStatus(string $marker): JsonResponse
    {
        $claim = UploadClaims::markerClaimFor((int) Auth::id(), $marker);

        if ($claim === null) {
            // Only the member who announced the marker may ask; nothing announced yet looks like "still assembling".
            return response()->json($this->assemblingStatus());
        }

        if ($claim->isMarkerClaim()) {
            // Upload18 just failed another web poll: "still assembling" at once (MEDIA-15), as when it does not answer.
            if ($this->upload18Down()) {
                return response()->json($this->assemblingStatus());
            }

            try {
                $claim = app(UploadClaims::class)->resolveMarker($claim);
            } catch (Upload18Unavailable $e) {
                $this->markUpload18Down($e->error()?->retryAfter);

                return response()->json($this->assemblingStatus());
            }

            if ($claim->isMarkerClaim()) {
                return response()->json($this->assemblingStatus());
            }
        }

        if ($claim->state === Upload18Claim::FAILED) {
            return response()->json(array_merge($this->assemblingStatus(), [
                'failed' => true,
                'state' => 'failed',
                'message' => UploadClaims::message((string) ($claim->error ?: 'failed')),
            ]));
        }

        if ($this->upload18Down()) {
            return response()->json($this->assemblingStatus());
        }

        try {
            $status = $this->upload18()->uploadStatus((string) $claim->did);
        } catch (Upload18Unavailable $e) {
            $this->markUpload18Down($e->error()?->retryAfter);

            return response()->json($this->assemblingStatus());
        }

        // The marker proves the upload is this member's, so the vid may be revealed.
        return response()->json($status);
    }

    /** @return array<string, mixed> the "still assembling" status answer (no did yet) */
    private function assemblingStatus(): array
    {
        return [
            'found' => false,
            'ready' => false,
            'failed' => false,
            'did' => '',
            'vid' => '',
            'play_url' => null,
            'state' => 'assembling',
            'pct' => null,
            'eta_s' => null,
            'zt' => '0',
            'duration_seconds' => null,
            'message' => null,
        ];
    }

    /**
     * "Never lose a video": the browser says Upload18 has the whole file (the single-POST answer or the last piece's
     * answer carried did and vid). The site keeps a private pending draft for this member and this did, which it
     * finishes by itself if the page is closed (App\Support\Upload18\UploadClaims). 201 with the draft, 200 when it was
     * kept already, 202 when it could not be kept now (the normal finish still makes the video), 403/409 when this
     * upload is refused (another member's video, a video Upload18 handed back instead of the file, another file).
     */
    public function announceUpload(PendingUploadRequest $request): JsonResponse
    {
        if (! $this->directUploadAllowed()) {
            return response()->json([
                'message' => __('Direct Upload18 uploads are restricted. Please log in to upload.'),
            ], 403);
        }

        $data = $request->validated();

        try {
            $kept = app(UploadClaims::class)->announce(Auth::user(), [
                'did' => (string) ($data['did'] ?? ''),
                'vid' => (string) ($data['vid'] ?? ''),
                'marker' => (string) ($data['marker'] ?? ''),
                'filename' => (string) $data['filename'],
                'size' => (int) $data['size'],
                'duration' => isset($data['file_duration']) && (float) $data['file_duration'] > 0 ? (float) $data['file_duration'] : null,
                'duplicate' => filter_var($data['duplicate'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ]);
        } catch (ClaimRefused $refused) {
            return response()->json($refused->payload(), $refused->status);
        }

        if (! $kept['saved'] || $kept['video'] === null || $kept['claim'] === null) {
            return response()->json(['saved' => false], 202);
        }

        /** @var Upload18Claim $claim */
        $claim = $kept['claim'];

        return response()->json([
            'saved' => true,
            'video_id' => $kept['video']->id,
            'state' => $claim->state,
            'route' => route('user.videos.create', $kept['video']),
        ], $claim->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Called by the browser after upload + polling completes.
     * The browser sends did (Upload18 ID) and vid (embed hash).
     * It finishes the pending draft the browser announced (no second video), or, for a page without one, creates the
     * video as before. Safe to repeat ("Retry finishing").
     */
    public function completeUpload(CompleteUploadRequest $request): JsonResponse
    {
        if (! $this->directUploadAllowed()) {
            return response()->json([
                'message' => __('Direct Upload18 uploads are restricted. Please log in to upload.'),
            ], 403);
        }

        $data = $request->validated();
        $did = (string) $data['did'];
        // "Retry finishing" after the 10-minute wait may carry no vid (the upload answer had none and no status check
        // said "ready"): the member's own kept draft is finished with the vid Upload18 lists; any other finish needs it.
        $vid = (string) ($data['vid'] ?? '');
        $marker = (string) ($data['marker'] ?? '');
        $originalName = $data['filename'];
        $size = (int) $data['size'];
        $fileDuration = isset($data['file_duration']) && (float) $data['file_duration'] > 0 ? (float) $data['file_duration'] : null;
        $user = Auth::user();
        $claims = app(UploadClaims::class);

        $claim = UploadClaims::forDid($did);

        // A node upload the browser is finishing before its marker was resolved to a real did: its draft still holds the
        // "pending:<marker>" placeholder, so it is not found by the did. completeClaim() resolves the marker itself.
        if ($claim === null && UploadMarker::isValid($marker)) {
            $markerClaim = UploadClaims::markerClaimFor((int) $user->id, $marker);

            if ($markerClaim !== null) {
                return $this->completeClaim($markerClaim, $data, $vid, $size, $fileDuration);
            }
        }

        if ($claim !== null && (int) $claim->user_id !== (int) $user->id
            && ! $claims->releaseIfBogus($claim, $claim->verified_at === null ? $claims->lookup($did) : null, ['vid' => $vid, 'size' => $size, 'duration' => $fileDuration])) {
            if ($claim->verified_at !== null || $claim->state !== Upload18Claim::PENDING) {
                return $this->refused(new ClaimRefused(UploadClaims::CLAIMED, 403));
            }

            // Another member's claim that nothing confirms yet, nor this file: decided by the next listing with a size.
            return response()->json([
                'message' => UploadClaims::message(UploadClaims::NOT_READY),
                'code' => UploadClaims::NOT_READY,
            ], 409);
        }

        if ($claim !== null && (int) $claim->user_id === (int) $user->id) {
            return $this->completeClaim($claim->refresh(), $data, $vid, $size, $fileDuration);
        }

        $existing = Video::query()
            ->where('user_id', $user->id)
            ->where(function ($query) use ($did, $vid) {
                $query->where('upload18_vid', $did);

                if ($vid !== '') {
                    $query->orWhere('embed_code', $vid);
                }
            })
            ->first();

        if ($existing) {
            Cache::forget($this->upload18PendingKey((int) $user->id, $did));

            // Only a video that IS this upload (the same did) becomes the member's claim and gets the frames. A video
            // matched by its embed code alone says nothing about the did of this request: it is answered as before
            // 1.2.3 and nothing is recorded, so a member can never take another upload's did this way (S09).
            if ((string) $existing->upload18_vid === $did) {
                UploadClaims::recordExisting($existing, $did);
                $this->attachFramesIfNone($existing, $data['thumbnails'] ?? []);
            }

            return response()->json([
                'route' => route('user.videos.create', $existing),
            ]);
        }

        $pending = Cache::get($this->upload18PendingKey((int) $user->id, $did));
        $claimedBy = Cache::get($this->upload18ClaimKey($did));
        if ($vid === ''
            || ($claimedBy !== null && (int) $claimedBy !== (int) $user->id)
            || ! is_array($pending)
            || ($pending['vid'] ?? '') !== $vid) {
            return response()->json([
                'message' => __('Upload18 status must be checked from this account before finalizing the upload.'),
                'code' => 'status_required',
            ], 409);
        }

        if ($this->uploadWouldExceedStorageLimit($size)) {
            return response()->json([
                'message' => __('Sorry ! Your available video storage is not enough for this file. Upgrade to Premium plan to increase your storage space.'),
                'code' => 'storage',
            ], 403);
        }

        try {
            $remoteStatus = $this->upload18()->uploadStatus($did);
        } catch (Upload18Unavailable) {
            return $this->refused(new ClaimRefused(UploadClaims::UNAVAILABLE, 502));
        }

        $item = $remoteStatus['found'] ? Upload18Item::fromArray($remoteStatus) : null;

        if ($item === null || ! $remoteStatus['found'] || ! $remoteStatus['ready'] || $remoteStatus['vid'] === '' || ! hash_equals($remoteStatus['vid'], $vid)) {
            return response()->json([
                'message' => __('Upload18 has not finished processing this video yet. Please wait and retry.'),
                'code' => UploadClaims::NOT_READY,
                'status' => $remoteStatus,
            ], 409);
        }

        // Never attach an item Upload18 handed back instead of this file, or one of another size or length.
        if (($why = UploadClaims::mismatch($item, $vid, $size, $fileDuration)) !== null) {
            UploadClaims::logRefused($why, $item, $originalName, $size);

            return $this->refused(new ClaimRefused($why, 409));
        }

        $duration = $remoteStatus['duration_seconds']
            ?: (($data['duration_seconds'] ?? null) ?: Upload18Service::durationToSeconds($data['duration'] ?? null));

        $maxDuration = max(1, (int) (config('site.upload_max_duration') ?? 3600));
        if ($duration && $duration > $maxDuration) {
            return response()->json([
                'message' => __('The video duration exceeds the allowed limit.'),
                'code' => UploadClaims::TOO_LONG,
            ], 422);
        }

        try {
            $video = $claims->createFinished(
                $user,
                $did,
                $item,
                $originalName,
                $size,
                $fileDuration,
                $duration ?: null,
                GeneratedThumbnails::fromPayload($data['thumbnails'] ?? [])
            );
        } catch (ClaimRefused $refused) {
            return $this->refused($refused);
        }

        Cache::forget($this->upload18PendingKey((int) $user->id, $did));

        return response()->json([
            'route' => route('user.videos.create', $video),
        ]);
    }

    /**
     * The finish of an upload this member announced: the pending draft gets its embed code now (once; the scheduler may
     * have done it already), with the frames the browser captured.
     */
    private function completeClaim(Upload18Claim $claim, array $data, string $vid, int $size, ?float $fileDuration): JsonResponse
    {
        $user = Auth::user();

        // A marker claim (the node had no did yet): find the real did by the marker before anything else.
        if ($claim->isMarkerClaim()) {
            try {
                $claim = app(UploadClaims::class)->resolveMarker($claim);
            } catch (Upload18Unavailable) {
                return $this->refused(new ClaimRefused(UploadClaims::UNAVAILABLE, 502));
            }

            if ($claim->isMarkerClaim()) {
                return response()->json([
                    'message' => __('Upload18 has not finished processing this video yet. Please wait and retry.'),
                    'code' => UploadClaims::NOT_READY,
                ], 409);
            }
        }

        $did = $claim->did;
        $video = $claim->video_id ? Video::query()->find($claim->video_id) : null;

        if ($claim->state === Upload18Claim::DONE && $video !== null) {
            Cache::forget($this->upload18PendingKey((int) $user->id, $did));
            $this->attachFramesIfNone($video, $data['thumbnails'] ?? []);

            return response()->json(['route' => route('user.videos.create', $video)]);
        }

        if ($claim->state !== Upload18Claim::PENDING) {
            $code = (string) ($claim->error ?: 'failed');

            return response()->json([
                'message' => UploadClaims::message($code),
                'code' => in_array($code, [UploadClaims::DUPLICATE, UploadClaims::MISMATCH, UploadClaims::VID_MISMATCH, UploadClaims::TOO_LONG, UploadClaims::CLAIMED], true) ? $code : 'failed',
            ], 409);
        }

        try {
            $status = $this->upload18()->uploadStatus($did);
        } catch (Upload18Unavailable) {
            return $this->refused(new ClaimRefused(UploadClaims::UNAVAILABLE, 502));
        }

        $item = $status['found'] ? Upload18Item::fromArray($status) : null;
        $remoteStatus = $item?->status() ?? Upload18Service::statusFromVideo(null);

        if ($item === null) {
            return response()->json([
                'message' => __('Upload18 has not finished processing this video yet. Please wait and retry.'),
                'code' => UploadClaims::NOT_READY,
                'status' => $remoteStatus,
            ], 409);
        }

        $declaredVid = filled($claim->vid) ? (string) $claim->vid : $vid;
        $claimSize = $claim->file_size ?: $size;
        $claimDuration = $fileDuration ?? $claim->file_duration;
        $why = UploadClaims::mismatch($item, $declaredVid, $claimSize, $claimDuration);

        if ($why === null && $item->vid !== '' && $vid !== '' && ! hash_equals($item->vid, $vid)) {
            $why = UploadClaims::VID_MISMATCH;
        }

        if ($why !== null) {
            UploadClaims::logRefused($why, $item, (string) ($claim->file_name ?? ''), $claimSize);
            app(UploadClaims::class)->fail($claim, $why, $claim->verified_at === null);

            return $this->refused(new ClaimRefused($why, 409));
        }

        // Upload18 confirms the member's file (size, upload answer's vid, length): kept for good from now on.
        app(UploadClaims::class)->confirm($claim, $item);

        if (! $item->ready()) {
            return response()->json([
                'message' => __('Upload18 has not finished processing this video yet. Please wait and retry.'),
                'code' => UploadClaims::NOT_READY,
                'status' => $remoteStatus,
            ], 409);
        }

        $duration = $item->durationForVideo();
        $maxDuration = max(1, (int) (config('site.upload_max_duration') ?? 3600));

        if ($duration !== null && $duration > $maxDuration) {
            app(UploadClaims::class)->fail($claim, UploadClaims::TOO_LONG);

            return response()->json([
                'message' => __('The video duration exceeds the allowed limit.'),
                'code' => UploadClaims::TOO_LONG,
            ], 422);
        }

        $result = app(UploadClaims::class)->finish($claim, $item, GeneratedThumbnails::fromPayload($data['thumbnails'] ?? []));
        $video = $result['video'];

        if ($video === null) {
            return response()->json([
                'message' => UploadClaims::message('failed'),
                'code' => 'failed',
            ], 409);
        }

        if (! $result['finished']) {
            // The scheduler or the draft's page finished it a moment ago: the browser's frames still count.
            $this->attachFramesIfNone($video, $data['thumbnails'] ?? []);
        }

        Cache::forget($this->upload18PendingKey((int) $user->id, $did));

        return response()->json(['route' => route('user.videos.create', $video)]);
    }

    /** The browser's frames on a video that has no ready thumbnail yet (a repeated finish never replaces chosen ones). */
    private function attachFramesIfNone(Video $video, mixed $rawThumbnails): void
    {
        $images = GeneratedThumbnails::fromPayload($rawThumbnails);

        if ($images !== [] && GeneratedThumbnails::readyCount($video) === 0) {
            GeneratedThumbnails::replace($video, $images, true);
            Upload18Claim::query()->where('video_id', $video->id)->update(['needs_thumbnails' => false]);
        }
    }

    /**
     * Another member holds this did (their claim, or an older video of theirs), unless Upload18's item shows that their
     * unconfirmed claim is not their file ($newcomer: what this member's browser knows of the file).
     *
     * @param  array{vid?: ?string, size?: ?int, duration?: ?float}  $newcomer
     */
    private function ownedByAnother(string $did, ?Upload18Item $item, array $newcomer = []): bool
    {
        $claim = UploadClaims::forDid($did);

        if ($claim === null || (int) $claim->user_id === (int) Auth::id()) {
            return false;
        }

        return ! app(UploadClaims::class)->releaseIfBogus($claim, $item, $newcomer);
    }

    /**
     * Whether the status check may give this member the vid of $did (and its length), R1B-027 (S09 residual; owner-
     * approved 2026-10-27, server side only). Before, it answered the vid of any did among Upload18's newest items that
     * had no claim: an upload made before 1.2.3 that never reached /complete, an announce that never finished, a
     * released claim, a video the owner put on Upload18 directly; with the vid a member could play a video that never
     * became a site video, and the length could stand in for the size check of /pending. Now:
     *  - the request already brings the matching vid (the member's browser got it in Upload18's own upload answer, the
     *    normal case): nothing new is learnt, answered as before;
     *  - the member holds the did: a claim Upload18 confirmed, a finished upload, or a pending claim whose file the item
     *    listed now confirms (the size of /pending, the vid of the upload answer, the length).
     * Anybody else gets no vid until they have gone through /pending with its size check; between an update's file swap
     * and its Finish (no claims table yet) nobody holds a did, so only the first case gets it.
     *
     * @param  array{found: bool, ready: bool, vid: string}  $status
     */
    private function mayKnowVid(string $did, ?Upload18Item $item, array $status, string $expectedVid): bool
    {
        if ($expectedVid !== '' && $status['vid'] !== '' && hash_equals($status['vid'], $expectedVid)) {
            return true;
        }

        // No claims table yet (an update's files are in place, its Finish has not run): nobody holds this did.
        if (! UploadClaims::available()) {
            return false;
        }

        $claim = UploadClaims::forDid($did);

        if ($claim === null || (int) $claim->user_id !== (int) Auth::id()) {
            return false;
        }

        if ($claim->verified_at !== null || $claim->state === Upload18Claim::DONE) {
            return true;
        }

        return $item !== null
            && $claim->state === Upload18Claim::PENDING
            && UploadClaims::mismatch($item, $claim->vid, $claim->file_size, $claim->file_duration) === null
            && UploadClaims::confirms($item, $claim->vid, $claim->file_size, $claim->file_duration);
    }

    private function refused(ClaimRefused $refused): JsonResponse
    {
        return response()->json($refused->payload(), $refused->status);
    }

    private function upload18(): Upload18Service
    {
        return app(Upload18Service::class);
    }

    private function chunkCompletionKey(int $userId, string $identifier): string
    {
        return 'upload-completions/'.$userId.'/'.hash('sha256', $identifier).'.json';
    }

    private function completedChunkUpload(string $completionKey, int $userId): ?Video
    {
        if (! Storage::disk('local')->exists($completionKey)) {
            return null;
        }

        $payload = json_decode((string) Storage::disk('local')->get($completionKey), true);
        $videoId = is_array($payload) ? (int) ($payload['video_id'] ?? 0) : 0;

        if ($videoId <= 0) {
            Storage::disk('local')->delete($completionKey);
            return null;
        }

        $video = Video::query()->where('user_id', $userId)->find($videoId);
        if (! $video) {
            Storage::disk('local')->delete($completionKey);
        }

        return $video;
    }

    private function upload18PendingKey(int $userId, string $did): string
    {
        return 'upload18:pending:'.$userId.':'.hash('sha256', $did);
    }

    private function upload18ClaimKey(string $did): string
    {
        return 'upload18:claim:'.hash('sha256', $did);
    }

    private function directUploadAllowed(): bool
    {
        // Allow all authenticated users with upload capabilities to upload directly to Upload18.
        return Auth::check();
    }

    /**
     * Receive base64-encoded JPEG thumbnail frames captured by the browser.
     * Save them as Thumbnail records for the video. Only real JPEG pictures are kept, decoded and encoded again by
     * this server (security plan S20): anything else is refused.
     */
    public function generateThumbnails(Request $request, Video $video): JsonResponse
    {
        $uploadSettings = UploadSettings::fromConfig();
        $maxThumbnails = $uploadSettings->thumbnailCount;
        $maxThumbnailBytes = $uploadSettings->maxThumbnailBytes();

        $request->validate([
            'thumbnails' => 'required|array|min:1|max:' . $maxThumbnails,
            'thumbnails.*' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail) use ($maxThumbnailBytes): void {
                    if (GeneratedThumbnails::estimatedBytes((string) $value) > $maxThumbnailBytes) {
                        $fail(__('The thumbnail exceeds the configured max thumbnail size.'));
                    }
                },
            ],
        ]);

        $images = [];
        foreach ($request->input('thumbnails') as $base64) {
            $imageData = GeneratedThumbnails::decode((string) $base64, $maxThumbnailBytes);

            if ($imageData === null) {
                throw ValidationException::withMessages([
                    'thumbnails' => __('One or more thumbnails are invalid or exceed the configured max thumbnail size.'),
                ]);
            }

            $images[] = $imageData;
        }

        $generated = GeneratedThumbnails::replace($video, $images, true);

        return response()->json([
            'success' => true,
            'count' => count($generated),
            'data' => $generated,
        ]);
    }

    /**
     * Retired in 1.3.0 (CONTRACT_130 / DESIGN_130 §F): the Upload18 playback hosts are behind Cloudflare challenges and
     * the HLS URLs are signed and bound to the viewer's IP, so the server can no longer capture frames from the stream.
     * Thumbnails are made in the browser while uploading. The route answers 410 so an old client stops asking.
     */
    public function generateServerThumbnails(Request $request, Video $video): JsonResponse
    {
        return response()->json([
            'message' => __('Server thumbnails from the Upload18 stream are no longer available. Thumbnails are made in the browser while uploading.'),
        ], 410);
    }

    /**
     * What the draft's page polls every 10 s. A draft still waiting for Upload18 is checked here too (at most once a
     * minute, like the scheduler), so it is finished while the member looks at it even on a host whose scheduler does
     * not run. Overlapping polls never ask Upload18 twice, and a slow Upload18 never holds more than one worker for the
     * draft pages (leaseDraftCheck(), MEDIA-15).
     */
    public function createStatus(Video $video): JsonResponse
    {
        $claim = UploadClaims::pendingFor($video);
        $failedBecause = null;
        $release = $claim !== null ? $this->leaseDraftCheck($claim) : null;

        if ($claim !== null && $release !== null) {
            $claims = app(UploadClaims::class);

            try {
                // A marker claim (the node had no did yet): find the real did by the marker first, like the scheduler.
                if ($claim->isMarkerClaim()) {
                    $claim = $claims->resolveMarker($claim);
                }

                if ($claim->state === Upload18Claim::PENDING && $claim->isMarkerClaim()) {
                    if ($claims->markerUnresolved($claim) === 'failed') {
                        $failedBecause = UploadClaims::NOT_FOUND;
                    }
                } elseif ($claim->state === Upload18Claim::PENDING) {
                    $status = $this->upload18()->uploadStatus((string) $claim->did);
                    $item = $status['found'] ? Upload18Item::fromArray($status) : null;
                    $claims->settle($claim, $item, $failedBecause);
                }
            } catch (Upload18Unavailable $e) {
                $this->markUpload18Down($e->error()?->retryAfter);
                $claims->waitForUpload18($claim, $e->error()?->retryAfter);
            } catch (\Throwable $e) {
                report($e);
            } finally {
                $release();
            }

            $video->refresh();
        }

        $video->loadMissing('thumbnails');

        $readyThumbnailCount = $video->thumbnails
            ->whereIn('status', [ThumbnailStatus::GENERATED, ThumbnailStatus::UPLOADED])
            ->count();

        $answer = [
            'id' => $video->id,
            'status' => $video->status?->value,
            'is_draft' => (bool) $video->is_draft,
            'is_uploading' => (bool) $video->is_uploading,
            'is_failed' => (bool) $video->is_failed,
            'upload18_pending' => UploadClaims::isProcessing($video),
            'upload18_vid' => $video->upload18_vid,
            'has_embed_code' => filled($video->embed_code),
            'embed_url' => $video->embed_url,
            'uploaded_at' => optional($video->uploaded_at)->toIso8601String(),
            'ready_thumbnail_count' => $readyThumbnailCount,
            'pending_thumbnail_count' => $video->thumbnails
                ->where('status', ThumbnailStatus::PENDING)
                ->count(),
        ];

        // This check failed the draft (Upload18 never finished it, or its video is not the member's file): the page says
        // why and stops asking. Its next check is refused (a failed video cannot be edited).
        if ($video->is_failed) {
            $answer['message'] = UploadClaims::message($failedBecause ?? 'failed');
        }

        return response()->json($answer);
    }

    /**
     * Whether this poll of the draft's page may ask Upload18 about $claim now (MEDIA-15). Null: it may not (Upload18
     * just failed a web poll, the draft is not due, another web request is checking a draft, or an overlapping poll of
     * this draft won its check), and the page gets what the site knows. Otherwise the callback to call once done: it
     * frees the one draft check web requests may run at a time. A cache without locks only loses that last limit; the
     * draft's own atomic lease still lets one poll ask.
     *
     * @return (\Closure(): void)|null
     */
    private function leaseDraftCheck(Upload18Claim $claim): ?\Closure
    {
        if ($this->upload18Down() || ($claim->next_check_at !== null && $claim->next_check_at->isFuture())) {
            return null;
        }

        $lock = null;

        try {
            $lock = Cache::lock(self::WEB_CHECK_LOCK, self::WEB_CHECK_LOCK_SECONDS);

            if (! $lock->get()) {
                return null;
            }
        } catch (\Throwable) {
            $lock = null;
        }

        $release = static function () use ($lock): void {
            try {
                $lock?->release();
            } catch (\Throwable) {
                // The lock expires by itself after WEB_CHECK_LOCK_SECONDS.
            }
        };

        try {
            $leased = Upload18Claim::query()
                ->whereKey($claim->getKey())
                ->where('state', Upload18Claim::PENDING)
                ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
                ->update(['next_check_at' => now()->addSeconds(self::WEB_CHECK_LEASE_SECONDS)]) > 0;
        } catch (\Throwable $e) {
            // The page still gets what the site knows; the scheduler checks the draft.
            report($e);
            $leased = false;
        }

        if (! $leased) {
            $release();

            return null;
        }

        return $release;
    }

    /** Upload18 failed a web poll a moment ago (MEDIA-15): the polls answer what the site knows for now. */
    private function upload18Down(): bool
    {
        try {
            return (bool) Cache::get(self::UPLOAD18_DOWN_FLAG, false);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Remember for a short while that Upload18 failed a web poll: as long as its Retry-After asked, within bounds. */
    private function markUpload18Down(?int $retryAfter): void
    {
        $seconds = max(self::UPLOAD18_DOWN_SECONDS, min(self::UPLOAD18_DOWN_MAX_SECONDS, (int) ($retryAfter ?? 0)));

        try {
            Cache::put(self::UPLOAD18_DOWN_FLAG, true, $seconds);
        } catch (\Throwable) {
            // Without a cache the next poll simply asks Upload18 again.
        }
    }

    public function delete(Video $video): Response
    {
        $video->forceDelete();

        return response()->noContent();
    }

    private function uploadSettings(): array
    {
        return Setting::getGroup('uploads');
    }

    private function uploadWouldExceedStorageLimit(int $incomingBytes): bool
    {
        $user = Auth::user();

        if (!$user || $user->is_premium) {
            return false;
        }

        $maxStorage = config('plans.free.max_videos_storage');

        if ($maxStorage === null) {
            return false;
        }

        return ((int) $user->uploaded_videos_size + $incomingBytes) > (int) $maxStorage;
    }
}
