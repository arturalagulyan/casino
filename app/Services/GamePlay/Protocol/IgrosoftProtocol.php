<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\IgrosoftRound;
use App\Services\GamePlay\Engine\SlotEngine;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Igrosoft\IgrosoftLibrary;
use App\Services\GamePlay\SpinResult;

/**
 * Igrosoft's game server, our side: the client's commands (JSON in, JSON out),
 * as posted to `/igrosoft/{session}/spin?<game>/<token>/<cmd>`.
 *
 *   init      the recorded init with our balance, denominations and session
 *   start     {Denom, Bet, Lines}: stake taken (always every line — the round
 *             library is recorded on all of them), a round drawn from the
 *             outcome library ({@see IgrosoftLibrary}), its whole win paid,
 *             its `start` reply served (credits × Bet; credit shown before the win)
 *   super / open / meta {super}   the super game's recorded step, when the round has one
 *   meta {step}, open, super      otherwise bookkeeping (bonus picks are settled in start)
 *   risk      {card: n} beat the dealer's card / {open: n} pick a side — double
 *             or nothing on the round's win, played by us ({@see SlotEngine::gamble})
 *   finish    the win collected (already paid)
 *   status    balance
 *
 * Money: the client counts credits of `Denomination`; a credit is `Denom`
 * cents (our denominations, bonus_config.igrosoft.denoms). Recorded credits
 * are at 1 credit a line; served at Bet b, every credit amount is × b.
 */
class IgrosoftProtocol
{
    /** Credit amounts in a reply, at any depth. */
    private const array CREDIT_KEYS = ['Win', 'TotalBet', 'SuperWin', 'PrevWin', 'TotalWin', 'BonusWin', 'Bonus1Win', 'Bonus2Win', 'Value'];

    /** Card ranks the double-up deals: 2 … A (14); the suit is a flag above them. */
    private const array SUITS = [16, 32, 64, 128];

