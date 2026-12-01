<?php

namespace App\Services\GamePlay\Crash;

use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\ReturnSteering;
use App\Services\GamePlay\SpinResult;
use Illuminate\Support\Str;

/**
 * Stake's Plinko client as Betboy serves it: GraphQL POSTed to `REQUESTURL`
 * (our /crash/{session}/st/ws). Only a few operations matter:
 *
 *   PlinkoPayouts, CurrencyConversionRate   the replies recorded at import
 *   UserBalances                            our balance
 *   plinkoBet {amount, risk, rows}          the drop: stake taken, slot drawn, win paid
 *
 * anything else gets the empty body Betboy answers with.
 *
 * The slot: binomial over the rows (the board's own odds), steered to the
 * shop's RTP the way the outcome libraries are ({@see ReturnSteering}):
 * above target a drop is swapped for a losing slot (payout under 1×) often
 * enough, below it for an ordinary winning one (1×–10×); a slot paying more
 * than the bank or the max-win rule allows is swapped for one that fits.
 *
 * The ball: the client drops it at x = `point` and lets its own physics
 * decide where it lands, so `point` must be one that lands in the drawn slot
 * — resources/crash/plinko-points.json holds such points per rows / slot,
 * found by running the client's physics (plinko.svelte) over the board.
 */
class PlinkoServer
{
    public const string CURRENCY = 'btc';

    /** @var array<int|string, array<int|string, list<float>>>|null */
    private static ?array $points = null;

    /** @return string the reply body (JSON, or empty) */
    public function handle(GameContext $context, array $body): string
    {
        $query = (string) ($body['query'] ?? '');
        $cfg = (array) ($context->config()->bonusConfig()['crash'] ?? []);
        $recorded = (array) ($cfg['graphql'] ?? []);

        if (str_contains($query, 'plinkoBet(')) {
            return (string) json_encode($this->bet($context, (array) ($body['variables'] ?? []), $cfg));
        }
        if (preg_match('/^\s*query\s+UserBalances\b/', $query)) {
            return (string) json_encode(['data' => ['user' => ['id' => 'id', 'balances' => [[
                'available' => ['amount' => round($context->balance(), 2), 'currency' => self::CURRENCY, '__typename' => 'Balance'],
                'vault' => ['amount' => 0, 'currency' => self::CURRENCY, '__typename' => 'Balance'],
                '__typename' => 'UserBalance',
            ]], '__typename' => 'User']]]);
        }
        if (preg_match('/^\s*(?:query|mutation)\s+(\w+)/', $query, $m) && isset($recorded[$m[1]])) {
            return (string) $recorded[$m[1]];
        }
        if (str_contains($query, 'highrollerHouseBets')) {
            return '{"data":{"highrollerHouseBets":[]}}';
        }

        return '';
    }

    /** @return array<string, mixed> */
    private function bet(GameContext $context, array $v, array $cfg): array
    {
        $amount = round((float) ($v['amount'] ?? 0), 2);
        $rows = (int) ($v['rows'] ?? 16);
        $risk = (string) ($v['risk'] ?? 'medium');
        $payouts = $this->payouts($cfg, $rows, $risk);
        $options = array_values(array_filter(array_map('floatval', $context->betOptions()), fn (float $o) => $o > 0));
        $min = $options === [] ? 0.1 : min($options);
        $max = $options === [] ? 100.0 : max($options);
        if ($payouts === null || $amount < $min - 1e-9 || $amount > $max + 1e-9) {
            return self::error('Invalid bet', 'plinkoBet');
        }
        if ($amount > $context->balance() + 1e-9) {
            return self::error('Insufficient balance', 'plinkoBet', 'insufficientBalance');
        }

        $context->placeBet($amount);
        $budget = $context->demo ? $context->maxWin($amount) : min($context->bankAvailable(), $context->maxWin($amount));
        $slot = $this->slot($payouts, $rows, $context->rtpTarget(), $amount > 0 ? $budget / $amount : 0.0);
        $mult = (float) $payouts[$slot];
        $paid = $context->awardWin(floor($amount * $mult * 100 + 1e-7) / 100);
        $context->recordRound(new SpinResult($amount, $paid, [], [], 'bet', ['crash' => 'plinko', 'rows' => $rows, 'risk' => $risk, 'slot' => $slot]),
            (string) json_encode(['rows' => $rows, 'risk' => $risk, 'slot' => $slot, 'x' => $mult]));

        $path = array_merge(array_fill(0, $slot, 'R'), array_fill(0, $rows - $slot, 'L'));
        shuffle($path);
        $points = $this->points($rows, $slot);

        return ['data' => ['plinkoBet' => [
            'id' => (string) Str::uuid(), 'active' => false, 'payoutMultiplier' => $mult, 'amountMultiplier' => 1,
            'amount' => $amount, 'payout' => $paid, 'updatedAt' => now()->format('D, j M Y H:i:s').' UTC',
            'currency' => (string) ($v['currency'] ?? self::CURRENCY), 'game' => 'plinko', 'user' => ['id' => 'id', 'name' => 'name'],
            'balance' => round($context->balance(), 2),
            'state' => ['risk' => $risk, 'rows' => $rows, 'point' => (string) $points[array_rand($points)], 'path' => $path],
        ]]];
    }

