<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\PlaysonProtocol;
use App\Services\Ledger;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Playson's game server, as the client calls it: `POST
 * /playson/{session}/engine?r=…&gid=…` with a `<client command="…">` XML body
 * (`{session}` is our game-session token). See {@see PlaysonProtocol}.
 */
class PlaysonController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function engine(Request $request, string $token): Response
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Playson) {
            return $this->xml('<server status="sessionlost"><extra><error code="SESSION_LOST"><msg></msg></error></extra></server>');
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $body = (string) $request->getContent();

        $reply = DB::transaction(function () use ($session, $body) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(PlaysonProtocol::class)->dispatch($context, $body);
        });

        return $this->xml($reply);
    }

    private function xml(string $body): Response
    {
        return response($body, 200, ['Content-Type' => 'text/xml; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
