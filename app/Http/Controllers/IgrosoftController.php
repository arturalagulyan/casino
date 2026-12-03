<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\IgrosoftProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Igrosoft's game server, as the client calls it: `POST
 * /igrosoft/{session}/spin?<game>/<token>/<cmd>` with a `{"req-id":…}` JSON
 * body (`{session}` is our game-session token; the client's own token is
 * empty). See {@see IgrosoftProtocol}.
 */
class IgrosoftController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function spin(Request $request, string $token): JsonResponse
    {
        $query = (string) $request->server('QUERY_STRING', '');
        $cmd = preg_match('#^[a-z0-9]*/[^/]*/([a-z]+)$#', urldecode($query), $m) ? $m[1] : '';
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game || $cmd === ''
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Igrosoft) {
            return $this->json(['cmd' => $cmd, 'error' => 'Session expired']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $body = (array) (json_decode((string) $request->getContent(), true) ?? []);

        $reply = DB::transaction(function () use ($session, $cmd, $body) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(IgrosoftProtocol::class)->dispatch($context, $cmd, $body);
        });

        return $this->json($reply);
    }

    /** @param array<string, mixed> $reply */
    private function json(array $reply): JsonResponse
    {
        return response()->json($reply, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }
}
