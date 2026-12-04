<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\QuickspinProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Quickspin's game server, as the client calls it: JSON POSTs (and a GET or
 * two) to `/quickspin/{session}/engine?<path>` — the client appends its paths
 * (`/game/play/`, …) to SESSION, which ends in `?`. `{session}` is our
 * game-session token. See {@see QuickspinProtocol}.
 */
class QuickspinController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function engine(Request $request, string $token): JsonResponse
    {
        $path = urldecode((string) $request->server('QUERY_STRING', ''));
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game || ! str_starts_with($path, '/')
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Quickspin) {
            return $this->json(['error' => 'Session expired', 'errorCode' => 'INVALID_SESSION']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        // a POSTed JSON body — or (a JSONP GET) the parameters in the path's own query string
        parse_str((string) (explode('?', $path, 2)[1] ?? ''), $query);
        $body = (array) (json_decode((string) $request->getContent(), true) ?? []) ?: array_diff_key($query, ['jsonp' => 1, '_' => 1]);

        $reply = DB::transaction(function () use ($session, $path, $body) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(QuickspinProtocol::class)->dispatch($context, $path, $body, $session->token);
        });

        // a JSONP request (the token, from the tournaments module): its callback wraps the reply
        parse_str((string) (explode('?', $path, 2)[1] ?? ''), $q);
        if (is_string($q['jsonp'] ?? null) && preg_match('/^[A-Za-z_$][\w$]*$/', $q['jsonp'])) {
            return response()->json($reply, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES)->setCallback($q['jsonp']);
        }

        return $this->json($reply);
    }

    /** @param array<string, mixed>|object $reply */
    private function json(array|object $reply): JsonResponse
    {
        return response()->json($reply, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }
}
