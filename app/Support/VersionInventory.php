<?php

namespace App\Support;

use App\Enums\ComponentType;
use App\Models\Component;
use App\Models\Repository;
use App\Models\Version;

/**
 * The applications inventory columns of a version, shared by the versions list and L1: back-end,
 * front-end and database technologies from its components, and its repository URLs. Expects
 * repositories and components loaded.
 */
final class VersionInventory
{
    /**
     * Back-end technologies with their versions, from the API, batch and worker components, e.g.
     * "Laravel 9.52.16"; empty when none is entered.
     */
    public static function backend(Version $version): string
    {
        return self::technologies($version, [ComponentType::Api, ComponentType::Batch, ComponentType::Worker]);
    }

    /**
     * Front-end technologies with their versions, from the web and mobile application components.
     */
    public static function frontend(Version $version): string
    {
        return self::technologies($version, [ComponentType::Web, ComponentType::Mobile]);
    }

    /**
     * Database engines, from the « base de données » components, e.g. "MySQL 5.7".
     */
    public static function databases(Version $version): string
    {
        return self::technologies($version, [ComponentType::Database]);
    }

    /**
     * @param  list<ComponentType>  $types
     */
    private static function technologies(Version $version, array $types): string
    {
        return $version->components
            ->filter(fn (Component $component): bool => $component->archived_at === null && in_array($component->type, $types, true))
            ->map(fn (Component $component): ?string => $component->technologyLabel())
            ->filter()->unique()->sort()->implode(', ');
    }

    /**
     * @return list<string>
     */
    public static function repositoryUrls(Version $version): array
    {
        return $version->repositories
            ->filter(fn (Repository $repository): bool => $repository->archived_at === null && $repository->web_url !== null)
            ->pluck('web_url')->values()->all();
    }
}
