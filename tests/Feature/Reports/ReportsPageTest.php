<?php

use App\Actions\Reports\GenerateReport;
use App\Livewire\Reports\Index;
use App\Models\Customer;
use App\Models\ReportGeneration;
use App\Models\User;
use App\Models\Version;
use App\Reports\ReportScope;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->version = Version::factory()->create();
});

it('renders the reports page with every deliverable exportable', function () {
    $this->actingAs($this->user)
        ->get(route('reports.index'))
        ->assertOk()
        ->assertSee('Registre des exports')
        ->assertSee('L1 — Cartographie du patrimoine applicatif')
        ->assertSee('L8 — Feuille de route de remédiation')
        ->assertDontSee('(à venir)');
});

it('generates a report from the page', function () {
    $this->actingAs($this->user);

    Livewire::test(Index::class)
        ->set('form.code', 'L1')
        ->set('form.product_id', (string) $this->version->product_id)
        ->set('form.customer_id', (string) $this->version->customer_id)
        ->call('generate')
        ->assertHasNoErrors()
        ->assertDispatched('notify');

    $generation = ReportGeneration::query()->sole();
    expect($generation->code)->toBe('L1')
        ->and($generation->scope)->toBe(['product_id' => $this->version->product_id, 'customer_id' => $this->version->customer_id]);
});

it('rejects a customer without version of the product and an unknown deliverable', function () {
    $this->actingAs($this->user);

    Livewire::test(Index::class)
        ->set('form.code', 'L9')
        ->set('form.product_id', (string) $this->version->product_id)
        ->set('form.customer_id', (string) Customer::factory()->create()->id)
        ->call('generate')
        ->assertHasErrors(['form.code', 'form.customer_id']);

    expect(ReportGeneration::query()->count())->toBe(0);
});

it('downloads a generated file only for an authenticated user', function () {
    $generation = app(GenerateReport::class)->handle('L1', new ReportScope($this->version->product_id), $this->user);

    $this->get(route('reports.download', [$generation, 'docx']))->assertRedirect(route('login'));

    $this->actingAs($this->user)
        ->get(route('reports.download', [$generation, 'docx']))
        ->assertOk()
        ->assertDownload($generation->documentId().' Cartographie du patrimoine applicatif.docx');

    $this->get(route('reports.download', [$generation, 'xlsx']))->assertOk();
    $this->get(route('reports.download', [$generation, 'pdf']))->assertNotFound();
});

it('refuses to serve a file that no longer matches its hash', function () {
    $generation = app(GenerateReport::class)->handle('L1', new ReportScope($this->version->product_id), $this->user);
    Storage::disk('local')->put((string) $generation->docx_path, 'altéré');

    $this->actingAs($this->user)
        ->get(route('reports.download', [$generation, 'docx']))
        ->assertStatus(409);
});

it('deletes an export: files removed, hidden from the registry, number never reused', function () {
    $this->actingAs($this->user);
    $scope = new ReportScope($this->version->product_id);
    $first = app(GenerateReport::class)->handle('L1', $scope, $this->user);

    Livewire::test(Index::class)
        ->assertSee($first->documentId())
        ->call('delete', $first->id)
        ->assertDispatched('notify', message: "Export {$first->documentId()} supprimé.")
        ->assertDontSee($first->documentId())
        ->set('showDeleted', true)
        ->assertSee($first->documentId())
        ->assertSee('Supprimé le');

    $first->refresh();
    expect($first->isDeleted())->toBeTrue()
        ->and($first->deleted_by)->toBe($this->user->id)
        ->and(Storage::disk('local')->exists((string) $first->docx_path))->toBeFalse()
        ->and(Storage::disk('local')->exists((string) $first->xlsx_path))->toBeFalse();

    $this->get(route('reports.download', [$first, 'docx']))->assertStatus(410);

    $second = app(GenerateReport::class)->handle('L1', $scope, $this->user);
    expect($second->version_number)->toBe(2)
        ->and($second->documentId())->not->toBe($first->documentId());
});

it('still refuses any other change to a generated export', function () {
    $generation = app(GenerateReport::class)->handle('L1', new ReportScope($this->version->product_id), $this->user);

    expect(fn () => $generation->update(['title' => 'Autre', 'deleted_at' => now()]))->toThrow(LogicException::class)
        ->and(fn () => $generation->delete())->toThrow(LogicException::class);
});

it('generates L1 for every product and lets a customer be chosen without a product', function () {
    $this->actingAs($this->user);

    Livewire::test(Index::class)
        ->assertSet('form.product_id', '')
        ->assertSee('Tous les produits')
        ->set('form.customer_id', (string) $this->version->customer_id)
        ->call('generate')
        ->assertHasNoErrors();

    expect(ReportGeneration::query()->sole()->scope)->toBe(['product_id' => null, 'customer_id' => $this->version->customer_id]);
});

it('requires a product for the deliverables other than L1', function () {
    $this->actingAs($this->user);

    Livewire::test(Index::class)
        ->set('form.code', 'L2')
        ->assertSet('form.product_id', (string) $this->version->product_id)
        ->set('form.product_id', '')
        ->call('generate')
        ->assertHasErrors(['form.product_id' => 'required']);

    expect(ReportGeneration::query()->count())->toBe(0);
});

it('starts L3 on every product and keeps a product for L2', function () {
    $this->actingAs($this->user);

    Livewire::test(Index::class)
        ->set('form.code', 'L2')
        ->assertSet('form.product_id', (string) $this->version->product_id)
        ->set('form.code', 'L3')
        ->assertSet('form.product_id', '')
        ->call('generate')
        ->assertHasNoErrors();

    expect(ReportGeneration::query()->sole()->scope)->toBe(['product_id' => null, 'customer_id' => null]);
});
