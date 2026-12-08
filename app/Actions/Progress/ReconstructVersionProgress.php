<?php

namespace App\Actions\Progress;

use App\Models\VersionProgress;
use App\Support\Progress\ProgressMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds the past filling of versions that have no progress yet, from what the application
 * already holds: the status history (exact), the creation and archiving dates of implementations,
 * repositories, components and environments (exact), and the last modification date of the
 * descriptions, stacks and technologies, and the verification date (approximate: a value is counted
 * from its last change). One row per day where something changed, before today; rows are marked
 * `reconstructed`.
 */
final class ReconstructVersionProgress
{
    /**
     * @param  list<int>  $versionIds
     * @return int rows written
     */
    public function handle(array $versionIds, ?Carbon $today = null): int
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $written = 0;

        $implementations = DB::table('implementations')
            ->leftJoin('modules', 'modules.id', '=', 'implementations.module_id')
            ->whereIn('implementations.version_id', $versionIds)
            ->get([
                'implementations.id', 'implementations.version_id', 'implementations.feature_id', 'modules.parent_id',
                'implementations.status', 'implementations.deviation', 'implementations.verification_status', 'implementations.verified_at',
                'implementations.created_at', 'implementations.updated_at', 'implementations.archived_at',
            ])->groupBy('version_id');

        $changes = DB::table('implementation_status_changes')
            ->whereIn('implementation_id', $implementations->flatten()->pluck('id'))
            ->orderBy('created_at')->orderBy('id')
            ->get(['implementation_id', 'from_status', 'to_status', 'created_at'])
            ->groupBy('implementation_id');

        $sheet = fn (string $table, array $columns): Collection => DB::table($table)->whereIn('version_id', $versionIds)
            ->get(['version_id', 'created_at', 'updated_at', 'archived_at', ...$columns])->groupBy('version_id');
        $repositories = $sheet('repositories', ['stack']);
        $components = $sheet('components', ['technology', 'technology_version']);
        $environments = $sheet('environments', ['type']);

        foreach ($versionIds as $versionId) {
            $items = $implementations->get($versionId, collect());
            $repos = $repositories->get($versionId, collect());
            $comps = $components->get($versionId, collect());
            $envs = $environments->get($versionId, collect());

            $days = $this->days([...$items->all(), ...$repos->all(), ...$comps->all(), ...$envs->all()], $items, $changes, $today);

            $previous = null;
            foreach ($days as $day) {
                $end = Carbon::parse($day)->endOfDay();
                $metrics = ProgressMetrics::complete([]);

                foreach ($items as $item) {
                    if (! $this->present($item, $end)) {
                        continue;
                    }
                    $kind = $item->feature_id !== null ? 'features' : ($item->parent_id === null ? 'modules' : 'submodules');
                    $metrics[$kind]++;
                    if ($this->statusAt($item, $changes->get($item->id, collect()), $end) !== 'unknown') {
                        $metrics[$kind.'_assessed']++;
                    }
                    if (trim((string) $item->deviation) !== '' && Carbon::parse($item->updated_at)->lte($end)) {
                        $metrics[$kind.'_described']++;
                    }
                    if ($item->verification_status === 'verified' && $item->verified_at !== null && Carbon::parse($item->verified_at)->lte($end)) {
                        $metrics[$kind.'_verified']++;
                    }
                }

                foreach ($repos as $repository) {
                    if ($this->present($repository, $end)) {
                        $metrics['repositories']++;
                        $stack = json_decode((string) $repository->stack, true);
                        if (is_array($stack) && $stack !== [] && Carbon::parse($repository->updated_at)->lte($end)) {
                            $metrics['repositories_with_stack']++;
                        }
                    }
                }

                foreach ($comps as $component) {
                    if ($this->present($component, $end)) {
                        $metrics['components']++;
                        if (trim((string) $component->technology) !== '' && trim((string) $component->technology_version) !== '' && Carbon::parse($component->updated_at)->lte($end)) {
                            $metrics['components_specified']++;
                        }
                    }
                }

                foreach ($envs as $environment) {
                    if ($this->present($environment, $end)) {
                        $metrics['environments']++;
                        $metrics['environments_production'] += $environment->type === 'production' ? 1 : 0;
                    }
                }

                if ($metrics === $previous) {
                    continue;
                }
                $previous = $metrics;

                VersionProgress::query()->updateOrCreate(
                    ['version_id' => $versionId, 'recorded_on' => $day],
                    ['metrics' => $metrics, 'reconstructed' => true],
                );
                $written++;
            }
        }

        return $written;
    }

    /**
     * Days before today where something may have changed, oldest first.
     *
     * @param  list<object>  $rows
     * @param  Collection<int, \stdClass>  $items
     * @param  Collection<int|string, Collection<int, \stdClass>>  $changes
     * @return list<string>
     */
    private function days(array $rows, Collection $items, Collection $changes, Carbon $today): array
    {
        $moments = [];
        foreach ($rows as $row) {
            array_push($moments, $row->created_at, $row->updated_at, $row->archived_at, $row->verified_at ?? null);
        }
        foreach ($items as $item) {
            foreach ($changes->get($item->id, collect()) as $change) {
                $moments[] = $change->created_at;
            }
        }

        $days = [];
        foreach ($moments as $moment) {
            if ($moment !== null) {
                $day = Carbon::parse((string) $moment)->toDateString();
                if ($day < $today->toDateString()) {
                    $days[$day] = true;
                }
            }
        }
        ksort($days);

        return array_map('strval', array_keys($days));
    }

    private function present(object $row, Carbon $end): bool
    {
        return Carbon::parse($row->created_at)->lte($end)
            && ($row->archived_at === null || Carbon::parse($row->archived_at)->gt($end));
    }

    /**
     * Status at a moment: the last change made by then, else the status before the first change,
     * else the current status (never changed).
     *
     * @param  Collection<int, object>  $changes  oldest first
     */
    private function statusAt(object $item, Collection $changes, Carbon $end): string
    {
        $last = $changes->filter(fn (object $change): bool => Carbon::parse($change->created_at)->lte($end))->last();
        if ($last !== null) {
            return $last->to_status;
        }

        return $changes->isNotEmpty() ? ($changes->first()->from_status ?? 'unknown') : $item->status;
    }
}
