<?php

namespace App\Providers;

use App\Models\Plugin;
use App\Services\PluginManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class PluginServiceProvider extends ServiceProvider
{
    /**
     * Register plugin services into the application container.
     *
     * @return void
     */
    public function register(): void
    {
        $this->app->singleton(PluginManager::class, function ($app) {
            return new PluginManager();
        });
    }

    /**
     * Bootstrap plugin services and auto-load active plugins.
     *
     * @return void
     */
    public function boot(): void
    {
        if (PluginManager::shouldSkipPluginBoot()) {
            return;
        }

        if ($this->app->runningInConsole()) {
            try {
                if (!Schema::hasTable('plugins')) {
                    return;
                }
            } catch (\Throwable $e) {
                return;
            }
        }

        try {
            $pluginManager = $this->app->make(PluginManager::class);
            $activePlugins = Plugin::where('is_active', true)->get();
        } catch (\Throwable $e) {
            Log::error('Failed to query active plugins: ' . $e->getMessage());
            return;
        }

        foreach ($activePlugins as $pluginRecord) {
            try {
                $instance = $pluginManager->bootInstance($pluginRecord);

                if ($instance) {
                    $this->app->register($instance);

                    if (method_exists($instance, 'getSubscribedEvents')) {
                        $subscribedEvents = $instance->getSubscribedEvents();

                        foreach ($subscribedEvents as $eventClass => $methodName) {
                            Event::listen($eventClass, [$instance, $methodName]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::error("Failed to boot plugin [{$pluginRecord->type}/{$pluginRecord->provider}]: " . $e->getMessage());
            }
        }
    }
}
