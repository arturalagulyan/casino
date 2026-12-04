<?php

namespace App\Services\GamePlay\Protocol;

use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Nextgen\NextgenLibrary;
use App\Services\GamePlay\Nextgen\NextgenLiveClient;
use App\Services\GamePlay\SpinResult;

/**
 * NextGen's game server (Aristocrat's Zorro, Queen of the Nile 2, Red Baron,
 * Choy Sun Doa as Betboy serves them), our side: `<gdmRequest>` XML POSTed to
 * `/nextgen/{session}/spin`, its payload `GN=…&PID=…&MSGID=…&…`; answered
 * `<GDMRESPONSE><SUCCESS>true</SUCCESS><PAYLOAD><![CDATA[&key=value…]]></PAYLOAD>`.
 *
 *   INIT, REELSTRIP     the recorded ones, with our balance (cents)
 *   BET {BPL | BPR}     stake: the game's cost × the bet a line / reel, a round drawn from
 *                       the outcome library ({@see NextgenLibrary}) and its whole win paid;
 *                       its first reply served — every message after it (FEATURE_START /
 *                       PICK / END, FREE_GAME) is the round's next reply, no stake
 *
 * Rounds are recorded at 1 a line / reel and served × the bet; the balance a
 * reply shows follows the recording's (what Betboy still had to credit).
 */
class NextgenProtocol
{
    /** Win amounts in a reply (cents) — × the bet. */
    private const array MONEY = ['TW', 'CW', 'FGTW'];

    public function __construct(private readonly NextgenLibrary $library) {}

    /** The reply to one `<gdmRequest>` payload, as the XML the client reads. */
    public function dispatch(GameContext $context, string $payload): string
    {
        $q = NextgenLiveClient::parse('&'.$payload);
        $msg = (string) ($q['MSGID'] ?? '');
        $reply = match ($msg) {
            'INIT' => $this->init($context),
            'REELSTRIP' => (string) ($this->config($context)['reelstrip'] ?? ''),
            'BET' => $this->bet($context, $q),
            'FREE_GAME', 'FEATURE_START', 'FEATURE_PICK', 'FEATURE_END' => $this->next($context, $msg, $q),
            default => null,
        };

        return '<?xml version="1.0" encoding="UTF-8"?><GDMRESPONSE><SUCCESS>'.($reply === null ? 'false' : 'true')
            .'</SUCCESS><PAYLOAD><![CDATA['.($reply ?? '&MSGID=ERROR&EID=1&').']]></PAYLOAD></GDMRESPONSE>';
    }

    private function init(GameContext $context): string
    {
        // a round still on the books is settled already (paid at the spin): a reload ends it
        $context->statePut(['nextgen' => null]);
        $init = NextgenLiveClient::parse((string) ($this->config($context)['init'] ?? ''));
        unset($init['RID'], $init['NRID']);
        $init['B'] = (string) $this->cents($context->balance());

        return self::build($init);
    }

