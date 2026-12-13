<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\WmgProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * WMG's hosts, as the client calls them: REQUESTLINK (`/wmg/{session}/engine`, a JSON
 * message per POST) and SESSIONBASE (`/wmg/{session}/`, its client-config list).
 * `{session}` is our game-session token. See {@see WmgProtocol}.
 */
class WmgController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    /** Operators' names and 18+ links, keyed by client id — none of ours. */
    public function clientConfigs(): JsonResponse
    {
        return response()->json(new \stdClass, 200, ['Cache-Control' => 'no-store']);
    }

    public function engine(Request $request, string $token): Response
    {
        $msg = json_decode((string) $request->getContent(), true);
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! is_array($msg) || ! $session || ! $session->game
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Wmg) {
            return self::reply(['MTP' => 'WMG_ERROR', 'ERS' => '0001', 'ERC' => 'SESSION_EXPIRED']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();

        $reply = DB::transaction(function () use ($session, $msg) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(WmgProtocol::class)->dispatch($context, $msg);
        });

        return self::reply($reply);
    }

    /**
     * A reply as WMG's server sends it: JSON text served as text/html — the client
     * JSON.parses the body itself, so jQuery must not have parsed it already
     *
     * @param  array<string, mixed>  $reply
     */
    private static function reply(array $reply): Response
    {
        return response((string) json_encode($reply, JSON_UNESCAPED_SLASHES), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
