<?php

namespace App\Support\Upload18;

use RuntimeException;
use Throwable;

/**
 * Upload18 did not give a usable answer (no connection, an HTTP error, an empty or non-JSON body). Its message names
 * the HTTP status and Upload18's error code at most: never a key, a token or a member's data. When Upload18 answered an
 * error, error() carries it (App\Support\Upload18\Upload18Error: code, client IP, request id, Retry-After) so callers can
 * tell the owner what to do.
 */
final class Upload18Unavailable extends RuntimeException
{
    private ?Upload18Error $error = null;

    public static function withError(string $message, ?Upload18Error $error, ?Throwable $previous = null): self
    {
        $exception = new self($message.($error !== null ? ' ('.$error->summary().')' : ''), 0, $previous);
        $exception->error = $error;

        return $exception;
    }

    public function error(): ?Upload18Error
    {
        return $this->error;
    }
}
