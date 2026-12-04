<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\NextgenProtocol;
use App\Services\Ledger;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * NextGen's game server, as the client calls it: `<gdmRequest>` XML POSTed to
 * `/nextgen/{session}/spin` (the page's nyxroot), its `<payload>` the message.
 * `{session}` is our game-session token. See {@see NextgenProtocol}.
 */
class NextgenController extends Controller
{
    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function spin(Request $request, string $token): Response
    {
        $payload = preg_match('#<payload>(.*?)</payload>#s', (string) $request->getContent(), $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_XML1) : '';
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game || $payload === ''
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Nextgen) {
            return $this->xml('<?xml version="1.0" encoding="UTF-8"?><GDMRESPONSE><SUCCESS>false</SUCCESS><PAYLOAD><![CDATA[&MSGID=ERROR&EID=2&]]></PAYLOAD></GDMRESPONSE>');
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();

        $reply = DB::transaction(function () use ($session, $payload) {
            $context = new GameContext($session->user, $session->game, $this->ledger, $this->banker);

            return app(NextgenProtocol::class)->dispatch($context, $payload);
        });

        return $this->xml($reply);
    }

    private function xml(string $body): Response
    {
        return response($body, 200, ['Content-Type' => 'text/xml; charset=UTF-8', 'Cache-Control' => 'no-store', 'Access-Control-Allow-Origin' => '*']);
    }
}
