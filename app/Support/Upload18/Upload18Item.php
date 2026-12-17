<?php

namespace App\Support\Upload18;

use App\Support\DurationParser;

/**
 * One video of the Upload18 account as GET /myvideo, /getvideodetail or GET /uploadstatus returns it (API v2.2), read
 * defensively: Upload18 sends its numbers as numbers or strings, uploadstatus gives a state word instead of zt, and older
 * answers lack some fields.
 *
 *  - did: Upload18's document id ("id"), what an upload answers as "did";
 *  - vid: the embed hash, empty until Upload18 made it;
 *  - zt / state: 0/queued pending, 1/processing|reencoding converting, 2/ready done, 3/failed (zt 3 and state "failed"
 *    are the new failure signal of v2.2); zt is derived from the state word when only the word is given;
 *  - sizeBytes: the stored file's size in bytes (equals the uploaded file's size), null when not given (uploadstatus
 *    does not return it);
 *  - durationSeconds: the length (duration_seconds, else the "1:58:09" text), null when not known yet;
 *  - playUrl: the anonymous playback address (play_url); its host is the current playback domain (Upload18Playback);
 *  - duplicate: Upload18 says this is an item it already had (duplicate = 1) instead of a new one.
 */
final class Upload18Item
{
    public function __construct(
        public readonly string $did,
        public readonly string $vid,
        public readonly string $zt,
        public readonly ?int $sizeBytes,
        public readonly ?float $durationSeconds,
        public readonly bool $duplicate,
        public readonly mixed $duration = null,
        public readonly string $state = '',
        public readonly ?string $playUrl = null,
    ) {}

    /** The item of an Upload18 answer, or null when it carries no id. */
    public static function fromArray(mixed $item): ?self
    {
        if (! is_array($item)) {
            return null;
        }

        $did = self::text($item['id'] ?? $item['did'] ?? null);

        if ($did === '') {
            return null;
        }

        $state = strtolower(self::text($item['state'] ?? $item['processing_status'] ?? null));
        $zt = self::text($item['zt'] ?? null);

        if ($zt === '' && $state !== '') {
            $zt = self::ztFromState($state);
        }

        $playUrl = is_string($item['play_url'] ?? null) && trim($item['play_url']) !== '' ? trim($item['play_url']) : null;

        return new self(
            did: $did,
            vid: self::text($item['vid'] ?? null),
            zt: $zt !== '' ? $zt : '0',
            sizeBytes: self::bytes($item),
            durationSeconds: self::seconds($item),
            duplicate: self::flag($item['duplicate'] ?? null),
            duration: $item['duration'] ?? null,
            state: $state,
            playUrl: $playUrl,
        );
    }

    /** The zt number (API v2.1) of a v2.2 state word; "0" (pending) for an unknown word. */
    public static function ztFromState(string $state): string
    {
        return match (strtolower(trim($state))) {
            'ready', 'done', 'finished', 'success', 'complete', 'completed' => '2',
            'failed', 'error', 'failure' => '3',
            'processing', 'reencoding', 're-encoding', 'transcoding', 'converting', 'encoding' => '1',
            default => '0',
        };
    }

    public function ready(): bool
    {
        return $this->vid !== '' && ($this->zt === '2' || $this->state === 'ready');
    }

    /** Upload18 could not process the file (state "failed" / zt 3). */
    public function failed(): bool
    {
        return $this->zt === '3' || $this->state === 'failed' || $this->state === 'error';
    }

    /** The length for the videos table (whole seconds), null when Upload18 does not know it yet. */
    public function durationForVideo(): ?int
    {
        return $this->durationSeconds !== null ? max(1, (int) round($this->durationSeconds)) : null;
    }

    /**
     * The status answer the upload page reads.
     *
     * @return array{found: bool, ready: bool, failed: bool, vid: string, zt: string, state: string, duration: mixed, duration_seconds: int|null, play_url: ?string}
     */
    public function status(): array
    {
        return [
            'found' => true,
            'ready' => $this->ready(),
            'failed' => $this->failed(),
            'vid' => $this->vid,
            'zt' => $this->zt,
            'state' => $this->state !== '' ? $this->state : ($this->ready() ? 'ready' : ($this->failed() ? 'failed' : 'processing')),
            'duration' => $this->duration,
            'duration_seconds' => DurationParser::toSeconds($this->duration) ?? $this->durationForVideo(),
            'play_url' => $this->playUrl,
        ];
    }

    /**
     * Upload18's answers say yes as 1, "1", true or "true"; anything else (0, missing) is no.
     */
    public static function flag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes'], true);
    }

    private static function text(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value) && floor($value) === $value) {
            return (string) (int) $value;
        }

        return is_string($value) ? trim($value) : '';
    }

    private static function bytes(array $item): ?int
    {
        foreach (['size_bytes', 'filesize', 'file_size', 'size'] as $field) {
            $value = $item[$field] ?? null;

            // "size" may be a text such as "3.16 MB" on some answers: only a whole number of bytes counts.
            if (is_int($value) && $value > 0) {
                return $value;
            }

            if (is_string($value) && preg_match('/^\d{1,18}$/', trim($value)) === 1 && (int) trim($value) > 0) {
                return (int) trim($value);
            }

            if (is_float($value) && $value > 0 && floor($value) === $value) {
                return (int) $value;
            }
        }

        return null;
    }

    private static function seconds(array $item): ?float
    {
        $value = $item['duration_seconds'] ?? null;

        if (is_numeric($value) && (float) $value > 0) {
            return (float) $value;
        }

        $parsed = DurationParser::toSeconds($item['duration'] ?? null);

        return $parsed !== null && $parsed > 0 ? (float) $parsed : null;
    }
}
