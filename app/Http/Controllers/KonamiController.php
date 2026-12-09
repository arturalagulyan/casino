<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\KonamiOgsProtocol;
use App\Services\GamePlay\Protocol\KonamiProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Konami's Socket.IO server, as our page's shim calls it: each event the
 * client emits on `/game` is POSTed as `[event, data]` to /konami/{session};
 * the reply lists the events to hand back, `[[event, data], …]`. `{session}` is
 * our game-session token. See {@see KonamiProtocol}.
 */
class KonamiController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function emit(Request $request, string $token): JsonResponse
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        $msg = (array) (json_decode((string) $request->getContent(), true) ?? []);
        if (! $session || ! $session->game || ! is_string($msg[0] ?? null)
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Konami) {
            return response()->json([['notice', ['slug' => 'disconnect']]], 200, ['Cache-Control' => 'no-store']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();

        $events = DB::transaction(function () use ($session, $msg) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(KonamiProtocol::class)->dispatch($context, $msg[0], (array) ($msg[1] ?? []));
        });

        return response()->json($events, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Konami's "All Aboard" (OGS) server: the client POSTs JSON (as text/plain) to
     * its ENDPOINT, /konami-ogs/{session}? followed by the command (initialize,
     * play, …). See {@see KonamiOgsProtocol}.
     */
    public function ogs(Request $request, string $token): \Illuminate\Http\Response
    {
        $command = trim(urldecode((string) $request->server('QUERY_STRING', '')), '/');
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::KonamiOgs) {
            return response('{"error":"Session expired","lookup":0}', 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $body = (array) (json_decode((string) $request->getContent(), true) ?? []);

        $reply = DB::transaction(function () use ($session, $command, $body) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(KonamiOgsProtocol::class)->dispatch($context, $command, $body);
        });
        // the loader's base: root-relative on Betboy's static host — here, the game in its bundle
        if ($command === 'initialize' && isset($reply['baseURL']) && ($bundle = $session->game->template->activeBundle)) {
            $reply['baseURL'] = url("/games/{$session->game->template->code}~v{$bundle->version}").'/'.trim((string) $reply['baseURL'], '/').'/';
        }

        // as text: the client parses the reply itself (a JSON content type would have jQuery parse it first)
        return response((string) json_encode($reply, JSON_UNESCAPED_SLASHES), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
