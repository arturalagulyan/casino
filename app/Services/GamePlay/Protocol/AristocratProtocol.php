<?php

namespace App\Services\GamePlay\Protocol;

use App\Services\GamePlay\Aristocrat\AristocratLibrary;
use App\Services\GamePlay\Engine\SlotEngine;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\SpinResult;

/**
 * Aristocrat's game server, our side: the client's form POSTs
 * (`cmd=<command>&session=…&…`) to `/aristocrat/{session}/spin`, answered
 * `{"status":"success","content":{…}}`.
 *
 *   sessionInfo / gameInit   the recorded ones with our balance (cents) and session
 *   gameSpin   {lines, bet, denomination}: stake taken (the game's cost × bet cents), a round
 *              drawn from the outcome library ({@see AristocratLibrary}), its whole
 *              win paid; its first reply served — its free spins are the next
 *              gameSpins (no stake). As on Aristocrat's server, a reply's balance
 *              has its own win in it (not yet the free spins still to come).
 *   gameGamble {color: red|black}: double or nothing on the last win ({@see SlotEngine::gamble})
 *   gameTakeWin, gamePing, gameRefreshBalance, sessionPing: the balance
 *   gameLanguage (*_at): where its language files are — our bundle
 *
 * Rounds are recorded at bet 1 (1 cent a line, every line — the line count is
 * fixed); served at bet b, every cents amount is × b.
 */
class AristocratProtocol
{
    /** Cents (or money) amounts in a reply, at any depth — all × the bet. */
    private const array MONEY_KEYS = ['win', 'o_win', 'cash', 'totalWin', 'resetTotalWin', 'freeTotalWin', 'detain_win', 'featureWin', 'featuresWin'];

    private const array SUITS = ['red' => ['heart', 'diamond'], 'black' => ['spade', 'club']];

    public function __construct(private readonly AristocratLibrary $library) {}

