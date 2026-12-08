<?php

namespace App\Queries;

use App\Actions\Progress\ReconstructVersionProgress;
use App\Enums\VersionStatus;
use App\Models\Version;
use App\Models\VersionProgress;
use App\Support\Progress\ProgressMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Filling of the versions for the dashboard and the version page: current counters (always
 * computed live) and their progression since the beginning (version_progress rows).
 */
final class VersionFilling
{
    public function __construct(
        private readonly ProgressMetrics $progressMetrics,
        private readonly ReconstructVersionProgress $reconstruct,
    ) {}

    /**
     * Customer versions in service: a baseline, a perspective or a retired version is left out.
     *
     * @return Collection<int, Version>
     */
    public function inService(): Collection
    {
        return Version::query()->active()
            ->whereIn('status', [VersionStatus::InProduction->value, VersionStatus::InTesting->value])
            ->whereNotNull('customer_id')
            ->with(['product', 'customer'])
            ->get()
            ->sortBy(fn (Version $version): string => $version->product->name."\0".$version->name)
            ->values();
    }

    /**
     * @param  Collection<int, Version>  $versions
     * @return array<int, array{metrics: array<string, int>, history: list<array{day: string, metrics: array<string, int>, reconstructed: bool}>}>
     */
    public function forVersions(Collection $versions): array
    {
        $ids = $versions->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $current = $this->progressMetrics->current($ids);

        // The past of a version nobody saved since delivery is reconstructed at its first display.
        $withoutHistory = array_values(array_diff($ids, VersionProgress::query()->whereIn('version_id', $ids)->distinct()->pluck('version_id')->map(fn ($id): int => (int) $id)->all()));
        if ($withoutHistory !== []) {
            $this->reconstruct->handle($withoutHistory);
        }

        $rows = VersionProgress::query()->whereIn('version_id', $ids)->orderBy('recorded_on')->get()->groupBy('version_id');
        $today = Carbon::today()->toDateString();

        $result = [];
        foreach ($ids as $id) {
            $history = $rows->get($id, collect())
                ->map(fn (VersionProgress $row): array => ['day' => $row->recorded_on->toDateString(), 'metrics' => $row->completeMetrics(), 'reconstructed' => $row->reconstructed])
                ->filter(fn (array $point): bool => $point['day'] < $today)
                ->values()->all();
            // Today is always the live state.
            $history[] = ['day' => $today, 'metrics' => $current[$id], 'reconstructed' => false];

            $result[$id] = ['metrics' => $current[$id], 'history' => $history];
        }

        return $result;
    }

    /**
     * Totals over the three kinds of items.
     *
     * @param  array<string, int>  $metrics
     * @return array{items: int, assessed: int, described: int, verified: int}
     */
    public static function items(array $metrics): array
    {
        $totals = ['items' => 0, 'assessed' => 0, 'described' => 0, 'verified' => 0];
        foreach (ProgressMetrics::KINDS as $kind) {
            $totals['items'] += $metrics[$kind] ?? 0;
            foreach (['assessed', 'described', 'verified'] as $state) {
                $totals[$state] += $metrics[$kind.'_'.$state] ?? 0;
            }
        }

        return $totals;
    }

    public static function percent(int $part, int $total): int
    {
        return $total > 0 ? (int) floor($part * 100 / $total) : 0;
    }

    /**
     * Filling per top-level module of the catalog: a submodule and a feature count under the
     * root of their (main) module.
     *
     * @return list<array{module: string, items: int, assessed: int, described: int, verified: int}>
     */
    public function byModule(Version $version): array
    {
        $parents = DB::table('modules')->pluck('parent_id', 'id');
        $names = DB::table('modules')->pluck('name', 'id');
        $root = function (int $moduleId) use ($parents): int {
            $seen = [];
            while (($parent = $parents[$moduleId] ?? null) !== null && ! isset($seen[$moduleId])) {
                $seen[$moduleId] = true;
                $moduleId = (int) $parent;
            }

            return $moduleId;
        };

        $rows = DB::table('implementations')
            ->leftJoin('features', 'features.id', '=', 'implementations.feature_id')
            ->where('implementations.version_id', $version->id)
            ->whereNull('implementations.archived_at')
            ->get(['implementations.module_id', 'features.module_id as feature_module_id', 'implementations.status', 'implementations.deviation', 'implementations.verification_status']);

        $modules = [];
        foreach ($rows as $row) {
            $moduleId = $row->module_id ?? $row->feature_module_id;
            if ($moduleId === null) {
                continue;
            }
            $key = $root((int) $moduleId);
            $modules[$key] ??= ['module' => (string) ($names[$key] ?? '—'), 'items' => 0, 'assessed' => 0, 'described' => 0, 'verified' => 0];
            $modules[$key]['items']++;
            $modules[$key]['assessed'] += $row->status !== 'unknown' ? 1 : 0;
            $modules[$key]['described'] += trim((string) $row->deviation) !== '' ? 1 : 0;
            $modules[$key]['verified'] += $row->verification_status === 'verified' ? 1 : 0;
        }

        usort($modules, fn (array $a, array $b): int => strcasecmp($a['module'], $b['module']));

        return $modules;
    }
}
