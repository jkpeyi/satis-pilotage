<?php

namespace App\Reports\Builders;

use App\Actions\Referential\ResolveStackSupport;
use App\Enums\ComponentType;
use App\Enums\SupportStatus;
use App\Models\Component;
use App\Models\Version;
use App\Reports\Content\ReportContent;
use App\Reports\Content\TableSection;
use App\Reports\Content\TextSection;
use App\Reports\Contracts\ReportBuilder;
use App\Reports\ReportScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * L3 — Cartographie technique, for every product unless one is chosen. The document is laid out
 * to be read at a glance: key figures, the technologies with their support status, then one
 * block per application (its repositories and components). The full lists (components,
 * databases, dependencies) are in the XLSX annex. Integrations are not tracked; a future
 * perspective (Satis_SaaS) is left out. Everything is entered by hand while the GitLab
 * integration is disabled; nothing is guessed.
 */
final class L3Builder implements ReportBuilder
{
    /** Order of the technologies table and of the points of attention: the most urgent first. */
    private const STATUS_ORDER = [
        'out_of_support' => 0,
        'ending_soon' => 1,
        'unknown' => 2,
        'supported' => 3,
    ];

    /** @var array<string, array{status: SupportStatus, label: string}> "laravel|9.52.16" => support */
    private array $supportCache = [];

    public function __construct(private readonly ResolveStackSupport $resolveStackSupport) {}

    public function build(ReportScope $scope): ReportContent
    {
        $product = $scope->productOrNull();
        $customer = $scope->customer();

        $versions = Version::query()
            ->active()
            ->excludingFuture()
            ->when($product !== null, fn ($query) => $query->where('product_id', $product?->id))
            ->when($customer !== null, fn ($query) => $query->where('customer_id', $customer?->id))
            ->with([
                'product',
                'customer',
                'repositories' => fn ($query) => $query->active()->orderBy('path'),
                'components' => fn ($query) => $query->active()->with('repository')->orderBy('type')->orderBy('name'),
            ])
            ->get()
            ->sortBy(fn (Version $version): string => $version->product->name."\0".$version->name."\0".str_pad((string) $version->id, 10, '0', STR_PAD_LEFT))
            ->values();

        $technologies = $this->technologies($versions);

        $content = new ReportContent(
            product: $product !== null ? sprintf('%s (%s)', $product->name, $product->code) : 'Tous les produits',
            client: $customer !== null ? sprintf('%s · %s', $customer->displayCode(), $customer->name) : 'Tous les clients',
        );

        return $content
            ->set('overview.figures', $this->overview($versions, $technologies))
            ->set('technologies.table', $this->technologiesTable($technologies))
            ->set('applications.map', $this->applicationsMap($versions))
            ->set('architecture.risks', $this->risks($versions, $technologies))
            ->annex('components', $this->componentsTable($versions))
            ->annex('databases', $this->databasesTable($versions))
            ->annex('dependencies', $this->dependenciesTable($versions))
            ->addPending('API et intégrations : non suivies dans l’application');
    }

