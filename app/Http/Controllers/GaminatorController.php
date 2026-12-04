<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\GaminatorProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Gaminator's game server, as the client calls it: `GET
 * /gaminator/{session}/spin?params={"command":…,"params":{…}}` (`{session}`
 * is our game-session token). See {@see GaminatorProtocol}.
 */
class GaminatorController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function spin(Request $request, string $token): JsonResponse
    {
        $q = (array) (json_decode((string) $request->query('params', ''), true) ?? []);
        $cmd = is_string($q['command'] ?? null) ? $q['command'] : '';
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game || $cmd === ''
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Gaminator) {
            return $this->json(['command' => $cmd, 'params' => (object) [], 'error' => 1]);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();

        $reply = DB::transaction(function () use ($session, $cmd, $q) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(GaminatorProtocol::class)->dispatch($context, $cmd, (array) ($q['params'] ?? []));
        });

        return $this->json($reply);
    }

    /** @param array<string, mixed> $reply */
    private function json(array $reply): JsonResponse
    {
        return response()->json($reply, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }
}
