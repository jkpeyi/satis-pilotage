<?php

use App\Actions\Reports\GenerateReport;
use App\Enums\ComponentType;
use App\Enums\VersionStatus;
use App\Models\Component;
use App\Models\Product;
use App\Models\ReportGeneration;
use App\Models\Repository;
use App\Models\Technology;
use App\Models\User;
use App\Models\Version;
use App\Reports\ReportScope;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->product = Product::factory()->create(['name' => 'Satis Macro', 'code' => 'MACRO']);
    $this->version = Version::factory()->for($this->product)->create(['name' => 'Macro Alpha']);
    $this->repository = Repository::factory()->for($this->version)->create([
        'path' => 'satis/api', 'web_url' => 'https://gitlab.example.test/satis/api', 'stack' => ['php' => '7.4.33', 'laravel' => '12.1.0'],
    ]);
    Component::factory()->for($this->version)->create(['name' => 'Base principale', 'type' => ComponentType::Database, 'technology' => 'MySQL', 'technology_version' => '5.7']);
    Technology::factory()->create(['component' => 'php', 'cycle' => '7.4', 'end_of_support' => '2022-11-28']);
    Technology::factory()->create(['component' => 'laravel', 'cycle' => '12', 'end_of_support' => '2099-02-24']);
    Technology::factory()->create(['component' => 'mysql', 'cycle' => '5.7', 'end_of_support' => '2023-10-31']);

    $this->api = Component::factory()->for($this->version)->create(['name' => 'API métier', 'repository_id' => $this->repository->id, 'technology' => 'Laravel', 'technology_version' => '12.1.0']);
    $this->front = Component::factory()->for($this->version)->create(['name' => 'Front', 'type' => ComponentType::Web, 'technology' => 'React', 'technology_version' => '17.0.2']);

    $saas = Version::factory()->for($this->product)->create(['name' => 'Satis_SaaS', 'status' => VersionStatus::Future]);
    Component::factory()->for($saas)->create(['name' => 'Portail SaaS']);

    $this->generate = fn (): ReportGeneration => app(GenerateReport::class)->handle('L3', new ReportScope($this->product->id), $this->user);
});

it('maps the technologies with their support, the applications and the annex lists, without the future perspective', function () {
    $generation = ($this->generate)();
    $snapshot = json_decode($generation->snapshot, true);
    $sections = $snapshot['sections'];

    // Technologies: components and stacks together, the most urgent first.
    $technologies = collect($sections['technologies.table']['rows']);
    expect($technologies->pluck('technology')->all())->toBe(['MySQL', 'php', 'React', 'Laravel'])
        ->and($technologies->first())->toMatchArray(['version' => '5.7', 'support' => 'Hors support (fin : 31/10/2023)', 'applications' => 'Macro Alpha'])
        ->and($technologies->firstWhere('technology', 'Laravel'))->toMatchArray(['version' => '12.1.0', 'support' => 'Supporté (fin : 24/02/2099)'])
        ->and($technologies->firstWhere('technology', 'React')['support'])->toBe('Inconnu');

    $figures = collect($sections['overview.figures']['blocks'])->firstWhere('type', 'figures')['items'];
    expect($figures)->toBe(['Produits' => '1', 'Applications' => '1', 'Dépôts' => '1', 'Composants' => '3', 'Hors support' => '2', 'Fin < 6 mois' => '0']);

    // One block per application: heading, identifiers, repositories, components.
    $map = collect($sections['applications.map']['blocks']);
    expect($map->where('type', 'h2')->pluck('text')->all())->toBe(['Satis Macro'])
        ->and($map->where('type', 'h3')->pluck('text')->all())->toBe(['Macro Alpha'])
        ->and($map->firstWhere('type', 'links')['urls'])->toBe(['https://gitlab.example.test/satis/api'])
        ->and(array_column($map->firstWhere('type', 'table')['rows'], 'name'))->toBe(['API métier', 'Front', 'Base principale'])
        ->and(json_encode($sections, JSON_UNESCAPED_UNICODE))->not->toContain('Portail SaaS')->not->toContain('Satis_SaaS');

    // Full lists in the XLSX annex.
    expect($snapshot['annex']['components']['rows'][0])->toMatchArray([
        'component_id' => $this->api->displayCode(),
        'product' => 'Satis Macro',
        'application_id' => $this->version->displayCode().' · Macro Alpha',
        'repository_id' => $this->repository->displayCode().' · satis/api',
        'technology' => 'Laravel',
    ])
        ->and($snapshot['annex']['databases']['rows'][0])->toMatchArray(['database_engine' => 'MySQL', 'support' => 'Hors support (fin : 31/10/2023)'])
        ->and(collect($snapshot['annex']['dependencies']['rows'])->firstWhere('dependency_name', 'php'))->toMatchArray(['dependency_version' => '7.4.33', 'evidence_url' => 'https://gitlab.example.test/satis/api'])
        ->and($snapshot['pending'])->toBe(['API et intégrations : non suivies dans l’application']);

    $risks = collect($sections['architecture.risks']['blocks'])->pluck('text')->implode("\n");
    expect($risks)
        ->toContain('MySQL 5.7 — hors support (fin : 31/10/2023) · Macro Alpha')
        ->toContain('php 7.4.33 — hors support')
        ->not->toContain('Laravel 12.1.0');

    Storage::disk('local')->assertExists([$generation->docx_path, $generation->xlsx_path]);
    expect(docxText(Storage::disk('local')->path($generation->docx_path)))
        ->not->toContain('{{')
        ->toContain('Technologies et support')
        ->toContain('Cartographie par application')
        ->toContain('MODÈLE V2.0');
});

it('marks a component without repository as to be confirmed in the annex', function () {
    $generation = ($this->generate)();

    expect($generation->missing_count)->toBeGreaterThan(0)
        ->and(collect(json_decode($generation->snapshot, true)['sections'])->keys()->all())
        ->toBe(['overview.figures', 'technologies.table', 'applications.map', 'architecture.risks']);
});

it('maps every product when none is chosen', function () {
    $assur = Product::factory()->create(['name' => 'Satis Assur', 'code' => 'ASSUR']);
    $other = Version::factory()->for($assur)->create(['name' => 'Assur Beta']);

    $generation = app(GenerateReport::class)->handle('L3', new ReportScope(null), $this->user);
    $sections = json_decode($generation->snapshot, true)['sections'];
    $map = collect($sections['applications.map']['blocks']);

    expect(json_decode($generation->snapshot, true)['control']['product'])->toBe('Tous les produits')
        ->and($map->where('type', 'h2')->pluck('text')->all())->toBe(['Satis Assur', 'Satis Macro'])
        ->and($map->where('type', 'h3')->pluck('text')->all())->toBe(['Assur Beta', 'Macro Alpha'])
        ->and(collect($sections['architecture.risks']['blocks'])->pluck('text')->implode("\n"))
        ->toContain('Architecture non décrite : Assur Beta')
        ->toContain('Aucun dépôt enregistré : Assur Beta');
});
