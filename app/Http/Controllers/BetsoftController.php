<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\BetsoftProtocol;
use App\Services\Ledger;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Betsoft's game server, as its client calls it: a form in, a query string out. */
class BetsoftController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function spin(Request $request, string $token): Response
    {
        $session = $this->session($token);
        if ($session === null) {
            return $this->reply('RESULT=SESSION_EXPIRED&ERRORCATEGORY=FATAL&ERRORTEXT=SESSION_EXPIRED&END=0');
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $form = array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $request->request->all());

        return $this->reply(DB::transaction(fn () => app(BetsoftProtocol::class)
            ->dispatch(new GameContext($session->user, $session->game, $this->ledger, $this->banker), $form)));
    }

    private function reply(string $body): Response
    {
        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    private function session(string $token): ?GameSession
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Betsoft) {
            return null;
        }

        return $session;
    }
}
