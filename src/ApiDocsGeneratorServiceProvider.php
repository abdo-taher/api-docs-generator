<?php

namespace YourName\ApiDocsGenerator;

use Illuminate\Support\ServiceProvider;
use YourName\ApiDocsGenerator\Console\GenerateApiDocsJson;

class ApiDocsGeneratorServiceProvider extends ServiceProvider
{
    public function register()
    {
        \->mergeConfigFrom(__DIR__.'/../config/api-docs-generator.php', 'api-docs-generator');
    }

    public function boot()
    {
        \->publishes([
            __DIR__.'/../config/api-docs-generator.php' => config_path('api-docs-generator.php'),
        ], 'api-docs-generator-config');

        \->loadViewsFrom(__DIR__.'/../resources/views', 'api-docs-generator');

        \->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if (\->app->runningInConsole()) {
            \->commands([
                GenerateApiDocsJson::class,
            ]);
        }
    }
}