    /**
     * Every technology version in use, from the components and the repositories' stacks, with
     * the applications using it. Keyed by lower-case name and version.
     *
     * @param  Collection<int, Version>  $versions
     * @return Collection<string, array{name: string, version: ?string, status: ?SupportStatus, support: ?string, applications: list<string>}>
     */
    private function technologies(Collection $versions): Collection
    {
        /** @var array<string, array{name: string, version: ?string, status: ?SupportStatus, support: ?string, applications: list<string>}> $technologies */
        $technologies = [];

        $add = function (Version $version, ?string $name, ?string $technologyVersion) use (&$technologies): void {
            $name = trim((string) $name);
            if ($name === '') {
                return;
            }
            $technologyVersion = trim((string) $technologyVersion) !== '' ? trim((string) $technologyVersion) : null;
            $key = mb_strtolower($name).'|'.$technologyVersion;

            if (! isset($technologies[$key])) {
                $support = $this->supportOf($name, $technologyVersion);
                $technologies[$key] = ['name' => $name, 'version' => $technologyVersion, 'status' => $support['status'] ?? null, 'support' => $support['label'] ?? null, 'applications' => []];
            } elseif ($technologies[$key]['name'] === mb_strtolower($technologies[$key]['name']) && $name !== mb_strtolower($name)) {
                // Prefer the spelling typed on a component (« Laravel ») to the stack key (« laravel »).
                $technologies[$key]['name'] = $name;
            }

            if (! in_array($version->name, $technologies[$key]['applications'], true)) {
                $technologies[$key]['applications'][] = $version->name;
            }
        };

        foreach ($versions as $version) {
            foreach ($version->components as $component) {
                $add($version, $component->technology, $component->technology_version);
            }
            foreach ($version->repositories as $repository) {
                foreach ($repository->stack ?? [] as $name => $dependencyVersion) {
                    $add($version, (string) $name, $dependencyVersion);
                }
            }
        }

        return collect($technologies)->sortBy(fn (array $technology): string => sprintf(
            '%d|%s|%s',
            self::STATUS_ORDER[$technology['status']->value ?? 'unknown'],
            mb_strtolower($technology['name']),
            $technology['version'] ?? '',
        ));
    }

    /**
     * @param  Collection<int, Version>  $versions
     * @param  Collection<string, array{name: string, version: ?string, status: ?SupportStatus, support: ?string, applications: list<string>}>  $technologies
     */
    private function overview(Collection $versions, Collection $technologies): TextSection
    {
        $count = fn (SupportStatus $status): int => $technologies->filter(fn (array $technology): bool => $technology['status'] === $status)->count();

        return (new TextSection)
            ->figures([
                'Produits' => $versions->pluck('product_id')->unique()->count(),
                'Applications' => $versions->count(),
                'Dépôts' => $versions->sum(fn (Version $version): int => $version->repositories->count()),
                'Composants' => $versions->sum(fn (Version $version): int => $version->components->count()),
                'Hors support' => $count(SupportStatus::OutOfSupport),
                'Fin < 6 mois' => $count(SupportStatus::EndingSoon),
            ])
            ->note('Données saisies dans Satis Pilotage (intégration GitLab non activée). Les API et intégrations ne sont pas suivies. Listes complètes dans l’annexe XLSX.');
    }

    /**
     * @param  Collection<string, array{name: string, version: ?string, status: ?SupportStatus, support: ?string, applications: list<string>}>  $technologies
     */
    private function technologiesTable(Collection $technologies): TableSection
    {
        $table = (new TableSection('Technologies'))
            ->column('technology', 'Technologie')
            ->column('version', 'Version')
            ->column('support', 'Support', required: false)
            ->column('applications', 'Utilisée par');

        foreach ($technologies as $technology) {
            $applications = $technology['applications'];
            $table->row([
                'technology' => $technology['name'],
                'version' => $technology['version'],
                'support' => $technology['support'],
                'applications' => count($applications) > 4
                    ? implode(', ', array_slice($applications, 0, 3)).sprintf(' et %d autres', count($applications) - 3)
                    : implode(', ', $applications),
            ], $technology['status'] !== null ? ['support' => $this->tone($technology['status'])] : []);
        }

        return $table;
    }