    /**
     * The slot a drop lands in: binomial, steered toward `$rtp` %, within
     * `$cap` (the highest multiplier the budget allows).
     *
     * @param  list<float>  $payouts
     */
    public function slot(array $payouts, int $rows, float $rtp, float $cap): int
    {
        $p = [];
        for ($k = 0; $k <= $rows; $k++) {
            $p[$k] = self::choose($rows, $k) / 2 ** $rows;
        }
        $natural = array_sum(array_map(fn ($k) => $p[$k] * $payouts[$k], array_keys($p)));
        $target = $rtp / 100;
        $low = array_filter(array_keys($p), fn ($k) => $payouts[$k] < 1);
        $ordinary = array_filter(array_keys($p), fn ($k) => $payouts[$k] >= 1 && $payouts[$k] <= 10);
        $mean = fn (array $ks) => array_sum(array_map(fn ($k) => $p[$k] * $payouts[$k], $ks)) / max(1e-12, array_sum(array_map(fn ($k) => $p[$k], $ks)));

        $slot = self::pick($p, array_keys($p));
        if ($target < $natural && $low !== []) {
            $l = $mean($low);
            if (self::chance(($natural - $target) / max(1e-9, $natural - $l))) {
                $slot = self::pick($p, $low);
            }
        } elseif ($target > $natural && $ordinary !== []) {
            $h = $mean($ordinary);
            if ($h > $natural && self::chance(($target - $natural) / ($h - $natural))) {
                $slot = self::pick($p, $ordinary);
            }
        }
        if ($payouts[$slot] > $cap) {
            $fits = array_filter(array_keys($p), fn ($k) => $payouts[$k] <= $cap);
            $slot = $fits !== [] ? self::pick($p, $fits) : (int) array_search(min($payouts), $payouts, true);
        }

        return $slot;
    }

    /** @return list<float>|null */
    private function payouts(array $cfg, int $rows, string $risk): ?array
    {
        foreach ((array) ($cfg['payouts'] ?? []) as $row) {
            if ((int) ($row['rows'] ?? 0) === $rows && ($row['risk'] ?? '') === $risk && count((array) $row['payouts']) === $rows + 1) {
                return array_map('floatval', (array) $row['payouts']);
            }
        }

        return null;
    }

    /** @return list<float> drop points that land in `$slot` */
    private function points(int $rows, int $slot): array
    {
        self::$points ??= (array) json_decode((string) file_get_contents(resource_path('crash/plinko-points.json')), true);
        $points = (array) (self::$points[$rows][$slot] ?? self::$points[(string) $rows][(string) $slot] ?? []);

        return $points !== [] ? array_map('floatval', $points) : [380.0];
    }

    /** @param array<int, float> $p @param array<int> $ks */
    private static function pick(array $p, array $ks): int
    {
        $total = array_sum(array_map(fn ($k) => $p[$k], $ks));
        $r = mt_rand() / mt_getrandmax() * $total;
        foreach ($ks as $k) {
            $r -= $p[$k];
            if ($r <= 0) {
                return (int) $k;
            }
        }

        return (int) end($ks);
    }

    private static function chance(float $q): bool
    {
        return mt_rand() / mt_getrandmax() < max(0.0, min(1.0, $q));
    }

    private static function choose(int $n, int $k): float
    {
        $r = 1.0;
        for ($i = 1; $i <= $k; $i++) {
            $r = $r * ($n - $k + $i) / $i;
        }

        return $r;
    }

    /** @return array<string, mixed> */
    private static function error(string $message, string $path, string $type = 'invalidBet'): array
    {
        return ['data' => null, 'errors' => [['message' => $message, 'path' => [$path], 'errorType' => $type]]];
    }
}