    /**
     * @param  array<string, mixed>  $args  the form fields
     * @param  string  $root  our bundle's root path (for gameLanguage)
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, string $cmd, array $args, string $session, string $root): array
    {
        $content = match ($cmd) {
            'sessionInfo' => $this->sessionInfo($context, $session),
            'gameInit' => $this->init($context, $session),
            'gameSpin' => $this->spin($context, $args),
            'gamePick' => $this->spin($context, $args, true),
            'gameGamble' => $this->gamble($context, $args),
            'gameTakeWin' => $this->takeWin($context),
            'gameLanguage' => ['languageUrl' => ['id' => 1, 'config_name' => 'game_url', 'config_value' => "{$root}at/", 'create_time' => '2022-07-22 16:46:06']],
            'gamePing', 'gameRefreshBalance', 'sessionPing', 'gameInfo' => ['balance' => $this->shownBalance($context)],
            'gameClose', 'sessionClose' => [],
            default => null,
        };
        if ($content === null || isset($content['error'])) {
            return ['status' => 'fail', 'microtime' => 0.0001, 'dateTime' => now()->format('Y-m-d H:i:s'),
                'error' => $content['error'] ?? 'WRONG_REQUEST', 'content' => null];
        }

        // the client checks each reply: hash = md5(session . dateTime . session . balance)
        $time = now()->format('Y-m-d H:i:s');
        $hash = md5($session.$time.$session.(array_key_exists('balance', $content) ? (string) $content['balance'] : 'undefined'));

        return ['status' => 'success', 'microtime' => '0.001234', 'dateTime' => $time, 'error' => null,
            'content' => ['cmd' => $cmd, 'session' => $session] + $content + ['hash' => $hash]];
    }

    /**
     * The reply as sent. The Cocos client (*_at) checks each one: `kid`'s 2nd and 4th
     * digits (of kid as a number, + 100000 if below) give N; `ts` = its first N
     * characters (a key) + HMAC-SHA256(JSON.stringify(content), key); and
     * md5(md5(session . dateTime . session . balance) . kid[0]) = md5(hash .
     * microtime[last index of kid[0]]) — kid[0] must appear in microtime. The content
     * is encoded the way JSON.stringify writes it back, so the HMAC matches.
     *
     * @param  array<string, mixed>  $reply
     */
    public static function encode(array $reply): string
    {
        if (($reply['status'] ?? '') !== 'success') {
            return (string) json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $content = (string) json_encode(self::whole($reply['content']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $kid = '012617';   // → a 16-character key
        $key = substr(md5((string) microtime(true)), 0, 16);
        $head = json_encode(array_diff_key($reply, ['content' => 1]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return substr((string) $head, 0, -1).',"content":'.$content.',"kid":"'.$kid.'","ts":"'.$key.hash_hmac('sha256', $content, $key).'"}';
    }

    /**
     * Whole floats as integers (JSON.stringify writes 2, not 2.0).
     *
     * @param  mixed  $v
     * @return mixed
     */
    private static function whole(mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map(fn ($x) => self::whole($x), $v);
        }

        return is_float($v) && floor($v) === $v && abs($v) < 1e15 ? (int) $v : $v;
    }

    /** @return array<string, mixed> */
    private function sessionInfo(GameContext $context, string $session): array
    {
        $info = (array) ($this->config($context)['info'] ?? []);

        return array_merge(array_diff_key($info, ['cmd' => 1, 'session' => 1]), ['sessionId' => $session, 'exitUrl' => 'javascript:history.back()']);
    }

    /** @return array<string, mixed> */
    private function init(GameContext $context, string $session): array
    {
        // a round still on the books is settled already (paid at the spin): a reload ends it
        $context->statePut(['aristocrat' => null]);
        $init = array_diff_key((array) ($this->config($context)['init'] ?? []), ['cmd' => 1, 'session' => 1, 'hash' => 1]);

        return array_merge($init, ['balance' => $this->cents($context->balance()), 'restore' => false, 'exitUrl' => 'javascript:history.back()']);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function spin(GameContext $context, array $args, bool $pick = false): array
    {
        $g = (array) ($context->stateGet('aristocrat') ?? []);
        if ($pick && ($g['queue'] ?? []) === []) {
            return ['error' => 'WRONG_REQUEST'];
        }
        if (($g['queue'] ?? []) !== []) {   // a free spin of the round in play (or its choice of free spins): already paid
            if ($pick) {
                $g = $this->choose($context, $g, (string) ($args['pick'] ?? ''));
            }
            $queue = (array) $g['queue'];
            $reply = (array) array_shift($queue);
            $pending = max(0.0, round((float) $g['pending'] - ((int) ($reply['win'] ?? 0)) / 100, 2));
            $reqs = (array) ($g['reqs'] ?? []);
            array_shift($reqs);
            $context->statePut(['aristocrat' => array_merge($g, ['queue' => $queue, 'pending' => $pending, 'reqs' => $reqs,
                'shown' => (int) ($g['shown'] ?? 0) + intdiv((int) ($reply['win'] ?? 0), max(1, (int) ($g['bet'] ?? 1))),
                'collectable' => $queue === [] ? round(((int) ($reply['win'] ?? 0)) / 100, 2) : 0.0, 'cards' => []])]);

            return array_merge(self::mend($reply), ['balance' => $this->cents($context->balance() - $pending)]);
        }

        $cfg = $this->config($context);
        $lines = (int) ($args['lines'] ?? 0);
        $bet = (int) ($args['bet'] ?? 0);
        if ($lines !== (int) $cfg['lines'] || ! in_array($bet, array_map('intval', (array) $cfg['bets']), true)) {
            return ['error' => 'WRONG_BET'];
        }
        $stake = round((int) ($cfg['cost'] ?? $lines) * $bet / 100, 2);   // cents at bet 1 (lines, plus any extra) × bet
        if ($stake > $context->balance() + 1e-9) {
            return ['error' => 'NO_MONEY'];
        }
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $bet + 1e-9));
        $replies = array_map(fn (array $s) => self::scale(array_diff_key((array) (json_decode((string) $s['reply'], true)['content'] ?? []),
            ['session' => 1, 'cmd' => 1, 'hash' => 1]), $bet), $round->steps);
        $win = round($round->win * $bet / 100, 2);
        $paid = $context->awardWin($win);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['aristocrat_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'bet' => $bet]));

        $first = (array) array_shift($replies);
        $pending = max(0.0, round($win - ((int) ($first['win'] ?? 0)) / 100, 2));
        $context->statePut(['aristocrat' => ['round' => $round->id, 'queue' => $replies, 'pending' => $pending, 'bet' => $bet, 'win' => $round->win,
            'reqs' => array_slice(array_column($round->steps, 'req'), 1), 'shown' => intdiv((int) ($first['win'] ?? 0), max(1, $bet)),
            'collectable' => $replies === [] ? round(((int) ($first['win'] ?? 0)) / 100, 2) : 0.0, 'cards' => []]]);

        return array_merge(self::mend($first), ['balance' => $this->cents($context->balance() - $pending)]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function gamble(GameContext $context, array $args): array
    {
        $g = (array) ($context->stateGet('aristocrat') ?? []);
        $amount = (float) ($g['collectable'] ?? 0);
        $pick = (string) ($args['color'] ?? '');
        $suit = in_array($pick, array_merge(...array_values(self::SUITS)), true);
        if ($amount <= 0 || ($g['queue'] ?? []) !== [] || (! isset(self::SUITS[$pick]) && ! $suit)) {
            return ['error' => 'WRONG_REQUEST'];
        }
        // red / black doubles; a suit (heart, diamond, spade, club) quadruples — two doubles in a row
        $won = true;
        $now = $amount;
        foreach ($suit ? [1, 2] : [1] as $step) {
            $won = app(SlotEngine::class)->gamble($context, $now)['won'];
            $won ? $context->awardWin($now) : $context->clawback($now);
            $context->recordRound(new SpinResult($won ? 0.0 : $now, $won ? $now * 2 : 0.0, [], [], 'gamble'),
                (string) json_encode(['gamble' => $won ? 'won' : 'lost', 'amount' => $now, 'pick' => $pick]));
            if (! $won) {
                break;
            }
            $now = round($now * 2, 2);
        }
        $now = $won ? $now : 0.0;
        $color = $suit ? (in_array($pick, self::SUITS['red'], true) ? 'red' : 'black') : $pick;
        $card = $won ? ($suit ? $pick : self::SUITS[$color][random_int(0, 1)])
            : ($suit ? collect(array_merge(...array_values(self::SUITS)))->reject(fn ($c) => $c === $pick)->random()
                : self::SUITS[$color === 'red' ? 'black' : 'red'][random_int(0, 1)]);
        $cards = array_slice([$card, ...(array) ($g['cards'] ?? [])], 0, 5);
        $context->statePut(['aristocrat' => $won ? array_merge($g, ['collectable' => $now, 'cards' => $cards]) : null]);

        return ['balance' => $this->cents($context->balance()), 'card' => $card, 'win' => $this->cents($now),
            'actionNext' => $won ? 'gamble/takeWin' : 'spin', 'lastCard' => $cards];
    }

    /**
     * A choice of free spins (5 Dragons' colours …): when the player picks another
     * option than the recording did, the rest of the round is a recorded round's that
     * picked theirs — from its pick on; the round pays what it won before the pick plus
     * what that one won after it, the difference settled now.
     *
     * @param  array<string, mixed>  $g
     * @return array<string, mixed>
     */
    private function choose(GameContext $context, array $g, string $pick): array
    {
        parse_str((string) (($g['reqs'] ?? [])[0] ?? ''), $recorded);
        if ($pick === '' || ($recorded['cmd'] ?? '') !== 'gamePick' || (string) ($recorded['pick'] ?? '') === $pick) {
            return $g;
        }
        $at = null;
        $other = \App\Models\AristocratRound::query()->where('game_key', $this->config($context)['game_key'])->where('feature', true)
            ->inRandomOrder()->limit(400)->get()->first(function ($r) use ($pick, &$at) {
                foreach ($r->steps as $i => $st) {
                    parse_str((string) $st['req'], $q);
                    if (($q['cmd'] ?? '') === 'gamePick' && (string) ($q['pick'] ?? '') === $pick) {
                        $at = $i;

                        return true;
                    }
                }

                return false;
            });
        if ($other === null || $at === null) {
            return $g;   // none recorded with that pick: the recording's stands
        }
        $bet = (int) ($g['bet'] ?? 1);
        $before = 0;
        foreach (array_slice($other->steps, 0, $at) as $st) {
            $before += (int) (json_decode((string) $st['reply'], true)['content']['win'] ?? 0);
        }
        $newWin = (int) ($g['shown'] ?? 0) + ((int) $other->win - $before);   // ours before the pick + theirs after it
        $diff = round(($newWin - (int) $g['win']) * $bet / 100, 2);
        if ($diff > 0) {
            $context->awardWin($diff);
        } elseif ($diff < 0) {
            $context->clawback(-$diff);
        }
        $context->recordRound(new SpinResult(max(0.0, -$diff), max(0.0, $diff), [], [], 'feature'),
            (string) json_encode(['pick' => $pick, 'swap_to' => $other->id, 'diff' => $diff]));
        $queue = array_map(fn (array $st) => self::scale(array_diff_key((array) (json_decode((string) $st['reply'], true)['content'] ?? []),
            ['session' => 1, 'cmd' => 1, 'hash' => 1]), $bet), array_slice($other->steps, $at));
        $pending = round(max(0.0, (float) ($g['pending'] ?? 0) + $diff), 2);

        return array_merge($g, ['win' => $newWin, 'queue' => $queue, 'pending' => $pending,
            'reqs' => array_column(array_slice($other->steps, $at), 'req')]);
    }

    /** @return array<string, mixed> */
    private function takeWin(GameContext $context): array
    {
        $g = (array) ($context->stateGet('aristocrat') ?? []);
        if (($g['queue'] ?? []) === []) {
            $context->statePut(['aristocrat' => null]);
        }

        return ['balance' => $this->shownBalance($context)];
    }

    private function shownBalance(GameContext $context): int
    {
        $g = (array) ($context->stateGet('aristocrat') ?? []);

        return $this->cents($context->balance() - (($g['queue'] ?? []) !== [] ? (float) ($g['pending'] ?? 0) : 0.0));
    }

    /**
     * Betboy sometimes sends features.bonus = null in a free-spin reply; Werewolf Wild's client
     * reads bonus.length during free spins and stops the round there. An empty list is what it means.
     *
     * @param  array<string, mixed>  $reply
     * @return array<string, mixed>
     */
    private static function mend(array $reply): array
    {
        if (is_array($reply['features'] ?? null) && array_key_exists('bonus', $reply['features']) && $reply['features']['bonus'] === null
            && (int) ($reply['freeSpin']['total'] ?? 0) > 0) {
            $reply['features']['bonus'] = [];
        }

        return $reply;
    }

    /**
     * Money amounts × the bet, at any depth.
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    public static function scale(array $node, int $bet): array
    {
        if ($bet === 1) {
            return $node;
        }
        foreach ($node as $k => $v) {
            if (is_string($k) && in_array($k, self::MONEY_KEYS, true)) {
                $node[$k] = is_array($v) ? array_map(fn ($x) => is_numeric($x) ? self::times($x, $bet) : $x, $v) : (is_numeric($v) ? self::times($v, $bet) : $v);
            } elseif (is_array($v)) {
                $node[$k] = self::scale($v, $bet);
            }
        }

        return $node;
    }

    private static function times(int|float|string $v, int $bet): int|float
    {
        return is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v * $bet : round((float) $v * $bet, 2);
    }

    private function cents(float $money): int
    {
        return (int) round(max(0.0, $money) * 100);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['aristocrat'] ?? []);
    }
}