    /**
     * One block per application, grouped by product: identifiers, repositories, components.
     *
     * @param  Collection<int, Version>  $versions
     */
    private function applicationsMap(Collection $versions): TextSection
    {
        $section = new TextSection;

        foreach ($versions->groupBy('product_id') as $productVersions) {
            $section->heading($productVersions->first()->product->name, 2);

            foreach ($productVersions as $version) {
                $section->heading($version->name, 3)->note(implode(' · ', [
                    $version->displayCode(),
                    $version->customer !== null ? $version->customer->name : 'Version de base (sans client)',
                    $version->status->label(),
                ]));

                $section->links('Dépôts :', $version->repositories->pluck('web_url')->filter()->values()->all());

                if ($version->components->isEmpty()) {
                    $section->note('Architecture non décrite : aucun composant enregistré.');

                    continue;
                }

                $table = (new TableSection('Composants · '.$version->name))
                    ->column('name', 'Composant')
                    ->column('type', 'Type')
                    ->column('technology', 'Technologie')
                    ->column('version', 'Version')
                    ->column('support', 'Support', required: false);

                foreach ($version->components as $component) {
                    $support = $this->supportOf($component->technology, $component->technology_version);
                    $table->row([
                        'name' => $component->name,
                        'type' => $component->type->label(),
                        'technology' => $component->technology,
                        'version' => $component->technology_version,
                        'support' => $support !== null ? $support['status']->label() : null,
                    ], $support !== null ? ['support' => $this->tone($support['status'])] : []);
                }

                $section->table($table);
            }
        }

        return $section->isEmpty() ? $section->paragraph('Aucune application dans ce périmètre.') : $section;
    }

    /**
     * @param  Collection<int, Version>  $versions
     */
    private function componentsTable(Collection $versions): TableSection
    {
        $table = (new TableSection('Composants'))
            ->column('component_id', 'Identifiant')
            ->column('product', 'Produit')
            ->column('application_id', 'Application')
            ->column('name', 'Composant')
            ->column('component_type', 'Type')
            ->column('repository_id', 'Dépôt')
            ->column('technology', 'Technologie')
            ->column('version', 'Version')
            ->column('note', 'Note', required: false);

        foreach ($versions as $version) {
            foreach ($version->components as $component) {
                $table->row([
                    'component_id' => $component->displayCode(),
                    'product' => $version->product->name,
                    'application_id' => $version->displayCode().' · '.$version->name,
                    'name' => $component->name,
                    'component_type' => $component->type->label(),
                    'repository_id' => $component->repository !== null ? $component->repository->displayCode().' · '.$component->repository->path : null,
                    'technology' => $component->technology,
                    'version' => $component->technology_version,
                    'note' => $component->description !== null ? Str::limit(trim((string) preg_replace('/\s+/u', ' ', $component->description)), 300, '…') : null,
                ]);
            }
        }

        return $table;
    }

    /**
     * Database components of each application, with their support status.
     *
     * @param  Collection<int, Version>  $versions
     */
    private function databasesTable(Collection $versions): TableSection
    {
        $table = (new TableSection('Bases de données'))
            ->column('product', 'Produit')
            ->column('application_id', 'Application')
            ->column('source', 'Relevé sur')
            ->column('database_engine', 'Moteur')
            ->column('database_version', 'Version')
            ->column('support', 'Support', required: false);

        foreach ($versions as $version) {
            foreach ($version->components->filter(fn (Component $component): bool => $component->type === ComponentType::Database) as $component) {
                $table->row([
                    'product' => $version->product->name,
                    'application_id' => $version->displayCode().' · '.$version->name,
                    'source' => $component->displayCode().' · '.$component->name,
                    'database_engine' => $component->technology,
                    'database_version' => $component->technology_version,
                    'support' => $this->support($component->technology, $component->technology_version),
                ]);
            }
        }

        return $table;
    }

    /**
     * @param  Collection<int, Version>  $versions
     */
    private function dependenciesTable(Collection $versions): TableSection
    {
        $table = (new TableSection('Dépendances'))
            ->column('product', 'Produit')
            ->column('application_id', 'Application')
            ->column('repository_id', 'Dépôt')
            ->column('dependency_name', 'Dépendance')
            ->column('dependency_version', 'Version')
            ->column('support', 'Support', required: false)
            ->column('evidence_url', 'Preuve (dépôt)');

        foreach ($versions as $version) {
            foreach ($version->repositories as $repository) {
                foreach ($this->resolveStackSupport->handle($repository->stack ?? []) as $name => $support) {
                    $table->row([
                        'product' => $version->product->name,
                        'application_id' => $version->displayCode().' · '.$version->name,
                        'repository_id' => $repository->displayCode().' · '.$repository->path,
                        'dependency_name' => $name,
                        'dependency_version' => $support['version'],
                        'support' => $this->supportLabel($support['status'], $support['technology']?->end_of_support?->format('d/m/Y')),
                        'evidence_url' => $repository->web_url,
                    ]);
                }
            }
        }

        return $table;
    }

