<?php

namespace App\Support\Upload18;

use App\Models\Upload18Claim;
use App\Services\Upload18Service;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The scheduler's upload18:finish-pending (App\Console\Kernel), started only while there is work.
 *
 * run(), every minute: every pending draft that is due is checked. A claim whose real did is known is looked up directly
 * with GET /uploadstatus?did= (no list scan, no budget of detail calls: each draft gets its own lookup); a marker claim
 * (the node answered "assembling" without a did) is first resolved by searching Upload18 for its file-name marker, then
 * settled. Drafts Upload18 finished get their embed code (UploadClaims::settle()); failed ones are failed with Upload18's
 * reason; a draft Upload18 never lists or never finishes is failed after 24 hours of checks that Upload18 answered.
 *
 * When Upload18 does not answer usefully (no answer, an outage, a rate limit, a refused key), every other lookup of the
 * pass would only wait for the same answer: that draft and every draft of the pass not checked yet wait for the next
 * answer (UploadClaims::waitForUpload18(), with Upload18's Retry-After when it sent one), and the pass stops. So an outage
 * costs one Upload18 call a pass, and it never uses up the 24 hours of any draft due in it (ADDENDUM A9, MEDIA-3), not
 * only of the few a pass reached before. A fault of the site's own while checking one draft (not an answer of Upload18)
 * lets that draft wait the same way, so it neither comes first again in every pass nor uses up its 24 hours.
 * Short and bounded: at most MAX_PER_PASS drafts and $seconds of work, one or two Upload18 calls per draft, no sleeping.
 *
 * Server thumbnails from the Upload18 stream are retired in 1.3.0 (the playback hosts are behind Cloudflare challenges and
 * the HLS URLs are bound to the viewer's IP): thumbnails() does nothing. Browsers still capture their own frames while
 * uploading, exactly as before.
 *
 * Safe while an update is between its file swap and its Finish (no table: no work) and without a saved key (not due).
 */
final class PendingUploadFinisher
{
    public const MAX_PER_PASS = 100;

    public function __construct(
        private readonly Upload18Service $upload18,
        private readonly UploadClaims $claims,
    ) {}

    /** True when a pending draft is due for its check (the minute task's "when"). */
    public static function due(): bool
    {
        if (! UploadClaims::available() || ! app(Upload18Service::class)->hasKey()) {
            return false;
        }

        return Upload18Claim::query()
            ->where('state', Upload18Claim::PENDING)
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->exists();
    }

    /** Server thumbnails from the Upload18 stream are retired in 1.3.0: there is never thumbnail work to do. */
    public static function thumbnailsDue(): bool
    {
        return false;
    }

    /**
     * @return array{due: int, finished: int, waiting: int, failed: int, unavailable: bool}
     */
    public function run(int $seconds = 50): array
    {
        $deadline = microtime(true) + max(5, $seconds);
        $stats = ['due' => 0, 'finished' => 0, 'waiting' => 0, 'failed' => 0, 'unavailable' => false];

        if (! UploadClaims::available() || ! $this->upload18->hasKey()) {
            return $stats;
        }

        $due = Upload18Claim::query()
            ->where('state', Upload18Claim::PENDING)
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->orderBy('next_check_at')
            ->orderBy('id')
            ->limit(self::MAX_PER_PASS)
            ->get()
            ->values();

        $stats['due'] = $due->count();

        foreach ($due as $position => $claim) {
            if (microtime(true) >= $deadline) {
                break;
            }

            try {
                $result = $this->check($claim);
            } catch (Upload18Unavailable $e) {
                $err = $e->error();
                // A site-wide outage — no answer at all, a retryable 5xx / rate limit, or a key/config problem the
                // owner must fix — would hit every other due claim the same way: defer the whole remaining slice and
                // stop the pass (one Upload18 call per pass). An error tied to THIS did only (e.g. a validation code, or
                // a 2xx without a status) must NOT starve the rest: wait just this claim, with a long back-off so it does
                // not sort first again next pass, and carry on with the others.
                if ($err === null || $err->isRetryable() || $err->isKeyProblem()) {
                    $this->waitForUpload18($due->slice($position), $err?->retryAfter);
                    $stats['unavailable'] = true;

                    break;
                }

                Log::warning('Upload18 pending upload '.$claim->getKey().' got a per-item error, deferred: '.$err->summary());
                $this->waitForUpload18([$claim], max(300, (int) ($err->retryAfter ?? 0)));

                continue;
            } catch (Throwable $e) {
                Log::error('Upload18 pending upload '.$claim->getKey().' could not be checked: '.class_basename($e).': '.$e->getMessage());
                $this->waitForUpload18([$claim], null);

                continue;
            }

            if (isset($stats[$result])) {
                $stats[$result]++;
            }
        }

        return $stats;
    }

    /**
     * One pending draft's check. A marker claim is resolved to its real did first (by its file-name marker); then the did
     * is looked up with /uploadstatus and settled. Returns finished / waiting / failed / skipped.
     *
     * @throws Upload18Unavailable
     */
    private function check(Upload18Claim $claim): string
    {
        if ($claim->isMarkerClaim()) {
            $claim = $this->claims->resolveMarker($claim);

            if ($claim->state !== Upload18Claim::PENDING) {
                return $claim->state === Upload18Claim::DONE ? 'finished' : 'failed';
            }

            if ($claim->isMarkerClaim()) {
                return $this->claims->markerUnresolved($claim);
            }
        }

        $status = $this->upload18->uploadStatus((string) $claim->did);
        $item = $status['found'] ? Upload18Item::fromArray($status) : null;

        return $this->claims->settle($claim, $item);
    }

    /**
     * These drafts wait for Upload18's next answer without using up their give-up window (each one on its own, so a
     * database hiccup on one never keeps the others due).
     *
     * @param  iterable<Upload18Claim>  $claims
     */
    private function waitForUpload18(iterable $claims, ?int $retryAfter): void
    {
        foreach ($claims as $claim) {
            try {
                $this->claims->waitForUpload18($claim, $retryAfter);
            } catch (Throwable $e) {
                Log::warning('Upload18 pending upload '.$claim->getKey().' could not be set to wait: '.class_basename($e));
            }
        }
    }

    /** Retired in 1.3.0: server thumbnails from the Upload18 stream are no longer possible. Always does nothing. */
    public function thumbnails(): int
    {
        return 0;
    }
}
