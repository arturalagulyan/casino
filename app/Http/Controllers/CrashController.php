<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameTemplate;
use App\Services\Banker;
use App\Services\GamePlay\Crash\CrashWallet;
use App\Services\GamePlay\Crash\PlinkoServer;
use App\Services\GamePlay\GameContext;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The HTTP side of the crash games (Betboy's "Crash Games"), under
 * /crash/{session}: what each client asks its session host for besides the
 * game socket (that one is game:socket's — see CrashHub).
 *
 *   Aviator   sp/aviator_spribe/demo.php   the SmartFox server to connect to
 *   JetX      sg/negotiate.php, start.php  the SignalR handshake
 *   Plinko    st/ws                        GraphQL — the whole game ({@see PlinkoServer})
 */
class CrashController extends Controller
{
    /** Aviator's config: its SmartFox client connects to host:port/BlueBox/websocket, which our page maps to game:socket. */
    public function aviatorConfig(Request $request, string $token): JsonResponse
    {
        abort_unless(CrashWallet::find($token), 404);
        $secure = $request->isSecure();
        $server = ['host' => $request->getHost(), 'port' => (int) ($request->getPort() ?: ($secure ? 443 : 80)), 'useSSL' => $secure,
            'zone' => 'aviator_core', 'debug' => false];

        return response()->json(['brandLogo' => '', 'brandName' => 'casino', 'ws' => $server, 'servers' => [$server],
            'userWithOperator' => true, 'isEmbeddedVideoHidden' => true, 'isLiveBetsAndStatisticsHidden' => true, 'isLogoUrlHidden' => true,
            'isShowActivePlayersWidget' => false, 'isShowTotalWinWidget' => false, 'isPodSelectAvailable' => false,
            'chat' => ['isEnabled' => false, 'isGifsEnabled' => false, 'maxMessageLength' => 160, 'maxMessages' => 70, 'promo' => ['isEnabled' => false],
                'rain' => ['defaultNumOfUsers' => 5, 'isEnabled' => false, 'maxNumOfUsers' => 10, 'minNumOfUsers' => 3, 'rainMaxBet' => 10, 'rainMinBet' => 0.1],
                'sendMessageDelay' => 5000]], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * Plinko's SvelteKit app names its files from the host root (`/st/_app/…`);
     * Betboy's session host redirected those to the static host, ours to the bundle.
     */
    public function plinkoStatic(string $path): RedirectResponse
    {
        $template = GameTemplate::query()->where('client_protocol', ClientProtocol::Crash)->get()
            ->first(fn ($t) => ($t->bonus_config['crash']['kind'] ?? null) === 'plinko' && $t->activeBundle);
        abort_unless($template && ! str_contains($path, '..'), 404);

        return redirect(url("/games/{$template->code}~v{$template->activeBundle->version}/st/{$path}"), 302, ['Cache-Control' => 'public, max-age=3600']);
    }

    public function empty(): Response
    {
        return response('', 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }

    /** JetX's SignalR negotiate: the socket lives at Url (+ /connect), which our page maps to game:socket. */
    public function negotiate(string $token): JsonResponse
    {
        abort_unless(CrashWallet::find($token), 404);

        return response()->json([
            'Url' => '/crash/'.$token.'/sg/jetx_ssg/ws', 'ConnectionToken' => base64_encode(random_bytes(48)),
            'ConnectionId' => (string) Str::uuid(), 'KeepAliveTimeout' => 20.0, 'DisconnectTimeout' => 30.0, 'ConnectionTimeout' => 110.0,
            'TryWebSockets' => true, 'ProtocolVersion' => '1.5', 'TransportConnectTimeout' => 5.0, 'LongPollDelay' => 0.0,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function start(): JsonResponse
    {
        return response()->json(['Response' => 'started'], 200, ['Cache-Control' => 'no-store']);
    }

    /** Plinko's GraphQL endpoint. */
    public function graphql(Request $request, string $token, PlinkoServer $plinko): Response
    {
        $session = CrashWallet::find($token);
        if (! $session) {
            return response('{"errors":[{"message":"session expired"}]}', 401, ['Content-Type' => 'application/json']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $body = json_decode((string) $request->getContent(), true);
        $reply = DB::transaction(fn () => $plinko->handle(
            new GameContext($session->user, $session->game, app(Ledger::class), app(Banker::class)), is_array($body) ? $body : []));

        return response($reply, 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }
}
