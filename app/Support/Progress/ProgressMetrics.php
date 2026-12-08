<?php

namespace App\Support\Progress;

use Illuminate\Support\Facades\DB;

/**
 * Current filling counters of the versions, computed with a few grouped queries:
 * - functional scope, per kind of item (modules, submodules, features): attached, assessed
 *   (status other than « inconnu »), described (functional description given), verified;
 * - version sheet: repositories (with a stack), components (with technology and version),
 *   environments (production ones).
 */
final class ProgressMetrics
{
    public const KINDS = ['modules', 'submodules', 'features'];

    public const KEYS = [
        'modules', 'modules_assessed', 'modules_described', 'modules_verified',
        'submodules', 'submodules_assessed', 'submodules_described', 'submodules_verified',
        'features', 'features_assessed', 'features_described', 'features_verified',
        'repositories', 'repositories_with_stack',
        'components', 'components_specified',
        'environments', 'environments_production',
    ];

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<string, int>
     */
    public static function complete(array $metrics): array
    {
        $complete = [];
        foreach (self::KEYS as $key) {
            $complete[$key] = (int) ($metrics[$key] ?? 0);
        }

        return $complete;
    }

    /**
     * @param  list<int>|null  $versionIds  null for every version
     * @return array<int, array<string, int>> version id => counters
     */
    public function current(?array $versionIds = null): array
    {
        $metrics = [];
        $add = function (int $versionId, string $key, int|string|null $value) use (&$metrics): void {
            $metrics[$versionId] ??= self::complete([]);
            $metrics[$versionId][$key] = (int) $value;
        };
        $scoped = fn ($query, string $column) => $versionIds !== null ? $query->whereIn($column, $versionIds) : $query;

        $items = $scoped(DB::table('implementations')
            ->leftJoin('modules', 'modules.id', '=', 'implementations.module_id')
            ->whereNull('implementations.archived_at')
            ->selectRaw("implementations.version_id,
                CASE WHEN implementations.feature_id IS NOT NULL THEN 'features' WHEN modules.parent_id IS NULL THEN 'modules' ELSE 'submodules' END AS kind,
                COUNT(*) AS total,
                SUM(implementations.status <> 'unknown') AS assessed,
                SUM(implementations.deviation IS NOT NULL AND TRIM(implementations.deviation) <> '') AS described,
                SUM(implementations.verification_status = 'verified') AS verified")
            ->groupBy('implementations.version_id', 'kind'), 'implementations.version_id')
            ->get();

        foreach ($items as $row) {
            $add((int) $row->version_id, $row->kind, $row->total);
            foreach (['assessed', 'described', 'verified'] as $state) {
                $add((int) $row->version_id, $row->kind.'_'.$state, $row->{$state});
            }
        }

        $repositories = $scoped(DB::table('repositories')->whereNull('archived_at')
            ->selectRaw('version_id, COUNT(*) AS total, SUM(stack IS NOT NULL AND JSON_LENGTH(stack) > 0) AS with_stack')
            ->groupBy('version_id'), 'version_id')->get();
        foreach ($repositories as $row) {
            $add((int) $row->version_id, 'repositories', $row->total);
            $add((int) $row->version_id, 'repositories_with_stack', $row->with_stack);
        }

        $components = $scoped(DB::table('components')->whereNull('archived_at')
            ->selectRaw("version_id, COUNT(*) AS total,
                SUM(technology IS NOT NULL AND TRIM(technology) <> '' AND technology_version IS NOT NULL AND TRIM(technology_version) <> '') AS specified")
            ->groupBy('version_id'), 'version_id')->get();
        foreach ($components as $row) {
            $add((int) $row->version_id, 'components', $row->total);
            $add((int) $row->version_id, 'components_specified', $row->specified);
        }

        $environments = $scoped(DB::table('environments')->whereNull('archived_at')
            ->selectRaw("version_id, COUNT(*) AS total, SUM(type = 'production') AS production")
            ->groupBy('version_id'), 'version_id')->get();
        foreach ($environments as $row) {
            $add((int) $row->version_id, 'environments', $row->total);
            $add((int) $row->version_id, 'environments_production', $row->production);
        }

        foreach ($versionIds ?? [] as $versionId) {
            $metrics[$versionId] ??= self::complete([]);
        }

        return $metrics;
    }
}
