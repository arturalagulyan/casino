<?php

use App\Http\Middleware\EnsurePlayer;
use App\Http\Middleware\ResolveApiKey;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // First-party player casino — served at the site root, `web` guard.
            Route::middleware('web')->group(__DIR__.'/../routes/frontend.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'api.key' => ResolveApiKey::class,
            'player' => EnsurePlayer::class,
        ]);

        // Served behind the host Apache (slotpol.eu, TLS) -> Docker nginx ->
        // php-fpm. Trust the forwarded scheme/host/port so generated URLs are
        // https:// on the domain instead of the inner http hop.
        $middleware->trustProxies(at: '*');

        // Legacy game bundles POST here cross-site from an <iframe> with a
        // game-session token — no CSRF cookie.
        $middleware->validateCsrfTokens(except: [
            'game/*/server',
            'games/*/gs2c/v3/gameService',
            'playngo/*/server',
            'apollo/*',
            'merkur/*',
            'igt/*',
            'novoline/*',
            'booongo/*',
            'egt/*',
            'pragmatic/*',
            'playtech/*', 'wazdan/*', 'microgaming/*', 'playson/*', 'igrosoft/*', 'kajot/*', 'konami/*', 'konami-ogs/*', 'mascot/*', 'hacksaw/*', 'relax/*', 'pushgaming/*', 'nolimit/*', 'betsoft/*', 'wmg/*', 'keno/*', 'aristocrat/*', 'quickspin/*', 'nextgen/*', 'rpls/*', 'crash/*', 'games/*/commonStatic/validate.json',
            'wz/common/envelope.json',
            'wz/common/api.json',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
