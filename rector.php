<?php

declare(strict_types=1);

use Pentacore\Typefinder\Rector\SyncSharedPropsShapeRector;
use Pentacore\Typefinder\Rector\TypefinderSetList;
use Rector\Config\RectorConfig;
use RectorLaravel\Rector\Class_\RemoveDefaultAuthorizeTrueFromFormRequestRector;
use RectorLaravel\Rector\StaticCall\RouteActionCallableRector;
use RectorLaravel\Set\LaravelSetList;

// Rector refuses a container cache directory that does not exist yet.
$containerCacheDirectory = __DIR__.'/storage/framework/cache/rector-container';
if (! is_dir($containerCacheDirectory)) {
    mkdir($containerCacheDirectory, 0777, true);
}

return RectorConfig::configure()
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        carbon: true,
        rectorPreset: true,
        phpunitCodeQuality: true,
    )
    ->withComposerBased(phpunit: true, laravel: true)
    ->withImportNames()
    ->withAttributesSets()
    ->withSets(
        [
            LaravelSetList::LARAVEL_CODE_QUALITY,
            LaravelSetList::LARAVEL_COLLECTION,
            LaravelSetList::LARAVEL_IF_HELPERS,
            //            LaravelSetList::LARAVEL_STATIC_TO_INJECTION,
            LaravelSetList::LARAVEL_TYPE_DECLARATIONS,
            LaravelSetList::LARAVEL_TESTING,
            LaravelSetList::LARAVEL_FACTORIES,
            LaravelSetList::LARAVEL_ARRAYACCESS_TO_METHOD_CALL,
            LaravelSetList::LARAVEL_ARRAY_STR_FUNCTION_TO_STATIC_CALL,
            TypefinderSetList::TYPEFINDER,
        ]
    )
    // Only the shared-props rule from Typefinder's INERTIA set: pages are not
    // tagged with #[TypefinderPage], so AddTypefinderPageRector stays out.
    ->withRules([
        SyncSharedPropsShapeRector::class,
    ])
    ->withConfiguredRule(
        RouteActionCallableRector::class,
        [
            'NAMESPACES' => ['App\\Http\\Controllers\\'],
        ]
    )
    ->withPaths([
        __DIR__.'/app',
        __DIR__.'/bootstrap',
        __DIR__.'/config',
        __DIR__.'/database',
        __DIR__.'/public',
        __DIR__.'/resources',
        __DIR__.'/routes',
        __DIR__.'/tests',
    ])
    // On the bind mount, not the container's /tmp: a run as root (sail exec)
    // left root-owned cache files there that the sail user cannot overwrite.
    // That covers Rector's internal PHPStan container cache too, which
    // otherwise lands in /tmp/cache.
    ->withCache(
        cacheDirectory: __DIR__.'/storage/framework/cache/rector',
        containerCacheDirectory: $containerCacheDirectory,
    )
    ->withSkipPath(__DIR__.'/bootstrap/cache')
    ->withSkip([
        // A stub until the month feature fills it in: Rector would remove its empty method and unused parameters, and
        // with them the seam the controller calls.
        __DIR__.'/app/Utilities/ReadingGuard.php',
        // It strips any authorize() that ends in `return true`, including
        // ones that abort(404) first so a foreign record answers 404 before
        // validation, silently dropping the ownership check.
        RemoveDefaultAuthorizeTrueFromFormRequestRector::class,
    ]);