    /** @param array<string, string> $q */
    private function bet(GameContext $context, array $q): ?string
    {
        $cfg = $this->config($context);
        $init = NextgenLiveClient::parse((string) ($cfg['init'] ?? ''));
        $bet = (int) ($q['BPL'] ?? $q['BPR'] ?? 0);
        $bets = array_map('intval', array_filter(explode('|', (string) ($init['BD'] ?? '')), 'strlen'));
        $sameShape = isset($init['RB']) ? ($q['RB'] ?? '') === $init['RB'] : ($q['LB'] ?? '') === ($init['LB'] ?? '');
        if (! in_array($bet, $bets, true) || ! $sameShape) {
            return null;
        }
        $stake = round((int) $cfg['cost'] * $bet / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return null;
        }
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $bet + 1e-9));
        $replies = array_map(fn (array $s) => NextgenLiveClient::parse((string) $s['reply']), $round->steps);
        $final = (int) (end($replies)['B'] ?? 0);
        // queued as payload strings (the session state is a JSON column: MySQL would re-sort the keys)
        $replies = array_map(fn (array $r) => ['reply' => self::build(self::scale($r, $bet)), 'owed' => ($final - (int) ($r['B'] ?? $final)) * $bet,
            'owedAB' => isset($r['AB']) ? ($final - (int) $r['AB']) * $bet : null], $replies);
        $win = round($round->win * $bet / 100, 2);
        $paid = $context->awardWin($win);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['nextgen_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'bet' => $bet]));

        $first = (array) array_shift($replies);
        $context->statePut(['nextgen' => $replies === [] ? null : ['round' => $round->id, 'queue' => $replies, 'picks' => [],
            'bet' => $bet, 'win' => $round->win, 'reqs' => array_slice(array_column($round->steps, 'req'), 1), 'tw' => 0]]);

        return $this->shown($context, $first);
    }

    /**
     * The round's next reply (a feature step, a free game) — already paid. A pick's
     * reply names the items picked (FPM_n): the player's, not the recording's.
     *
     * @param  array<string, string>  $q
     */
    private function next(GameContext $context, string $msg, array $q = []): ?string
    {
        $g = (array) ($context->stateGet('nextgen') ?? []);
        $queue = (array) ($g['queue'] ?? []);
        if ($queue === []) {
            return null;
        }
        if ($msg === 'FEATURE_PICK' && (int) ($this->config($context)['choices'] ?? 0) > 0) {
            [$g, $queue] = $this->choose($context, $g, $queue, $q);
        }
        $step = (array) array_shift($queue);
        $reqs = (array) ($g['reqs'] ?? []);
        array_shift($reqs);
        $g['reqs'] = $reqs;
        $g['tw'] = (int) (NextgenLiveClient::parse((string) $step['reply'])['TW'] ?? $g['tw'] ?? 0);
        $picks = (array) ($g['picks'] ?? []);
        if ($msg === 'FEATURE_PICK') {
            $picks[] = explode('|', (string) ($q['FP'] ?? ''))[2] ?? '';
        } elseif ($msg === 'FEATURE_END' || $msg === 'FREE_GAME') {
            $picks = [];
        }
        $context->statePut(['nextgen' => $queue === [] ? null : array_merge($g, ['queue' => $queue, 'picks' => $picks])]);
        if ($msg === 'FEATURE_PICK') {
            $r = NextgenLiveClient::parse((string) $step['reply']);
            foreach ($r as $k => $v) {
                if (str_starts_with($k, 'FPM_') && $v !== '' && $v !== '|') {   // "1;|", "1;4;|": the picks so far
                    $tokens = explode(';', rtrim($v, '|'));
                    foreach ($tokens as $i => $t) {
                        if ($t !== '' && isset($picks[$i]) && $picks[$i] !== '') {
                            $tokens[$i] = $picks[$i];
                        }
                    }
                    $r[$k] = implode(';', $tokens).'|';
                }
            }
            $step['reply'] = self::build($r);
        }

        return $this->shown($context, $step);
    }

    /**
     * A choice game (its pick chooses the free games): when the player picks another
     * option than the recording did, the rest of the round is a recorded round's that
     * picked theirs — from its pick on; the round pays what it won before the pick plus
     * what that one won after it, the difference settled now.
     *
     * @param  array<string, mixed>  $g
     * @param  list<array<string, mixed>>  $queue
     * @param  array<string, string>  $q
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function choose(GameContext $context, array $g, array $queue, array $q): array
    {
        $picked = explode('|', (string) ($q['FP'] ?? ''))[2] ?? '';
        $cfg = (string) ($q['CFG'] ?? '');
        $recorded = explode('|', (string) (NextgenLiveClient::parse('&'.(string) (($g['reqs'] ?? [])[0] ?? ''))['FP'] ?? ''))[2] ?? '';
        if ($picked === '' || $picked === $recorded) {
            return [$g, $queue];
        }
        $needle = "MSGID=FEATURE_PICK&CFG={$cfg}&FP=1|1|{$picked}|";
        $other = \App\Models\NextgenRound::query()->where('game_key', $this->config($context)['game_key'])
            ->where('steps', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $needle).'%')->inRandomOrder()->first();
        if ($other === null) {
            return [$g, $queue];   // none recorded with that pick: the recording's stands
        }
        $at = collect($other->steps)->search(fn (array $st) => str_starts_with((string) $st['req'], $needle));
        $before = (int) (NextgenLiveClient::parse((string) ($other->steps[$at - 1]['reply'] ?? ''))['TW'] ?? 0);
        $bet = (int) $g['bet'];
        $newWin = (int) $g['tw'] + ((int) $other->win - $before);   // ours before the pick + theirs after it
        $diff = round(($newWin - (int) $g['win']) * $bet / 100, 2);
        if ($diff > 0) {
            $context->awardWin($diff);
        } elseif ($diff < 0) {
            $context->clawback(-$diff);
        }
        $context->recordRound(new SpinResult(max(0.0, -$diff), max(0.0, $diff), [], [], 'feature'),
            (string) json_encode(['choice' => $picked, 'swap_to' => $other->id, 'diff' => $diff]));
        $rest = array_map(fn (array $st) => NextgenLiveClient::parse((string) $st['reply']), array_slice($other->steps, (int) $at));
        $final = (int) (end($rest)['B'] ?? 0);
        $queue = array_map(fn (array $r) => ['reply' => self::build(self::scale($r, $bet)), 'owed' => ($final - (int) ($r['B'] ?? $final)) * $bet,
            'owedAB' => isset($r['AB']) ? ($final - (int) $r['AB']) * $bet : null], $rest);
        $g['win'] = $newWin;
        $g['reqs'] = array_column(array_slice($other->steps, (int) $at), 'req');

        return [$g, $queue];
    }

    /** @param array{reply: string, owed: int, owedAB: ?int} $step */
    private function shown(GameContext $context, array $step): string
    {
        $r = NextgenLiveClient::parse((string) $step['reply']);
        $now = $this->cents($context->balance());
        $r['B'] = (string) max(0, $now - (int) $step['owed']);
        if ($step['owedAB'] !== null && isset($r['AB'])) {
            $r['AB'] = (string) max(0, $now - (int) $step['owedAB']);
        }

        return self::build($r);
    }

    /**
     * Win amounts × the bet: TW, CW, FGTW, and each win's amount in WS
     * (`line;amount;…|`); BPL / BPR set to it.
     *
     * @param  array<string, string>  $r
     * @return array<string, string>
     */
    public static function scale(array $r, int $bet): array
    {
        foreach (self::MONEY as $k) {
            if (isset($r[$k]) && is_numeric($r[$k])) {
                $r[$k] = (string) ((int) $r[$k] * $bet);
            }
        }
        if (isset($r['WS'])) {
            $r['WS'] = implode('|', array_map(function (string $w) use ($bet) {
                $f = explode(';', $w);
                if (isset($f[1]) && is_numeric($f[1])) {
                    $f[1] = (string) ((int) $f[1] * $bet);
                }

                return implode(';', $f);
            }, explode('|', $r['WS'])));
        }
        foreach (['BPL', 'BPR'] as $k) {
            if (isset($r[$k])) {
                $r[$k] = (string) $bet;
            }
        }

        return $r;
    }

    /** @param array<string, string> $kv */
    private static function build(array $kv): string
    {
        $out = '';
        foreach ($kv as $k => $v) {
            $out .= '&'.$k.'='.$v;
        }

        return $out;
    }

    private function cents(float $money): int
    {
        return (int) round(max(0.0, $money) * 100);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['nextgen'] ?? []);
    }
}
