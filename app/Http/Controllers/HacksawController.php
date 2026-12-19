<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\HacksawProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Hacksaw Gaming's RGS, as its client calls it: `{env}/play/…` (JSON POSTs) and
 * `{env}/meta/gameInfo` — env is /hacksaw/{session} here ({session} is our
 * game-session token). See {@see HacksawProtocol}.
 */
class HacksawController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function handle(Request $request, string $token, string $path): JsonResponse
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Hacksaw) {
            return response()->json(['statusCode' => 5, 'statusMessage' => 'Session expired'], 200, ['Cache-Control' => 'no-store']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $body = (array) (json_decode((string) $request->getContent(), true) ?? []);
        $currency = self::currency($session);

        $reply = DB::transaction(function () use ($session, $path, $body, $currency) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(HacksawProtocol::class)->dispatch($context, $path, $body, $currency);
        });

        return response()->json($reply, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /** The player's currency, as the client formats it (amounts are cents: two decimals). */
    public static function currency(GameSession $session): string
    {
        $c = $session->user?->currency ?? $session->game?->shop?->currency;
        $iso = $c instanceof \BackedEnum ? (string) $c->value : (string) $c;

        return in_array($iso, ['JPY', 'KRW', 'IDR', 'VND'], true) || $iso === '' ? 'NAN' : $iso;
    }
}
