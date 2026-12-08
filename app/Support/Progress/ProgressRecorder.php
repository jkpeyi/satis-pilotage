<?php

namespace App\Support\Progress;

use App\Actions\Progress\RecordVersionProgress;
use Illuminate\Database\Events\QueryExecuted;
use Throwable;

/**
 * Notices the requests that write the data counted by the filling progress, and records the
 * progress once when the request ends. Bulk updates are noticed too, since the SQL is watched
 * rather than model events. A failure is reported, never shown to the user who saved.
 */
final class ProgressRecorder
{
    private const WATCHED = '/^\s*(insert|update|delete)\b.*?\b`?(implementations|repositories|components|environments|modules)`?(\s|$|\()/is';

    private bool $dirty = false;

    public function __construct(private readonly RecordVersionProgress $recordVersionProgress) {}

    public function notice(QueryExecuted $query): void
    {
        if (! $this->dirty && preg_match(self::WATCHED, $query->sql) === 1) {
            $this->dirty = true;
        }
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    public function flush(): void
    {
        if (! $this->dirty) {
            return;
        }
        $this->dirty = false;

        try {
            $this->recordVersionProgress->handle();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
