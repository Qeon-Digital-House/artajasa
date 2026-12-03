<?php

namespace Rrq\ArtaJasa;

use Illuminate\Support\ServiceProvider;

class ArtaJasaServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/artajasa.php' => config_path('artajasa.php'),
        ], 'artajasa-config');
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/artajasa.php', 'artajasa');

        $this->app->singleton(Client::class, function ($app) {
            return new Client($app['config']->get('artajasa', []), $app['events']);
        });
    }
}
