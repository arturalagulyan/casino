<?php

namespace App\Http\Controllers;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Nolimit\Rc4;
use App\Services\GamePlay\Protocol\NolimitProtocol;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Nolimit City's game server, as its client calls it: `{SESSION}/socket.php`
 * names a socket, whose messages the mirrored client sends here one by one over
 * HTTP (see NolimitMirror) — still scrambled, answered as the socket would.
 * SESSION is /nolimit/{session} here.
 */
class NolimitController extends Controller
{
    private const string KEY = '1';

    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public function open(string $token): JsonResponse
    {
        if ($this->session($token) === null) {
            return $this->reply(['error' => 'Session expired', 'code' => 'BAD_SESSION']);
        }

        return $this->reply(['url' => (string) preg_replace('#^http#', 'ws', url("/nolimit/{$token}/ws")), 'key' => self::KEY]);
    }

    public function message(Request $request, string $token): JsonResponse
    {
        $session = $this->session($token);
        if ($session === null) {
            return $this->reply(['error' => 'Session expired', 'code' => 'BAD_SESSION']);
        }
        $message = json_decode((string) Rc4::decrypt(self::KEY, trim((string) $request->getContent())), true);
        if (! is_array($message)) {
            return $this->reply(['error' => 'wrong message', 'code' => 'BAD_REQUEST']);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();

        return $this->reply(DB::transaction(fn () => app(NolimitProtocol::class)
            ->dispatch(new GameContext($session->user, $session->game, $this->ledger, $this->banker), $message)));
    }

    /** @param array<string, mixed> $data */
    private function reply(array $data): JsonResponse
    {
        return response()->json($data, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function session(string $token): ?GameSession
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Nolimit) {
            return null;
        }

        return $session;
    }
}
