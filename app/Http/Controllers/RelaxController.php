<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\RelaxProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Relax Gaming's game server, as its client calls it: JSON POSTed to
 * `{server}?/<action>` — the server is /relax/{session}/engine here ({session}
 * is our game-session token), the action in the query string as Betboy's
 * `WebEngine.php?/play` has it. See {@see RelaxProtocol}. Besides: the client
 * config the page's CONFIGURL leads to (cdnconfig → clientconfig).
 */
class RelaxController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function engine(Request $request, string $token): JsonResponse
    {
        $session = $this->session($token);
        if ($session === null) {
            return response()->json(['errorCode' => 'SESSION_EXPIRED', 'errorMessage' => 'Session expired', 'status' => 'error'], 200, ['Cache-Control' => 'no-store']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        // "engine?/play" — the action is the query string's first part
        $action = trim((string) strtok(urldecode((string) $request->server('QUERY_STRING')), '&?='), '/');
        $body = (array) (json_decode((string) $request->getContent(), true) ?? []);
        $currency = self::currency($session);

        $reply = DB::transaction(function () use ($session, $action, $body, $currency) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(RelaxProtocol::class)->dispatch($context, $action, $body, $currency);
        });

        return response()->json($reply, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /** CONFIGURL: where the client config is. */
    public function cdnconfig(string $token): JsonResponse
    {
        return response()->json(['clientconfigurl' => url("/relax/{$token}/clientconfig")], 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /** The client config Betboy served (UI switches), its server ours. */
    public function clientconfig(string $token): Response
    {
        $session = $this->session($token);
        $bundle = $session?->game?->template?->activeBundle;
        $rel = $bundle?->filePath('relax-clientconfig.json');
        if ($session === null || $rel === null) {
            abort(404);
        }
        $body = str_replace(['{{RG_SERVER}}', '{{RG_ROOT}}'],
            [url("/relax/{$token}/engine").'?', url("/games/{$session->game->template->code}~v{$bundle->version}").'/'],
            (string) $bundle->disk()->get($rel));

        return response($body, 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }

    private function session(string $token): ?GameSession
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Relax) {
            return null;
        }

        return $session;
    }

    /** The player's currency for stats.currency: none (the client then shows bare amounts), as Betboy's demo. */
    public static function currency(GameSession $session): string
    {
        return '';
    }
}