    /**
     * Short points of attention: technologies to act on, applications without architecture.
     *
     * @param  Collection<int, Version>  $versions
     * @param  Collection<string, array{name: string, version: ?string, status: ?SupportStatus, support: ?string, applications: list<string>}>  $technologies
     */
    private function risks(Collection $versions, Collection $technologies): TextSection
    {
        $items = $technologies
            ->filter(fn (array $technology): bool => in_array($technology['status'], [SupportStatus::OutOfSupport, SupportStatus::EndingSoon], true))
            ->map(fn (array $technology): string => sprintf(
                '%s %s — %s · %s',
                $technology['name'], $technology['version'], mb_strtolower((string) $technology['support']),
                implode(', ', $technology['applications']),
            ))
            ->values()->all();

        $withoutComponents = $versions->filter(fn (Version $version): bool => $version->components->isEmpty());
        if ($withoutComponents->isNotEmpty()) {
            $items[] = 'Architecture non décrite : '.$withoutComponents->pluck('name')->implode(', ');
        }

        $withoutRepository = $versions->filter(fn (Version $version): bool => $version->repositories->isEmpty());
        if ($withoutRepository->isNotEmpty()) {
            $items[] = 'Aucun dépôt enregistré : '.$withoutRepository->pluck('name')->implode(', ');
        }

        $unknown = $technologies->filter(fn (array $technology): bool => $technology['status'] === SupportStatus::Unknown)->count();

        $section = $items === []
            ? (new TextSection)->paragraph('Aucun point d’attention sur les données saisies.')
            : (new TextSection)->bullets($items);

        return $unknown > 0
            ? $section->note(sprintf('%d version%s de technologie sans date de fin de support dans le référentiel (« Inconnu »).', $unknown, $this->plural($unknown)))
            : $section;
    }

    /**
     * @return 'success'|'warning'|'danger'|'neutral'
     */
    private function tone(SupportStatus $status): string
    {
        return match ($status) {
            SupportStatus::Supported => 'success',
            SupportStatus::EndingSoon => 'warning',
            SupportStatus::OutOfSupport => 'danger',
            SupportStatus::Unknown => 'neutral',
        };
    }

    private function support(?string $name, ?string $version): ?string
    {
        return $this->supportOf($name, $version)['label'] ?? null;
    }

    /**
     * Support status of a technology version from the referential (EF-503), cached per name and version.
     *
     * @return array{status: SupportStatus, label: string}|null
     */
    private function supportOf(?string $name, ?string $version): ?array
    {
        if ($name === null || $version === null || trim($name) === '' || trim($version) === '') {
            return null;
        }

        $component = mb_strtolower($name);
        $key = $component.'|'.$version;

        if (! isset($this->supportCache[$key])) {
            $support = $this->resolveStackSupport->handle([$component => $version])[$component];
            $this->supportCache[$key] = [
                'status' => $support['status'],
                'label' => $this->supportLabel($support['status'], $support['technology']?->end_of_support?->format('d/m/Y')),
            ];
        }

        return $this->supportCache[$key];
    }

    private function supportLabel(SupportStatus $status, ?string $endOfSupport): string
    {
        return $status->label().($endOfSupport !== null ? ' (fin : '.$endOfSupport.')' : '');
    }

    private function plural(int $count): string
    {
        return $count > 1 ? 's' : '';
    }
}
