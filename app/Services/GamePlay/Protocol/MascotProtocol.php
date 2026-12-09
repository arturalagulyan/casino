<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\MascotRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Kkm\MascotLibrary;
use App\Services\GamePlay\Kkm\MascotLiveClient;
use App\Services\GamePlay\SpinResult;

/**
 * Mascot Gaming's game server, our side — the JSON the client POSTs to its
 * serverUrl (/mascot/{session}/spin.php):
 *
 *   init                the recorded setup, our balance
 *   spin {bet}          stake taken (bet × betCoins cents), a round drawn from the outcome
 *                       library ({@see MascotLibrary}), its whole win paid; its spin reply served
 *   buyin {bet, buyinType}   the same from the bought feature's library (mode `regular:<id>`)
 *   <nextAction> {bet}  the round's next recorded reply (freespin, respin, …) — the client
 *                       sends what the last reply's nextAction asked for
 *   risk {bet}          the risk wheel on the round's win: ours (a fair wheel — the setup's
 *                       riskWheels, each cell × the bet; level by the wheel spins won)
 *   balance, saveSettings   our balance / an echo
 *
 * The special offer is served as the first regular feature ({@see withoutOffer}).
 *
 * Money: cents. Rounds are recorded at bet 1; served at bet b every amount is
 * × b. A reply's `balance` is ours, as far before the round's end as the
 * recording's was (a feature's win is shown only at its end). The day's
 * special offer (`buyin.offer`, its price new each spin) isn't served: only
 * the regular bought features, recorded.
 */
class MascotProtocol
{
    /** Money amounts in a reply, at any depth. */
    private const array MONEY_KEYS = ['win', 'totalWin', 'winAmount', 'totalwin', 'amount', 'prize'];