    public function __construct(private readonly IgrosoftLibrary $library) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, string $cmd, array $body): array
    {
        $args = array_diff_key($body, ['req-id' => 1, 'tid' => 1]);
        $reply = match ($cmd) {
            'init' => $this->init($context),
            'start' => $this->start($context, $args),
            'risk' => $this->risk($context, $args),
            'finish' => $this->finish($context),
            'meta', 'open', 'super' => $this->pick($context, $cmd, $args),
            default => $this->status($context),
        };

        return ['args' => (object) ($cmd === 'init' ? [] : $args), 'cmd' => $cmd, 'time' => now()->format('Ymd\THis')] + $reply;
    }

    /** @return array<string, mixed> */
    private function init(GameContext $context): array
    {
        $cfg = $this->config($context);
        $denoms = $this->denoms($context);
        $state = (array) $context->stateGet('igrosoft_session', []);
        $denom = in_array((int) ($state['denom'] ?? 0), $denoms, true) ? (int) $state['denom'] : $denoms[0];
        $context->statePut(['igrosoft' => null, 'igrosoft_session' => [
            'denom' => $denom, 'bet' => (int) ($state['bet'] ?? $cfg['init']['BetArray'][0] ?? 1),
            'lines' => (int) ($state['lines'] ?? $this->lines($context)), 'start' => $state['start'] ?? $context->balance(), 'started' => $state['started'] ?? now()->format('Ymd\THis'),
            'reels' => $state['reels'] ?? ($cfg['init']['Reels'] ?? null),
        ]]);
        $init = array_diff_key((array) $cfg['init'], ['args' => 1, 'cmd' => 1, 'time' => 1]);
        $state = (array) $context->stateGet('igrosoft_session');

        return array_merge($init, $this->money($context, $denom), [
            'Currency' => $context->currency->symbol(),
            'Denominations' => (object) array_combine(array_map('strval', $denoms), array_map(fn (int $d) => self::fmt($d / 100), $denoms)),
            'LastBet' => (int) $state['bet'], 'LastLines' => (int) ($state['lines'] ?? $this->lines($context)), 'Win' => 0, 'Started' => $state['started'],
            'Reels' => $state['reels'] ?? $init['Reels'] ?? [[1, 2, 3, 4, 5], [6, 7, 8, 1, 2], [3, 4, 5, 6, 7]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function start(GameContext $context, array $args): array
    {
        $cfg = $this->config($context);
        $session = (array) $context->stateGet('igrosoft_session', []);
        $denom = (int) ($args['Denom'] ?? $session['denom'] ?? 0);
        $bet = (int) ($args['Bet'] ?? 0);
        $lines = (int) ($args['Lines'] ?? $this->lines($context));
        if (! in_array($denom, $this->denoms($context), true) || ! in_array($bet, array_map('intval', (array) $cfg['init']['BetArray']), true)
            || $lines < 1 || $lines > $this->lines($context)) {
            return $this->error($context, 'Invalid bet');
        }
        $stake = round($lines * $bet * $denom / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return $this->error($context, 'Not enough credits');
        }
        $context->placeBet($stake);
        $f = $bet * $denom / 100;   // money a recorded credit is worth
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget / $f + 1e-9));
        // recorded on every line: on fewer, the round as those lines play it
        [$reply, $credits] = self::onLines((array) json_decode((string) $round->steps[0]['reply'], true), $lines, $this->lines($context));
        $credits += $this->superCredits($round, 1);
        $win = round($credits * $f, 2);
        $paid = $context->awardWin($win);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['igrosoft_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'denom' => $denom, 'bet' => $bet]));

        $reply = $this->scale($reply, $bet);
        $reels = $reply['Reels'] ?? null;
        $dealer = self::card(3, 13);   // ours, so the pick can always beat it or not (no 2s, no aces)
        if (isset($reply['RiskCard'])) {
            $reply['RiskCard'] = $dealer;
        }
        // Garage's key meter: Betboy's replies carry Betboy's own session meter, so ours
        // is kept here — a key for every spin showing exactly 2 bonus symbols (element 0),
        // up to 9. Only rounds recorded without a full key are served (the sampler skips
        // the rest), so the key-only pick in the super game is never offered.
        $keys = (int) ($session['keys'] ?? 0);
        if (array_key_exists('SuperKey', $reply)) {
            $twos = array_sum(array_map(fn ($row) => count(array_keys((array) $row, 0, true)), (array) $reels));
            $keys = min(9, $keys + ($twos === 2 ? 1 : 0));
            $reply['SuperKey'] = $keys;
            $reply['SuperKeyPresent'] = false;
        }
        $context->statePut([
            'igrosoft' => ['round' => $round->id, 'next' => 1, 'bet' => $bet, 'denom' => $denom, 'win' => $win,
                'credits' => (int) ($reply['Win'] ?? 0) + $this->superCredits($round, $bet), 'step' => 1,
                'dealer' => $dealer, 'history' => 0],
            'igrosoft_session' => array_merge($session, ['denom' => $denom, 'bet' => $bet, 'lines' => $lines, 'reels' => $reels, 'keys' => $keys]),
        ]);
        unset($reply['args'], $reply['cmd'], $reply['time']);

        // the credit the client shows until the win is collected: the balance less this round's win
        return array_merge($reply, ['TotalBet' => $lines * $bet, 'LastBet' => $bet, 'LastLines' => $lines],
            $this->money($context, $denom, $win), ['Win' => (int) ($reply['Win'] ?? 0)]);
    }

    /**
     * The super game's recorded step, if the round in play has one; else
     * an acknowledgement (bonus-game picks only drive the client's animation).
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function pick(GameContext $context, string $cmd, array $args): array
    {
        $g = $context->stateGet('igrosoft');
        $round = is_array($g) ? IgrosoftRound::query()->find($g['round']) : null;
        $step = $round?->steps[(int) ($g['next'] ?? 1)] ?? null;
        if ($step === null || ! array_key_exists('super', $args)) {
            return [];
        }
        $context->statePut(['igrosoft' => array_merge($g, ['next' => (int) $g['next'] + 1])]);
        $reply = $this->scale((array) json_decode((string) $step['reply'], true), (int) $g['bet']);
        unset($reply['args'], $reply['cmd'], $reply['time']);
        if (isset($reply['Credit'])) {
            $reply = array_merge($reply, $this->money($context, (int) $g['denom'], (float) $g['win']));
        }

        return $reply;
    }

    /**
     * Double or nothing on the round's win (all of it, as the client offers).
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function risk(GameContext $context, array $args): array
    {
        $g = $context->stateGet('igrosoft');
        if (! is_array($g) || (float) $g['win'] <= 0 || (int) $g['credits'] <= 0) {
            return $this->error($context, 'No win to risk');
        }
        $amount = (float) $g['win'];
        $denom = (int) $g['denom'];
        $won = app(SlotEngine::class)->gamble($context, $amount)['won'];
        if ($won) {
            $context->awardWin($amount);
        } else {
            $context->clawback($amount);
        }
        $context->recordRound(new SpinResult($won ? 0.0 : $amount, $won ? $amount * 2 : 0.0, [], [], 'gamble'),
            (string) json_encode(['gamble' => $won ? 'won' : 'lost', 'amount' => $amount]));
        $prev = (int) $g['credits'];
        $credits = $won ? 2 * $prev : 0;
        $step = (int) $g['step'] + ($won ? 1 : 0);
        $history = (((int) $g['history'] << 1) | ($won ? 1 : 0)) & 0xF;

        if (array_key_exists('open', $args)) {   // Island / Pirate / Sweet Life: pick a side
            $reply = ['RiskHistory' => $history, 'Winner' => $won];
        } else {                                  // the dealer's card against the one picked
            $dealer = (int) $g['dealer'];
            $rank = $dealer & 15;
            $player = $won ? self::card($rank + 1, 14, [$dealer]) : self::card(2, $rank - 1, [$dealer]);
            $other = [];
            while (count($other) < 3) {   // the cards not picked: the rest of one deck
                $other[] = self::card(2, 14, [$dealer, $player, ...$other]);
            }
            $reply = ['Dealer' => $dealer, 'Player' => $player, 'Other' => $other];
        }
        $next = self::card(3, 13);
        $context->statePut(['igrosoft' => $won
            ? array_merge($g, ['win' => round($amount * 2, 2), 'credits' => $credits, 'step' => $step, 'dealer' => $next, 'history' => $history])
            : null]);
        $reply += ['PrevWin' => $prev, 'Step' => $step, 'Win' => $credits];
        if ($won && ! array_key_exists('open', $args)) {
            $reply['RiskCard'] = $next;
        }

        return array_merge($reply, $this->money($context, $denom, $won ? round($amount * 2, 2) : 0.0));
    }

    /** @return array<string, mixed> */
    private function finish(GameContext $context): array
    {
        $context->statePut(['igrosoft' => null]);
        $session = (array) $context->stateGet('igrosoft_session', []);
        $denom = (int) ($session['denom'] ?? $this->denoms($context)[0]);

        return $this->money($context, $denom) + ['Reels' => $session['reels'] ?? null];
    }

    /** @return array<string, mixed> */
    private function status(GameContext $context): array
    {
        $session = (array) $context->stateGet('igrosoft_session', []);
        $g = $context->stateGet('igrosoft');
        $denom = (int) ($session['denom'] ?? $this->denoms($context)[0]);

        return array_merge($this->money($context, $denom, is_array($g) ? (float) $g['win'] : 0.0), [
            'LastBet' => (int) ($session['bet'] ?? 1), 'LastLines' => (int) ($session['lines'] ?? $this->lines($context)),
            'Reels' => $session['reels'] ?? null, 'Win' => 0,
        ]);
    }

    /**
     * Balance fields: credits of `$denom` cents, less `$pending` (a win not yet shown).
     *
     * @return array<string, mixed>
     */
    private function money(GameContext $context, int $denom, float $pending = 0.0): array
    {
        $balance = max(0.0, $context->balance() - $pending);
        $credit = (int) floor(round($balance * 100, 2) / max(1, $denom));
        $start = (float) (((array) $context->stateGet('igrosoft_session', []))['start'] ?? $balance);

        return ['Amount' => self::fmt($balance), 'Credit' => $credit, 'Denomination' => self::fmt($denom / 100),
            'NetPosition' => self::fmt($balance - $start), 'RawCredit' => $credit];
    }

    /** @return array<string, mixed> */
    private function error(GameContext $context, string $message): array
    {
        $denom = (int) (((array) $context->stateGet('igrosoft_session', []))['denom'] ?? $this->denoms($context)[0]);

        return ['error' => $message] + $this->money($context, $denom);
    }

    /**
     * Every credit amount × `$bet`, at any depth (LineWins, BonusWins, FreeGames…).
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    private function scale(array $node, int $bet): array
    {
        if ($bet === 1) {
            return $node;
        }
        foreach ($node as $k => $v) {
            if (is_array($v)) {
                $node[$k] = $this->scale($v, $bet);
            } elseif (is_string($k) && in_array($k, self::CREDIT_KEYS, true) && is_numeric($v)) {
                $node[$k] = (int) round((float) $v * $bet);
            }
        }

        return $node;
    }

    /**
     * A `start` reply recorded on all `$all` lines, as `$lines` lines play it:
     * line wins on the lines played (1 … $lines) kept, bonus-game and
     * free-game wins — a coefficient of the total bet — at the total bet of
     * `$lines`. Igrosoft's bonus games and free games start wherever their
     * symbols land, on any line count, so the round is the same one.
     *
     * @param  array<string, mixed>  $reply
     * @return array{0: array<string, mixed>, 1: int} the reply, its win (credits at 1 a line)
     */
    public static function onLines(array $reply, int $lines, int $all): array
    {
        $win = 0;
        if (isset($reply['LineWins']) && is_array($reply['LineWins'])) {
            $reply['LineWins'] = array_values(array_filter($reply['LineWins'], fn ($w) => ! is_array($w) || (int) ($w['Line'] ?? 0) <= $lines));
            foreach ($reply['LineWins'] as $w) {
                $win += is_array($w) ? (int) ($w['Win'] ?? 0) : 0;
            }
        }
        // a bonus pays Coef × the total bet (Win 0: a coefficient not won — a lost box)
        $bonus = fn (array $b): int => (int) ($b['Win'] ?? 0) <= 0 ? 0
            : (isset($b['Coef']) ? (int) $b['Coef'] * $lines : intdiv((int) $b['Win'] * $lines, max(1, $all)));
        // a flat list of entries, or (Pirate) a list of rows of them {Coef, Win, Die, Gem}
        $entries = function (array $list) use (&$entries, $bonus, &$win): array {
            foreach ($list as $i => $b) {
                if (is_array($b) && isset($b['Win'])) {
                    $list[$i]['Win'] = $bonus($b);
                    $win += $list[$i]['Win'];
                } elseif (is_array($b) && array_is_list($b)) {
                    $list[$i] = $entries($b);
                }
            }

            return $list;
        };
        foreach (['BonusWins', 'Bonus1Wins', 'Bonus2Wins'] as $k) {
            if (isset($reply[$k]) && is_array($reply[$k])) {
                $reply[$k] = $entries($reply[$k]);
            }
        }
        // Garage: the bonus game's three counters (Bonus1Accums {Count, Value}) build up from
        // bonus to bonus on Betboy's session and pay out on their own: a recorded round
        // carries its own counters and pays what was recorded, the payout beyond its
        // entries scaled to the lines played like the rest of the bonus
        if (isset($reply['Bonus1Accums']) && is_array($reply['Bonus1Accums'])) {
            $extra = max(0, (int) ($reply['Win'] ?? 0) - self::onLines(array_diff_key($reply, ['Bonus1Accums' => 1]), $all, $all)[1]);
            $win += intdiv($extra * $lines, max(1, $all));
            foreach ($reply['Bonus1Accums'] as $i => $a) {
                if (is_array($a) && isset($a['Value'])) {
                    $reply['Bonus1Accums'][$i]['Value'] = intdiv((int) $a['Value'] * $lines, max(1, $all));
                }
            }
        }
        if (isset($reply['SuperWin']) && is_array($reply['SuperWin'])) {   // the super game, settled in the same reply
            $reply['SuperWin']['Win'] = $bonus($reply['SuperWin']);
            $win += $reply['SuperWin']['Win'];
        }
        if (isset($reply['FreeGames']) && is_array($reply['FreeGames'])) {
            foreach ($reply['FreeGames'] as $i => $fg) {
                if (is_array($fg)) {
                    [$fg, $w] = self::onLines($fg, $lines, $all);
                    $reply['FreeGames'][$i] = array_merge($fg, ['Win' => $w], isset($fg['TotalBet']) ? ['TotalBet' => $lines] : []);
                    $win += $w;
                }
            }
        }
        if (isset($reply['TotalBet'])) {
            $reply['TotalBet'] = $lines;
        }
        $reply['Win'] = $win;

        return [$reply, $win];
    }

    /** Credits a round's super-game step adds to its `start` reply's Win. */
    private function superCredits(IgrosoftRound $round, int $bet): int
    {
        $extra = 0;
        foreach (array_slice($round->steps, 1) as $step) {
            $r = (array) json_decode((string) $step['reply'], true);
            $extra += (int) (is_array($r['SuperWin'] ?? null) ? ($r['SuperWin']['Win'] ?? 0) : ($r['SuperWin'] ?? $r['Win'] ?? 0));
        }

        return $extra * $bet;
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['igrosoft'] ?? []);
    }

    private function lines(GameContext $context): int
    {
        return max(1, (int) ($this->config($context)['lines'] ?? 9));
    }

    /** @return list<int> denominations, cents a credit */
    private function denoms(GameContext $context): array
    {
        $d = array_values(array_filter(array_map('intval', (array) ($this->config($context)['denoms'] ?? [1, 2, 5, 10, 20, 50, 100]))));
        sort($d);

        return $d ?: [1];
    }

    /**
     * A card ranked `$lo` … `$hi` (2 … 14 = ace), suit at random, not one of `$dealt`.
     *
     * @param  list<int>  $dealt
     */
    private static function card(int $lo, int $hi, array $dealt = []): int
    {
        $lo = max(2, min(14, $lo));
        $deck = [];
        for ($rank = $lo; $rank <= max($lo, min(14, $hi)); $rank++) {
            foreach (self::SUITS as $suit) {
                if (! in_array($rank | $suit, $dealt, true)) {
                    $deck[] = $rank | $suit;
                }
            }
        }

        return $deck === [] ? $lo | self::SUITS[random_int(0, 3)] : $deck[random_int(0, count($deck) - 1)];
    }

    private static function fmt(float $v): string
    {
        return number_format($v, 2, '.', '');
    }
}
