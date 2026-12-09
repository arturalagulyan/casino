<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\MascotProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Mascot Gaming's game server, as its client calls it: JSON POSTed to
 * window.serverUrl — /mascot/{session}/spin.php here ({session} is our
 * game-session token). See {@see MascotProtocol}.
 */
class MascotController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function spin(Request $request, string $token): JsonResponse
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Mascot) {
            return response()->json(['error' => 'Request failed with status code 404'], 404, ['Cache-Control' => 'no-store']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $body = (array) (json_decode((string) $request->getContent(), true) ?? []);

        $reply = DB::transaction(function () use ($session, $body) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(MascotProtocol::class)->dispatch($context, $body);
        });

        return response()->json($reply, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }
}
