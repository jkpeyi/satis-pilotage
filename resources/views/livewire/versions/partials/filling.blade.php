@php
    use App\Queries\VersionFilling;
    $metrics = $filling['metrics'];
    $history = $filling['history'];
    $totals = VersionFilling::items($metrics);
    $firstExact = collect($history)->first(fn ($point) => ! $point['reconstructed'])['day'] ?? null;
    $reconstructed = collect($history)->contains(fn ($point) => $point['reconstructed']);
    $kinds = ['modules' => 'Modules', 'submodules' => 'Sous-modules', 'features' => 'Fonctionnalités'];
@endphp

<x-ui.card title="Remplissage" id="remplissage">
    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-4">
            <dl class="grid grid-cols-[auto_1fr_1fr] items-center gap-x-4 gap-y-2 text-sm">
                <dt></dt>
                <dd class="text-xs text-slate-500">État renseigné</dd>
                <dd class="text-xs text-slate-500">Description fournie</dd>
                @foreach ($kinds as $kind => $label)
                    <dt class="text-slate-700">{{ $label }}</dt>
                    <dd><x-ui.progress-bar :value="$metrics[$kind.'_assessed']" :total="$metrics[$kind]" /></dd>
                    <dd><x-ui.progress-bar :value="$metrics[$kind.'_described']" :total="$metrics[$kind]" color="bg-emerald-500" /></dd>
                @endforeach
            </dl>
            <dl class="grid grid-cols-[auto_1fr] items-center gap-x-4 gap-y-2 border-t border-slate-100 pt-4 text-sm">
                <dt class="text-slate-700">Fiches vérifiées</dt>
                <dd><x-ui.progress-bar :value="$totals['verified']" :total="$totals['items']" color="bg-slate-500" /></dd>
                <dt class="text-slate-700">Dépôts avec stack</dt>
                <dd><x-ui.progress-bar :value="$metrics['repositories_with_stack']" :total="$metrics['repositories']" color="bg-slate-500" /></dd>
                <dt class="text-slate-700">Composants avec technologie</dt>
                <dd><x-ui.progress-bar :value="$metrics['components_specified']" :total="$metrics['components']" color="bg-slate-500" /></dd>
                <dt class="text-slate-700">Environnements</dt>
                <dd class="text-xs">
                    <span class="tabular-nums">{{ $metrics['environments'] }}</span>
                    @if ($metrics['environments_production'] > 0) <x-ui.badge color="green">production</x-ui.badge> @else <x-ui.badge color="amber">sans production</x-ui.badge> @endif
                </dd>
            </dl>
        </div>

        <div class="lg:col-span-2">
            <h3 class="mb-2 text-sm font-medium text-slate-700">Progression depuis le début</h3>
            <x-ui.line-chart :height="200" :series="[
                ['label' => 'Éléments rattachés', 'color' => '#94a3b8', 'points' => array_map(fn ($p) => [$p['day'], VersionFilling::items($p['metrics'])['items']], $history)],
                ['label' => 'État renseigné', 'color' => '#2f5bd3', 'points' => array_map(fn ($p) => [$p['day'], VersionFilling::items($p['metrics'])['assessed']], $history)],
                ['label' => 'Description fournie', 'color' => '#10b981', 'points' => array_map(fn ($p) => [$p['day'], VersionFilling::items($p['metrics'])['described']], $history)],
                ['label' => 'Vérifiés', 'color' => '#64748b', 'points' => array_map(fn ($p) => [$p['day'], VersionFilling::items($p['metrics'])['verified']], $history)],
                ['label' => 'Composants', 'color' => '#f59e0b', 'points' => array_map(fn ($p) => [$p['day'], $p['metrics']['components']], $history)],
            ]" />
            @if ($reconstructed)
                <p class="mt-2 text-xs text-slate-500">
                    Avant le {{ $firstExact ? \Illuminate\Support\Carbon::parse($firstExact)->format('d/m/Y') : 'suivi' }}, la courbe est reconstituée :
                    les états, rattachements, dépôts, composants et environnements sont exacts ; les descriptions, vérifications, stacks et technologies sont comptées à partir de leur dernière modification.
                </p>
            @endif
        </div>
    </div>

    @if ($fillingByModule !== [])
        <div class="-mx-5 -mb-5 mt-6 overflow-x-auto border-t border-slate-200">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-4 py-2">Module</th>
                        <th class="px-4 py-2">Éléments</th>
                        <th class="px-4 py-2">État renseigné</th>
                        <th class="px-4 py-2">Description fournie</th>
                        <th class="px-4 py-2">Vérifiés</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($fillingByModule as $row)
                        <tr wire:key="filling-module-{{ $loop->index }}">
                            <td class="px-4 py-2 text-slate-900">{{ $row['module'] }}</td>
                            <td class="px-4 py-2 tabular-nums text-slate-600">{{ $row['items'] }}</td>
                            <td class="px-4 py-2"><x-ui.progress-bar :value="$row['assessed']" :total="$row['items']" /></td>
                            <td class="px-4 py-2"><x-ui.progress-bar :value="$row['described']" :total="$row['items']" color="bg-emerald-500" /></td>
                            <td class="px-4 py-2"><x-ui.progress-bar :value="$row['verified']" :total="$row['items']" color="bg-slate-500" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-ui.card>
