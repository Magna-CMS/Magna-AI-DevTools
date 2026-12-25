<?php

declare(strict_types=1);

namespace Magna\DevTools;

use Illuminate\Support\ServiceProvider;

/**
 * Registers Magna AI DevTools with a Laravel application.
 *
 * Phase 1 ships knowledge only: this provider makes the documentation
 * publishable and does nothing at runtime. Boost discovers the guideline and
 * skills from resources/boost on its own, without this provider.
 */
final class DevToolsServiceProvider extends ServiceProvider
{
    public const DOCS_TAG = 'magna-devtools-docs';

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            self::docsPath() => $this->app->basePath('docs/magna-devtools'),
        ], self::DOCS_TAG);
    }

    /**
     * Absolute path of the package's docs/ directory.
     */
    public static function docsPath(): string
    {
        return dirname(__DIR__).DIRECTORY_SEPARATOR.'docs';
    }
}
