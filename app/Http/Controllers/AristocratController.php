<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\AristocratProtocol;
use App\Services\Ledger;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Aristocrat's game server, as the client calls it: `POST
 * /aristocrat/{session}/spin` with form fields `cmd=…&session=…&…` (the
 * *_html client also repeats them in the query string). `{session}` is our
 * game-session token. See {@see AristocratProtocol}.
 */
class AristocratController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function spin(Request $request, string $token): Response
    {
        $fields = array_merge($request->query(), $request->post());
        $cmd = is_string($fields['cmd'] ?? null) ? $fields['cmd'] : '';
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template.activeBundle', 'game.shop'])->first();
        if (! $session || ! $session->game || $cmd === ''
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Aristocrat) {
            return $this->json(['status' => 'fail', 'error' => 'SESSION_NOT_FOUND', 'content' => null]);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $template = $session->game->template;
        $root = '/games/'.$template->code.'~v'.($template->activeBundle->version ?? 1).'/';
        $args = array_diff_key($fields, ['cmd' => 1, 'session' => 1]);

        $reply = DB::transaction(function () use ($session, $cmd, $args, $fields, $root) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(AristocratProtocol::class)->dispatch($context, $cmd, $args, (string) ($fields['session'] ?? $session->token), $root);
        });

        return $this->json($reply);
    }

    /** @param array<string, mixed> $reply */
    private function json(array $reply): Response
    {
        return response(AristocratProtocol::encode($reply), 200, ['Content-Type' => 'application/json',
            'Cache-Control' => 'no-store', 'Access-Control-Allow-Origin' => '*']);
    }
}
