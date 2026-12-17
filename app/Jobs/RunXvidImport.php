<?php

namespace App\Jobs;

use App\Models\XvidImportRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class RunXvidImport implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 7200; // 2 hours
    public int $tries = 1;
    public int $backoff = 30;
    public bool $deleteWhenMissingModels = true;
    public int $runId;

    public function __construct(int $runId)
    {
        $this->runId = $runId;
        $this->onQueue((string) (config('site.avdb_import_queue') ?: config('queue.names.default', 'default')));
    }

    public function uniqueId(): string
    {
        return 'xvid-import:' . $this->runId;
    }

    public function middleware(): array
    {
        return [
            // The overlap lock must outlive the whole job, or it could expire mid-import and let a second import run
            // concurrently (IMPORTERS-11). Keep it at least as long as the job timeout.
            (new WithoutOverlapping('xvid-import'))
                ->expireAfter($this->timeout)
                ->dontRelease(),
        ];
    }

    public function handle(): void
    {
        $run = XvidImportRun::query()->find($this->runId);
        if (! $run) {
            Log::warning("RunXvidImport: run {$this->runId} not found; job skipped.");
            return;
        }

        if ($run->status !== 'queued') {
            Log::info("RunXvidImport: run {$this->runId} is '{$run->status}', so the queued job was skipped.");
            return;
        }

        $run->appendLog('Queue worker picked up XVIDAPI import run.');

        try {
            Artisan::call('xvid:import', ['--run-id' => $this->runId]);
        } catch (Throwable $e) {
            $this->markFailed($run, $e);
            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        $run = XvidImportRun::query()->find($this->runId);
        if (! $run) {
            return;
        }

        // A long import can run past the queue connection's retry_after, so a second worker re-reserves the job and the
        // queue reports it failed (MaxAttemptsExceeded) while the first worker is still importing (IMPORTERS-11). Do not
        // flip a run that is still making progress to 'failed': the running worker finishes it, and the re-reserved copy
        // sees the run is no longer 'queued' and skips. A truly stalled run is settled here.
        if ($this->runStillProgressing($run)) {
            return;
        }

        $this->markFailed($run, $exception);
    }

    /** True when the run is still active and reported progress recently, so a queue "failed" callback is a spurious
     *  re-reservation of a still-running import rather than a real failure. */
    private function runStillProgressing(XvidImportRun $run): bool
    {
        if (! in_array($run->status, ['queued', 'starting', 'running'], true)) {
            return false;
        }

        $lastProgressAt = $run->updated_at ?: $run->started_at ?: $run->created_at;

        return $lastProgressAt !== null && $lastProgressAt->gt(now()->subMinutes(10));
    }

    private function markFailed(XvidImportRun $run, Throwable $e): void
    {
        if (in_array($run->status, ['finished', 'failed', 'cancelled'], true)) {
            return;
        }

        $message = Str::limit($e->getMessage(), 450);
        $run->forceFill([
            'status' => 'failed',
            'message' => $message,
            'finished_at' => now(),
        ])->save();
        $run->appendLog("Queue worker failed: {$e->getMessage()}");
    }
}
