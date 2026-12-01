<?php

namespace App\Services\GamePlay\Crash;

use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Websocket;

/**
 * game:socket's crash-game connections. A crash client's socket URL carries
 * `/crash/<session token>` in its path (our page points the client there,
 * see GameAssetController); each such connection gets its own
 * {@see CrashTable}, speaking the game's wire ({@see self::wireFor()}).
 */
class CrashHub
{
    /** @var array<int, CrashTable> by connection id */
    private array $tables = [];

    public function __construct(private readonly ?Scheduler $scheduler = null) {}

    /** The session token in a crash socket's request path, if it is one. */
    public static function token(string $uri): ?string
    {
        return preg_match('#/crash/([A-Za-z0-9]{16,64})(?:[/?]|$)#', $uri, $m) ? $m[1] : null;
    }

    /** A socket opened: true when it is a crash game's (and it is now served). */
    public function connect(TcpConnection $conn, string $uri): bool
    {
        $token = self::token($uri);
        if ($token === null) {
            return false;
        }
        $session = CrashWallet::find($token);
        $kind = (string) ($session?->game?->template?->bonus_config['crash']['kind'] ?? '');
        $wire = self::wireFor($kind);
        if ($wire === null) {
            $conn->close();

            return true;
        }
        if ($wire->binary()) {
            $conn->websocketType = Websocket::BINARY_TYPE_ARRAYBUFFER;
        }
        $table = new CrashTable(new CrashWallet($token), $wire, $this->scheduler ?? new WorkermanScheduler,
            fn (string $frame) => $conn->send($frame), $kind);
        $this->tables[$conn->id] = $table;
        $table->start();

        return true;
    }

    /** A frame: true when it belonged to a crash table. */
    public function message(TcpConnection $conn, string $data): bool
    {
        $table = $this->tables[$conn->id] ?? null;
        if ($table === null) {
            return false;
        }
        $table->message($data);

        return true;
    }

    public function close(TcpConnection $conn): void
    {
        if (isset($this->tables[$conn->id])) {
            $this->tables[$conn->id]->close();
            unset($this->tables[$conn->id]);
        }
    }

    public static function wireFor(string $kind): ?CrashWire
    {
        return match ($kind) {
            'aviator' => new AviatorWire,
            'rocketman' => new RocketmanWire,
            'jetx' => new JetxWire,
            default => null,
        };
    }
}