    public function __construct(private readonly MascotLibrary $library) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, array $body): array
    {
        $action = (string) ($body['action'] ?? '');

        return match ($action) {
            'init' => $this->init($context),
            'spin', 'buyin' => $this->spin($context, $body),
            'risk' => $this->risk($context, $body),
            'double' => $this->double($context, $body),
            'balance' => ['action' => 'balance', 'balance' => $this->cents($context), 'netPosition' => 0],
            'saveSettings' => ['action' => 'saveSettings', 'settings' => $body['settings'] ?? []],
            'take_tournaments_win' => ['action' => $action, 'balance' => $this->cents($context)],
            default => $this->next($context, $body),
        };
    }

    /** @return array<string, mixed> */
    private function init(GameContext $context): array
    {
        $cfg = $this->config($context);
        $context->statePut(['mascot' => null]);
        $init = self::withoutOffer((array) $cfg['init'], (array) $cfg['init']);
        $init['balance'] = $this->cents($context);
        $init['netPosition'] = 0;
        $init['nextAction'] = 'spin';
        $init['feature'] = 'basic';
        $init['homeURL'] = ['url' => 'javascript:history.back()', 'show' => false, 'target' => 'self'];

        return $init;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function spin(GameContext $context, array $body): array
    {
        $cfg = $this->config($context);
        $init = (array) $cfg['init'];
        $b = $body['bet'] ?? null;
        if (! is_int($b) || ! in_array($b, array_map('intval', (array) $init['bets']), true)) {
            return self::error('Invalid bet');
        }
        $mode = '';
        $coins = (int) $init['betCoins'];
        if (($body['action'] ?? '') === 'buyin') {
            $mode = 'regular:'.(int) ($body['buyinType'] ?? -1);
            $offer = MascotLiveClient::offer($init, $mode);
            if ($offer === null || ! in_array($mode, (array) ($cfg['modes_recorded'] ?? []), true)) {
                return self::error('This feature is not for sale');
            }
            $coins *= (int) $offer['bet'];   // the price is in spins
        }
        $k = $b;   // recorded at bet 1
        $stake = round($b * $coins / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return self::error('INSUFFICIENT_BALANCE');
        }
        // a round left open (a reload) is over: its win was paid at its spin
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $k + 1e-9), $mode);
        $paid = $context->awardWin(round($round->win * $k / 100, 2));
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['mascot_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'bet' => $b, 'mode' => $mode]));
        $g = ['double' => null, 'round' => $round->id, 'next' => 1, 'k' => $k, 'b' => $b, 'final' => $this->cents($context), 'stake' => $stake, 'risk' => null, 'level' => 0];

        return $this->serve($context, $round, 0, $g);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function next(GameContext $context, array $body): array
    {
        $g = $context->stateGet('mascot');
        $round = is_array($g) ? MascotRound::query()->find($g['round']) : null;
        $step = $round?->steps[(int) $g['next']] ?? null;
        if ($step === null || $step['cmd'] !== ($body['action'] ?? null)) {
            return self::error('Invalid action');
        }
        $g['next'] = (int) $g['next'] + 1;
        // pick-'em: the item the recording picked becomes the one the player clicked
        $req = (array) json_decode((string) ($step['req'] ?? ''), true);
        if (isset($req['bonusItem'], $body['bonusItem']) && is_int($body['bonusItem'])) {
            $g['items'] = self::repick((array) ($g['items'] ?? []), (int) $req['bonusItem'], $body['bonusItem']);
        }
        // card pick-'em (Queen of Spades: feature {pick}, bonus.field): the same, on the field's cards
        if (isset($req['pick'], $body['pick']) && $step['cmd'] === 'feature' && is_numeric($body['pick'])) {
            $g['cards'] = self::repick((array) ($g['cards'] ?? []), (int) $req['pick'], (int) $body['pick']);
        }

        return $this->serve($context, $round, (int) $g['next'] - 1, $g);
    }

    /**
     * The recorded → shown item map (a permutation, identity where unset)
     * after recorded item `$recorded` is shown as `$shown`: whichever recorded
     * item was shown there takes `$recorded`'s old place.
     *
     * @param  array<int|string, int>  $map
     * @return array<int|string, int>
     */
    private static function repick(array $map, int $recorded, int $shown): array
    {
        $from = $map[$recorded] ?? $recorded;
        $other = array_search($shown, $map, true);
        if ($other === false) {
            $other = isset($map[$shown]) ? null : $shown;   // identity-mapped item `$shown`
        }
        if ($other !== null && (int) $other !== $recorded) {
            $map[(int) $other] = $from;
        }
        $map[$recorded] = $shown;

        return $map;
    }

    /**
     * @param  array<string, mixed>  $reply
     * @param  array<int|string, int>  $map
     * @return array<string, mixed>
     */
    private static function remapItems(array $reply, array $map): array
    {
        $re = function (array $items) use ($map): array {
            $out = [];
            foreach ($items as $i => $item) {
                $out[(string) ($map[$i] ?? $i)] = $item;
            }

            return $out;
        };
        if (isset($reply['bonusItem']) && is_int($reply['bonusItem'])) {
            $reply['bonusItem'] = $map[$reply['bonusItem']] ?? $reply['bonusItem'];
        }
        foreach (['bonus', 'superbonus'] as $node) {
            if (is_array($reply[$node]['items'] ?? null)) {
                $reply[$node]['items'] = $re($reply[$node]['items']);
            }
        }
        if (is_array($reply['lostItems'] ?? null)) {
            $reply['lostItems'] = $re($reply['lostItems']);
        }

        return $reply;
    }

    /**
     * Step `$i`'s recorded reply at × k, with our balance — and the risk wheel
     * offered on the round's win where the recording offered it and we can pay its best cell.
     *
     * @param  array<string, mixed>  $g
     * @return array<string, mixed>
     */
    private function serve(GameContext $context, MascotRound $round, int $i, array $g): array
    {
        $k = (int) $g['k'];
        $last = (array) json_decode((string) $round->steps[count($round->steps) - 1]['reply'], true);
        $reply = self::withoutOffer(self::scale((array) json_decode((string) $round->steps[$i]['reply'], true), $k), (array) $this->config($context)['init']);
        $recorded = (array) json_decode((string) $round->steps[$i]['reply'], true);
        $reply['balance'] = (int) $g['final'] + ((int) ($recorded['balance'] ?? $last['balance']) - (int) $last['balance']) * $k;
        $reply['netPosition'] = 0;
        if (! empty($g['items'])) {
            $reply = self::remapItems($reply, (array) $g['items']);
        }
        if (! empty($g['cards']) && is_array($reply['bonus']['field'] ?? null)) {
            $field = array_values($reply['bonus']['field']);
            $out = $field;
            foreach ($field as $i => $card) {
                $out[(int) ($g['cards'][$i] ?? $i)] = $card;
            }
            $reply['bonus']['field'] = $out;
            if (isset($reply['pick'])) {
                $reply['pick'] = (int) ($g['cards'][(int) $reply['pick']] ?? $reply['pick']);
            }
        }
        $reply['bet'] = (int) ($recorded['bet'] ?? 1) * $k;   // the bet level (recorded at 1), or a purchase's price
        // per-bet collections (Across the Universe: collection {"<bet>": {coin, scat}}) follow the bet
        $rekey = function (array $node) use ($recorded, $reply): array {
            $from = (string) ($recorded['bet'] ?? 1);
            if (is_array($node['collection'] ?? null) && count($node['collection']) === 1 && array_key_first($node['collection']) == $from) {
                $node['collection'] = [(string) $reply['bet'] => $node['collection'][$from]];
            }

            return $node;
        };
        $reply = $rekey($reply);
        if (is_array($reply['preSpin'] ?? null)) {
            $reply['preSpin'] = $rekey($reply['preSpin']);
        }
        $done = ! isset($round->steps[$i + 1]);
        $g['risk'] = null;
        if (isset($reply['risk']['bet'])) {
            $bet = (int) $reply['risk']['bet'];
            if ($done && $bet > 0 && $this->riskAffordable($context, $bet, 0)) {
                $g['risk'] = $bet;
            } else {
                unset($reply['risk']);
            }
        }
        // older games' card double (availableActions "double", a dealerCard): ours, on the round's win
        $g['double'] = null;
        if ($done && in_array('double', (array) ($reply['availableActions'] ?? []), true)) {
            $win = (int) ($reply['totalWin'] ?? 0);
            if ($win > 0 && $this->doubleAffordable($context, $win, (float) $g['stake'])) {
                $g['double'] = ['win' => $win, 'dealer' => self::card()];
                $reply['dealerCard'] = $g['double']['dealer'];
            } else {
                $reply['availableActions'] = array_values(array_diff((array) $reply['availableActions'], ['double']));
                unset($reply['dealerCard']);
            }
        }
        $context->statePut(['mascot' => $done && $g['risk'] === null && $g['double'] === null ? null : $g]);

        return $reply;
    }

    /**
     * The card double: the player turns one of four cards (`gambleItem` 1–4);
     * higher than the dealer's doubles the win, equal keeps it, lower loses it
     * (ranks uniform: a fair bet). Ours — not recorded.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function double(GameContext $context, array $body): array
    {
        $g = $context->stateGet('mascot');
        $item = (int) ($body['gambleItem'] ?? 0);
        if (! is_array($g) || ! is_array($g['double'] ?? null) || $item < 1 || $item > 4) {
            return self::error('Invalid action');
        }
        $bet = (int) $g['double']['win'];
        $dealer = (string) $g['double']['dealer'];
        $cards = [$dealer, self::card(), self::card(), self::card(), self::card()];
        $card = $cards[$item];
        $cmp = self::rank($card) <=> self::rank($dealer);
        if ($cmp < 0) {
            $context->clawback($bet / 100);
        } elseif ($cmp > 0) {
            $context->awardWin($bet / 100);
        }
        $win = $cmp < 0 ? 0 : ($cmp > 0 ? 2 * $bet : $bet);
        $context->recordRound(new SpinResult($cmp < 0 ? $bet / 100 : 0.0, $cmp > 0 ? $win / 100 : 0.0, [], [], 'gamble'),
            (string) json_encode(['double' => $bet, 'dealer' => $dealer, 'card' => $card]));
        $g['double'] = null;
        $reply = ['balance' => $this->cents($context), 'bet' => $bet, 'feature' => 'basic', 'gambleItem' => (string) $item, 'card' => $card,
            'allCards' => $cards, 'netPosition' => 0, 'nextAction' => 'spin', 'totalWin' => $win, 'win' => $win, 'availableActions' => ['spin'], 'action' => 'double'];
        if ($win > 0 && $this->doubleAffordable($context, $win, (float) $g['stake'])) {
            $g['double'] = ['win' => $win, 'dealer' => self::card()];
            $reply['dealerCard'] = $g['double']['dealer'];
            $reply['availableActions'] = ['double', 'spin'];
        }
        $context->statePut(['mascot' => $g['double'] === null ? null : $g]);

        return $reply;
    }

    /** Whether doubling `$win` cents is within the bank and the setup's cap (maxDoubleWin, × the stake). */
    private function doubleAffordable(GameContext $context, int $win, float $stake): bool
    {
        $cap = (float) ($this->config($context)['init']['maxDoubleWin'] ?? 0);
        $cap = $cap > 0 ? $cap * $stake : $context->maxWin($stake);

        return 2 * $win / 100 <= min($cap, $context->bankAvailable() + $win / 100);
    }

    /** A random card, as the client names them: rank (2–9, J, Q, K, A — no tens: a name not seen) and suit. */
    private static function card(): string
    {
        $ranks = ['2', '3', '4', '5', '6', '7', '8', '9', 'J', 'Q', 'K', 'A'];

        return $ranks[random_int(0, 11)].['S', 'H', 'D', 'C'][random_int(0, 3)];
    }

    private static function rank(string $card): int
    {
        return (int) array_search(substr($card, 0, -1), ['2', '3', '4', '5', '6', '7', '8', '9', 'J', 'Q', 'K', 'A'], true);
    }

    /**
     * The risk wheel: the win at stake (`bet` cents) × a cell of the level's
     * wheel, uniformly drawn (each wheel's cells average 1: a fair bet).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function risk(GameContext $context, array $body): array
    {
        $g = $context->stateGet('mascot');
        $bet = (int) ($body['bet'] ?? 0);
        if (! is_array($g) || $g['risk'] === null || $bet !== (int) $g['risk']) {
            return self::error('Invalid action');
        }
        $wheels = (array) ($this->config($context)['init']['riskWheels'] ?? []);
        $level = min((int) $g['level'], count($wheels) - 1);
        $cells = array_map('intval', (array) $wheels[$level]);
        if (! $this->riskAffordable($context, $bet, $level)) {
            return self::error('Invalid action');
        }
        $value = $cells[random_int(0, count($cells) - 1)];
        // the win at stake (already paid) goes back on the wheel: settled by the difference
        if ($value === 0) {
            $context->clawback($bet / 100);
        } elseif ($value > 1) {
            $context->awardWin($bet * ($value - 1) / 100);
        }
        $paid = $bet * $value / 100;
        $context->recordRound(new SpinResult($value === 0 ? $bet / 100 : 0.0, $value > 1 ? $paid : 0.0, [], [], 'gamble'),
            (string) json_encode(['risk' => $bet, 'cell' => $value, 'level' => $level]));
        $win = (int) round($paid * 100);
        $risk = ['wheelResult' => $value, 'level' => $level, 'wheelWin' => $value > 1];
        $g['level'] = $value > 1 ? $level + 1 : $level;
        $g['risk'] = null;
        if ($win > 0 && $this->riskAffordable($context, $win, min((int) $g['level'], count($wheels) - 1))) {
            $risk['bet'] = $win;
            $g['risk'] = $win;
        }
        $context->statePut(['mascot' => $g['risk'] === null ? null : $g]);

        return ['action' => 'risk', 'bet' => $bet, 'risk' => $risk, 'feature' => 'basic', 'nextAction' => 'spin',
            'win' => $win, 'totalWin' => $win, 'netPosition' => 0, 'balance' => $this->cents($context)];
    }

    /** Whether the wheel's best cell on `$bet` cents is within the bank and the setup's cap (riskMaxWin × the stake). */
    private function riskAffordable(GameContext $context, int $bet, int $level): bool
    {
        $init = (array) ($this->config($context)['init'] ?? []);
        $wheels = (array) ($init['riskWheels'] ?? []);
        if ($wheels === []) {
            return false;
        }
        $best = max(array_map('intval', (array) $wheels[min($level, count($wheels) - 1)]));
        $g = (array) $context->stateGet('mascot');
        $cap = (float) ($init['riskMaxWin'] ?? 0) * (float) ($g['stake'] ?? 0);

        return $bet * $best / 100 <= min($context->bankAvailable() + $bet / 100, $cap > 0 ? $cap : PHP_FLOAT_MAX);
    }

    /**
     * Money amounts × `$k`, at any depth (risk.bet, freespins.win, line wins…).
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    public static function scale(array $node, int $k, ?string $parent = null): array
    {
        if ($k === 1) {
            return $node;
        }
        foreach ($node as $key => $v) {
            if (is_array($v)) {
                $node[$key] = self::scale($v, $k, is_string($key) ? $key : $parent);
            } elseif (is_string($key) && is_numeric($v) && ! is_bool($v)
                && (in_array($key, self::MONEY_KEYS, true) || ($key === 'bet' && $parent === 'risk'))) {
                $node[$key] = (int) round((float) $v * $k);
            }
        }

        return $node;
    }

    /**
     * Betboy's day's special offer (a price new each spin, for features not
     * recorded) is not served: the client wants one wherever `buyin` is, so it is
     * the first regular bought feature — recorded, at its own price.
     *
     * @param  array<string, mixed>  $reply
     * @param  array<string, mixed>  $init
     * @return array<string, mixed>
     */
    private static function withoutOffer(array $reply, array $init): array
    {
        if (! array_key_exists('buyin', $reply)) {
            return $reply;
        }
        $regular = array_values((array) ($init['buyin']['regular'] ?? []));
        if ($regular === []) {
            unset($reply['buyin']);

            return $reply;
        }
        $reply['buyin'] = ['offer' => $regular[0]] + (is_array($reply['buyin']) ? $reply['buyin'] : []);
        $reply['buyin']['offer'] = $regular[0];

        return $reply;
    }

    /**
     * The client throws `error` as a message, and knows some by name (INSUFFICIENT_BALANCE…).
     *
     * @return array<string, mixed>
     */
    private static function error(string $message): array
    {
        return ['error' => $message];
    }

    private function cents(GameContext $context): int
    {
        return (int) round($context->balance() * 100);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['mascot'] ?? []);
    }
}
