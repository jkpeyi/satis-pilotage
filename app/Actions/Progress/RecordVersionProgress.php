<?php

namespace App\Actions\Progress;

use App\Models\Version;
use App\Models\VersionProgress;
use App\Support\Progress\ProgressMetrics;
use Illuminate\Support\Carbon;

/**
 * Records today's filling of the active versions when it changed since their last row. Called
 * after a request that saved catalog, scope or version sheet data (ProgressRecorder), so the
 * progress follows the input without any scheduled task. A version without progress yet first
 * gets its past reconstructed (ReconstructVersionProgress).
 */
final class RecordVersionProgress
{
    public function __construct(
        private readonly ProgressMetrics $progressMetrics,
        private readonly ReconstructVersionProgress $reconstruct,
    ) {}

    /**
     * @return int versions whose row was written
     */
    public function handle(?Carbon $today = null): int
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $versionIds = Version::query()->active()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($versionIds === []) {
            return 0;
        }

        $latest = VersionProgress::query()
            ->whereIn('version_id', $versionIds)
            ->whereIn('id', VersionProgress::query()->selectRaw('MAX(id)')->groupBy('version_id'))
            ->get()->keyBy('version_id');

        $withoutHistory = array_values(array_diff($versionIds, $latest->keys()->all()));
        if ($withoutHistory !== []) {
            $this->reconstruct->handle($withoutHistory, $today);
            $latest = $latest->union(VersionProgress::query()
                ->whereIn('version_id', $withoutHistory)
                ->whereIn('id', VersionProgress::query()->selectRaw('MAX(id)')->groupBy('version_id'))
                ->get()->keyBy('version_id'));
        }

        $written = 0;
        foreach ($this->progressMetrics->current($versionIds) as $versionId => $metrics) {
            $last = $latest->get($versionId);
            if ($last !== null && $last->completeMetrics() === $metrics) {
                continue;
            }

            VersionProgress::query()->updateOrCreate(
                ['version_id' => $versionId, 'recorded_on' => $today->toDateString()],
                ['metrics' => $metrics, 'reconstructed' => false],
            );
            $written++;
        }

        return $written;
    }
}
