<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\PushGamingProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Push Gaming's game server, as its client calls it: JSON over HTTP on
 * `{REQUESTURL}/<path>`, REQUESTURL being /pushgaming/{session}/engine? here —
 * the path in the query string, as Betboy's `WebEngine.php?/actions-v2` has it.
 * See {@see PushGamingProtocol}.
 */
class PushGamingController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function engine(Request $request, string $token): JsonResponse|Response
    {
        $session = $this->session($token);
        if ($session === null) {
            return response()->json(['message' => 'Session expired', 'details' => ['code' => ['session_expired']]], 401, ['Cache-Control' => 'no-store']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        // "engine?/config?meshSessionId=…": the path is the query string's first part
        $path = '/'.trim((string) strtok(urldecode((string) $request->server('QUERY_STRING')), '&?='), '/');
        $body = (array) (json_decode((string) $request->getContent(), true) ?? []);

        [$reply, $status] = DB::transaction(fn () => app(PushGamingProtocol::class)
            ->dispatch(new GameContext($session->user, $session->game, $this->ledger, $this->banker), $request->method(), $path, $body));

        return $reply === null ? response('', $status, ['Cache-Control' => 'no-store'])
            : response()->json($reply, $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function session(string $token): ?GameSession
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::PushGaming) {
            return null;
        }

        return $session;
    }
}
