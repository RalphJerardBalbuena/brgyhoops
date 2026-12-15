<?php

namespace App\Providers;

use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('production')) {
            self::useCanonicalUrls($this->app['url'], (string) config('app.url'));
        }
    }

    /**
     * Build every generated URL (including password-reset links in emails)
     * from APP_URL instead of the request's Host header, so a forged Host
     * header cannot point links at another site.
     */
    public static function useCanonicalUrls(UrlGenerator $url, string $appUrl): void
    {
        $appUrl = rtrim($appUrl, '/');

        if ($appUrl === '') {
            return;
        }

        $url->forceRootUrl($appUrl);

        if (str_starts_with(strtolower($appUrl), 'https://')) {
            $url->forceScheme('https');
        }
    }
}
