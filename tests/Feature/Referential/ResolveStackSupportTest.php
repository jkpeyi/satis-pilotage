<?php

use App\Actions\Referential\RegisterTechnologies;
use App\Actions\Referential\ResolveStackSupport;
use App\Enums\SupportStatus;
use App\Models\Technology;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Technology::factory()->create(['component' => 'php', 'cycle' => '8', 'end_of_support' => '2030-01-01']);
    Technology::factory()->create(['component' => 'php', 'cycle' => '8.1', 'end_of_support' => '2025-12-31']);
    Technology::factory()->create(['component' => 'php', 'cycle' => '8.3', 'end_of_support' => '2027-03-31']);
    Technology::factory()->create(['component' => 'laravel', 'cycle' => '9', 'end_of_support' => '2024-02-06']);
    Technology::factory()->create(['component' => 'laravel', 'cycle' => '12', 'end_of_support' => null]);
});

it('matches the longest cycle a version starts with', function () {
    $support = app(ResolveStackSupport::class)->handle(['php' => '8.1.27'], Carbon::parse('2026-11-13'));

    expect($support['php']['technology']->cycle)->toBe('8.1')
        ->and($support['php']['status'])->toBe(SupportStatus::OutOfSupport);
});

it('reads composer constraints such as ^8.3', function () {
    $support = app(ResolveStackSupport::class)->handle(['php' => '^8.3'], Carbon::parse('2026-11-13'));

    expect($support['php']['technology']->cycle)->toBe('8.3')
        ->and($support['php']['status'])->toBe(SupportStatus::EndingSoon);
});

it('does not confuse cycle 1 with version 12', function () {
    Technology::factory()->create(['component' => 'laravel', 'cycle' => '1', 'end_of_support' => '2014-01-01']);

    $support = app(ResolveStackSupport::class)->handle(['laravel' => '12.3.0'], Carbon::parse('2026-11-13'));

    expect($support['laravel']['technology']->cycle)->toBe('12')
        ->and($support['laravel']['status'])->toBe(SupportStatus::Unknown);
});

it('reports supported, out of support and unknown components', function () {
    $support = app(ResolveStackSupport::class)->handle([
        'php' => '8.4.1',
        'laravel' => '9.52.16',
        'react' => '17.0.2',
    ], Carbon::parse('2026-11-13'));

    expect($support['php']['status'])->toBe(SupportStatus::Supported)
        ->and($support['laravel']['status'])->toBe(SupportStatus::OutOfSupport)
        ->and($support['react']['status'])->toBe(SupportStatus::Unknown)
        ->and(array_keys($support))->toBe(['laravel', 'php', 'react']);
});

it('matches a cycle named with letters to its named and numbered versions', function () {
    Technology::factory()->create(['component' => 'oracle', 'cycle' => '19c', 'end_of_support' => '2029-12-31']);
    $resolve = app(ResolveStackSupport::class);

    expect($resolve->match('oracle', '19c')?->cycle)->toBe('19c')
        ->and($resolve->match('oracle', '19C')?->cycle)->toBe('19c')
        ->and($resolve->match('oracle', '19.3.0')?->cycle)->toBe('19c')
        ->and($resolve->match('oracle', '191'))->toBeNull()
        ->and($resolve->match('oracle', '21c'))->toBeNull()
        ->and($resolve->handle(['oracle' => '19c'], Carbon::parse('2026-11-30'))['oracle']['status'])->toBe(SupportStatus::Supported);
});

it('lets a numbered cycle cover the release named after it', function () {
    Technology::factory()->create(['component' => 'oracle', 'cycle' => '19', 'end_of_support' => '2029-12-31']);

    expect(app(ResolveStackSupport::class)->match('oracle', '19c')?->cycle)->toBe('19')
        ->and(app(RegisterTechnologies::class)->cycleFor('oracle', '19c'))->toBeNull();
});
