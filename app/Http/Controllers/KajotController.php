<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\KajotProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Kajot's hosts, as the client calls them. Our page sets GAMEURL to
 * /kajot/{session}: the client loads `config/config.php` from there (its server
 * URLs — ours) and `config/translations.js` (the bundle's), then calls
 * `/kajot/{session}/engine?<path>` (the REST path rides in the query string).
 * `{session}` is our game-session token. See {@see KajotProtocol}.
 */
class KajotController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    /** The client's server config: every URL ours (no history, no websocket). */
    public function config(string $token): Response
    {
        $server = json_encode(url("/kajot/{$token}/engine").'?', JSON_UNESCAPED_SLASHES);
        $js = <<<JS
var ServerConfig = (function () {
var serverUrl = {$server};
return {
getRegulationURL: function () { return serverUrl + "/api/{server_api}/casinos/{casino_id}/sessions/{session_id}/regulations/{legislation}"; },
getInitUrl: function () { return serverUrl + "/api/{server_api}/casinos/{casino_id}/games/{game_id}/sessions"; },
getAddUrl: function () { return serverUrl + "/api/{server_api}/casinos/{casino_id}/sessions/{session_id}/rounds/{round_id}/add"; },
getUpdateUrl: function () { return serverUrl + "/api/{server_api}/casinos/{casino_id}/sessions/{session_id}/rounds/{round_id}/update"; },
getBalanceUrl: function () { return serverUrl + "/api/{server_api}/casinos/{casino_id}/sessions/{session_id}/balance"; },
getHistoryUrl: function () { return ""; },
getSettingsUrl: function () { return serverUrl + "/api/environment/casinos/{casino_id}/games/{game_id}/settings?currency={currency}"; },
getParagraphUrl: function () { return ""; },
getCloseUrl: function () { return serverUrl + "/api/{server_api}/casinos/{casino_id}/sessions/{session_id}"; },
debug: function () {}
};
})();
JS;

        return response($js, 200, ['Content-Type' => 'application/javascript', 'Cache-Control' => 'no-store']);
    }

    /** The shared translations: the bundle's copy. */
    public function translations(string $token): RedirectResponse|Response
    {
        $session = GameSession::query()->where('token', $token)->with('game.template')->first();
        $code = $session?->game?->template?->code;

        return $code ? redirect(url("/games/{$code}/config/translations.js")) : response('', 404);
    }

    public function engine(Request $request, string $token): JsonResponse
    {
        $path = urldecode((string) $request->server('QUERY_STRING', ''));
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game || ! str_starts_with($path, '/')
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Kajot) {
            return response()->json(['success' => 0, 'error' => 'SESSION_EXPIRED', 'message' => 'Session expired'], 200, ['Cache-Control' => 'no-store']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $params = $request->request->all() ?: (array) (json_decode((string) $request->getContent(), true) ?? []);

        $reply = DB::transaction(function () use ($session, $request, $path, $params) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(KajotProtocol::class)->dispatch($context, $request->method(), $path, $params);
        });

        return response()->json($reply, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }
}
