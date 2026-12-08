<?php

use App\Actions\Progress\RecordVersionProgress;
use App\Enums\ComponentType;
use App\Enums\EnvironmentType;
use App\Enums\ImplementationStatus;
use App\Enums\VerificationStatus;
use App\Enums\VersionStatus;
use App\Livewire\Dashboard;
use App\Livewire\Versions\Show;
use App\Models\Component;
use App\Models\Environment;
use App\Models\Feature;
use App\Models\Implementation;
use App\Models\ImplementationStatusChange;
use App\Models\Module;
use App\Models\Repository;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionProgress;
use App\Queries\VersionFilling;
use App\Support\Progress\ProgressMetrics;
use App\Support\Progress\ProgressRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    $this->version = Version::factory()->create(['name' => 'Macro Orabank']);

    $this->root = Module::factory()->create(['name' => 'Réclamations']);
    $this->submodule = Module::factory()->create(['name' => 'Saisie', 'parent_id' => $this->root->id]);
    $this->feature = Feature::factory()->create(['module_id' => $this->submodule->id]);

    Implementation::factory()->for($this->version)->create(['module_id' => $this->root->id, 'status' => ImplementationStatus::Operational, 'deviation' => 'Fonctionne comme le standard.']);
    Implementation::factory()->for($this->version)->create(['module_id' => $this->submodule->id, 'status' => ImplementationStatus::Unknown, 'deviation' => '  ']);
    Implementation::factory()->for($this->version)->forFeature($this->feature)->create([
        'status' => ImplementationStatus::Partial, 'verification_status' => VerificationStatus::Verified, 'verified_at' => now(),
    ]);
    Implementation::factory()->for($this->version)->create(['archived_at' => now()]);

    Repository::factory()->for($this->version)->create(['stack' => ['php' => '8.1']]);
    Repository::factory()->for($this->version)->create(['stack' => null]);
    Component::factory()->for($this->version)->create(['type' => ComponentType::Api, 'technology' => 'Laravel', 'technology_version' => '9']);
    Component::factory()->for($this->version)->create(['type' => ComponentType::Web, 'technology' => 'React', 'technology_version' => null]);
    Environment::query()->create(['version_id' => $this->version->id, 'type' => EnvironmentType::Production, 'name' => 'Production']);
});

it('counts the filling of a version per kind of item and on its sheet', function () {
    $metrics = app(ProgressMetrics::class)->current([$this->version->id])[$this->version->id];

    expect($metrics)->toMatchArray([
        'modules' => 1, 'modules_assessed' => 1, 'modules_described' => 1, 'modules_verified' => 0,
        'submodules' => 1, 'submodules_assessed' => 0, 'submodules_described' => 0,
        'features' => 1, 'features_assessed' => 1, 'features_described' => 0, 'features_verified' => 1,
        'repositories' => 2, 'repositories_with_stack' => 1,
        'components' => 2, 'components_specified' => 1,
        'environments' => 1, 'environments_production' => 1,
    ]);
});

it('records today only when the filling changed, without a scheduled task', function () {
    $record = app(RecordVersionProgress::class);

    expect($record->handle())->toBe(1)
        ->and($record->handle())->toBe(0);

    Implementation::query()->where('module_id', $this->submodule->id)->update(['deviation' => 'Saisie simplifiée.']);
    expect($record->handle())->toBe(1);

    $today = VersionProgress::query()->where('version_id', $this->version->id)->where('reconstructed', false)->sole();
    expect($today->recorded_on->isToday())->toBeTrue()
        ->and($today->metric('submodules_described'))->toBe(1);
});

it('reconstructs the past from the status history and the dates already held', function () {
    $version = Version::factory()->create();
    $module = Module::factory()->create();
    $tenDaysAgo = Carbon::today()->subDays(10)->setTime(9, 0);

    $implementation = Implementation::factory()->for($version)->create(['module_id' => $module->id]);
    DB::table('implementations')->where('id', $implementation->id)->update([
        'created_at' => $tenDaysAgo, 'updated_at' => Carbon::today()->subDays(3)->setTime(9, 0),
        'status' => ImplementationStatus::Operational->value, 'deviation' => 'Décrit il y a trois jours.',
    ]);
    ImplementationStatusChange::query()->where('implementation_id', $implementation->id)->delete();
    DB::table('implementation_status_changes')->insert([
        'implementation_id' => $implementation->id, 'from_status' => 'unknown', 'to_status' => 'operational', 'created_at' => Carbon::today()->subDays(5)->setTime(9, 0),
    ]);

    app(RecordVersionProgress::class)->handle();

    $rows = VersionProgress::query()->where('version_id', $version->id)->orderBy('recorded_on')->get();
    expect($rows->map(fn (VersionProgress $row): array => [
        $row->recorded_on->diffInDays(Carbon::today()), $row->metric('modules'), $row->metric('modules_assessed'), $row->metric('modules_described'), $row->reconstructed,
    ])->all())->toBe([
        [10.0, 1, 0, 0, true],
        [5.0, 1, 1, 0, true],
        [3.0, 1, 1, 1, true],
    ]);
});

it('notices the requests that write counted data', function () {
    $recorder = app(ProgressRecorder::class);
    $recorder->flush();

    DB::table('users')->update(['updated_at' => now()]);
    expect($recorder->isDirty())->toBeFalse();

    DB::table('implementation_status_changes')->where('id', 0)->delete();
    expect($recorder->isDirty())->toBeFalse();

    DB::table('components')->where('id', 0)->update(['name' => 'x']);
    expect($recorder->isDirty())->toBeTrue();

    $recorder->flush();
    expect($recorder->isDirty())->toBeFalse()
        ->and(VersionProgress::query()->where('version_id', $this->version->id)->exists())->toBeTrue();
});

it('shows the filling of the customer versions in service on the dashboard', function () {
    Version::factory()->create(['name' => 'Satis_SaaS', 'status' => VersionStatus::Future]);
    Version::factory()->baseline()->create(['name' => 'Socle Macro']);

    Livewire::test(Dashboard::class)
        ->assertSee('Remplissage par version')
        ->assertSee('Macro Orabank')
        ->assertDontSee('Satis_SaaS')
        ->assertDontSee('Socle Macro')
        ->assertSee('pts décrits');

});

it('shows the filling and its progression on the version page, per top-level module', function () {
    Livewire::test(Show::class, ['version' => $this->version])
        ->assertSee('Remplissage')
        ->assertSee('Progression depuis le début')
        ->assertViewHas('fillingByModule', fn (array $rows): bool => count(array_filter($rows, fn (array $row): bool => $row['module'] === 'Réclamations' && $row['items'] === 3 && $row['described'] === 1)) === 1);
});

it('reconstructs the past of a version at its first display, before anyone saves', function () {
    DB::table('implementations')->where('version_id', $this->version->id)->update(['created_at' => Carbon::today()->subDays(4), 'updated_at' => Carbon::today()->subDays(4)]);

    $filling = app(VersionFilling::class)->forVersions(collect([$this->version]))[$this->version->id];

    expect($filling['history'][0])->toMatchArray(['day' => Carbon::today()->subDays(4)->toDateString(), 'reconstructed' => true])
        // The implementation archived today was still attached four days ago.
        ->and($filling['history'][0]['metrics']['modules'])->toBe(2)
        ->and($filling['metrics']['modules'])->toBe(1)
        ->and(end($filling['history'])['day'])->toBe(Carbon::today()->toDateString());
});
