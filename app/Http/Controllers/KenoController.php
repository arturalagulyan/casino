<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Keno\KenoServer;
use App\Services\GamePlay\Protocol\KenoProtocol;
use App\Services\Ledger;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Keno Austria's SESSION (`/keno/{session}/engine?`): one form post per command
 * (c, p, x), answered as text. `{session}` is our game-session token. Tickets
 * due are settled first, so a player watching sees theirs paid without waiting
 * for keno:settle. See {@see KenoProtocol}.
 */
class KenoController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function engine(Request $request, string $token, KenoServer $server, KenoProtocol $protocol): Response
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game || ! $session->user
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Keno) {
            return self::reply('-101');   // the client's "logged out": back to its login form
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $cmd = (string) $request->input('c', '');
        if (in_array($cmd, ['103', '903', '904'], true)) {
            $server->settleDue();
        }

        $reply = DB::transaction(fn () => $protocol->handle(
            new GameContext($session->user, $session->game, $this->ledger, $this->banker), $cmd, (string) $request->input('p', '')));

        return self::reply($reply);
    }

    private static function reply(string $body): Response
    {
        return response($body, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
