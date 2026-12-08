@php
    use App\Queries\VersionFilling;
    $kinds = ['modules' => 'Modules', 'submodules' => 'Sous-modules', 'features' => 'Fonctionnalités'];
@endphp

<x-ui.card title="Remplissage par version" class="mt-8">
    <x-slot:actions>
        <span class="text-xs text-slate-500">
            <span class="mr-1 inline-block h-1.5 w-3 rounded-full bg-brand-600 align-middle"></span>état renseigné
            <span class="ml-3 mr-1 inline-block h-1.5 w-3 rounded-full bg-emerald-500 align-middle"></span>description fournie
        </span>
    </x-slot:actions>

    @if ($fillingVersions->isEmpty())
        <x-ui.empty>Aucune version client en service.</x-ui.empty>
    @else
        <div class="-mx-5 -my-5 overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="min-w-52 px-4 py-2">Version</th>
                        @foreach ($kinds as $label) <th class="px-3 py-2">{{ $label }}</th> @endforeach
                        <th class="px-3 py-2">Vérifiés</th>
                        <th class="px-3 py-2">Dépôts <span class="normal-case">(stack)</span></th>
                        <th class="px-3 py-2">Composants <span class="normal-case">(techno)</span></th>
                        <th class="px-3 py-2">Environnements</th>
                        <th class="min-w-40 px-4 py-2">Progression</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($fillingVersions as $fillingVersion)
                        @php
                            $metrics = $filling[$fillingVersion->id]['metrics'];
                            $history = $filling[$fillingVersion->id]['history'];
                            $totals = VersionFilling::items($metrics);
                            $rate = fn (array $m, string $state) => VersionFilling::percent(VersionFilling::items($m)[$state], VersionFilling::items($m)['items']);
                            $firstRate = $rate($history[0]['metrics'], 'described');
                            $delta = $rate($metrics, 'described') - $firstRate;
                        @endphp
                        <tr wire:key="filling-{{ $fillingVersion->id }}" class="align-top">
                            <td class="px-3 py-3">
                                <a href="{{ route('versions.show', $fillingVersion) }}#remplissage" wire:navigate class="font-medium text-slate-900 hover:underline">{{ $fillingVersion->name }}</a>
                                <div class="text-xs text-slate-500">{{ $fillingVersion->customer?->name }}</div>
                            </td>
                            @foreach (array_keys($kinds) as $kind)
                                <td class="space-y-1.5 px-3 py-3">
                                    <x-ui.progress-bar :value="$metrics[$kind.'_assessed']" :total="$metrics[$kind]" />
                                    <x-ui.progress-bar :value="$metrics[$kind.'_described']" :total="$metrics[$kind]" color="bg-emerald-500" />
                                </td>
                            @endforeach
                            <td class="px-3 py-3"><x-ui.progress-bar :value="$totals['verified']" :total="$totals['items']" color="bg-slate-500" /></td>
                            <td class="px-3 py-3"><x-ui.progress-bar :value="$metrics['repositories_with_stack']" :total="$metrics['repositories']" color="bg-slate-500" /></td>
                            <td class="px-3 py-3"><x-ui.progress-bar :value="$metrics['components_specified']" :total="$metrics['components']" color="bg-slate-500" /></td>
                            <td class="px-3 py-3 text-xs">
                                <span class="tabular-nums text-slate-900">{{ $metrics['environments'] }}</span>
                                @if ($metrics['environments_production'] > 0)
                                    <x-ui.badge color="green">production</x-ui.badge>
                                @else
                                    <x-ui.badge color="amber">sans production</x-ui.badge>
                                @endif
                            </td>
                            <td class="px-3 py-3">
                                <x-ui.line-chart sparkline :max="100" :series="[
                                    ['label' => 'État renseigné (%)', 'color' => '#2f5bd3', 'points' => array_map(fn ($p) => [$p['day'], $rate($p['metrics'], 'assessed')], $history)],
                                    ['label' => 'Description fournie (%)', 'color' => '#10b981', 'points' => array_map(fn ($p) => [$p['day'], $rate($p['metrics'], 'described')], $history)],
                                ]" />
                                <div class="mt-1 text-xs tabular-nums {{ $delta > 0 ? 'text-emerald-700' : 'text-slate-500' }}">
                                    {{ $delta > 0 ? '+'.$delta : $delta }} pts décrits<br>depuis le {{ \Illuminate\Support\Carbon::parse($history[0]['day'])->format('d/m/Y') }}
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-ui.card>
