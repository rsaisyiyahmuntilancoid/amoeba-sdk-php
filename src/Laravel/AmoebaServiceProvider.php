<?php

declare(strict_types=1);

namespace Amoeba\ServiceIntelligence\Laravel;

use Amoeba\ServiceIntelligence\AmoebaClient;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class AmoebaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AmoebaClient::class, function ($app): AmoebaClient {
            $cfg = $app['config']->get('amoeba', []);
            return new AmoebaClient($cfg);
        });
    }

    public function boot(): void
    {
        if (class_exists(Route::class)) {
            Route::get('/health/live', fn () => response()->json(['status' => 'alive'], 200));
            Route::get('/health/ready', fn () => response()->json(['status' => 'ready'], 200));
        }
    }
}
