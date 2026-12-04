<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\RplsProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The rpls game server, as its adapter calls it: JSON POSTed to
 * `/rpls/{session}/ah/spin.php?action=…`. `{session}` is our game-session
 * token. See {@see RplsProtocol}.
 */
class RplsController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function spin(Request $request, string $token): JsonResponse
    {
        $action = (string) $request->query('action', '');
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game || $action === ''
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Rpls) {
            return $this->json(['result' => null, 'error' => 'session expired', 'code' => 401]);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $body = (array) (json_decode((string) $request->getContent(), true) ?? []);

        $reply = DB::transaction(function () use ($session, $action, $body) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(RplsProtocol::class)->dispatch($context, $action, $body);
        });

        return $this->json($reply);
    }

    /** @param array<string, mixed> $reply */
    private function json(array $reply): JsonResponse
    {
        return response()->json($reply, 200, ['Cache-Control' => 'no-store', 'Access-Control-Allow-Origin' => '*'], JSON_UNESCAPED_SLASHES);
    }
}
