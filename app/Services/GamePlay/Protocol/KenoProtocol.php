<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\KenoDraw;
use App\Models\KenoTicket;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Keno\KenoMath;
use App\Services\GamePlay\Keno\KenoServer;
use Illuminate\Support\Carbon;

/**
 * Keno Austria's wire (Betboy's "virtual games" client): every call is a form
 * post `c=<command>&p=<param>&x=<platform>` to SESSION, answered with text —
 * mostly a JSON array. Commands a player's client sends (the rest belong to
 * cashier terminals and other games of the suite, answered empty):
 *
 *   100   login: the game list (Keno on), credit, chips, stake limits
 *   103   credit
 *   901 / 902   seconds to the next draw / the round drawn last
 *   903   the last draw (i1…i20), seconds to the next one, the wintable
 *   903a  the wintable alone (pogodjeni: after each ball, how many tickets
 *         of this shop on that draw hold 1…10 hits)
 *   903b  the last draw's winning tickets of this shop
 *   904   the player's tickets of a day; 904a the draws of a day
 *   905   place a ticket {stk, nms} on the next draw
 *   990   jackpots — none: their panels stay empty
 *
 * Replies keep Betboy's shapes (strings where it sends strings).
 */
class KenoProtocol
{
    public function __construct(private readonly KenoServer $server) {}

    public function handle(GameContext $context, string $cmd, string $param): string
    {
        return match ($cmd) {
            '100' => $this->json($this->login($context)),
            '103' => $this->json([['c' => round($context->balance(), 2), 'remote' => '1']]),
            '901' => (string) KenoServer::secondsLeft(),
            '902' => (string) KenoServer::lastRound(),
            '903' => $this->json([$this->lastDraw($context)]),
            '903a' => $this->json([['pogodjeni' => $this->wintable($context, KenoServer::lastRound())]]),
            '903b' => $this->json($this->winners($context)),
            '904' => $this->json($this->tickets($context, $param)),
            '904a' => $this->json($this->results($param)),
            '905' => $this->json([$this->place($context, $param)]),
            '906' => '[]',
            '990' => $this->json([['qsec' => '0', 'jp2' => 0, 'jp3' => 0, 'jploc' => 0, 'jp2ac' => '0', 'jp3ac' => '0', 'jplocac' => '0',
                'tp1' => '', 'tp2' => '', 'tp3' => '']]),
            '990a' => '[]',
            default => '',
        };
    }

    /**
     * Stake limits and chips: the game's bet options (chips: the lowest three).
     *
     * @return array{0: float, 1: float, 2: list<float>}
     */
    public static function limits(GameContext $context): array
    {
        $options = array_values(array_filter(array_map('floatval', $context->betOptions()), fn (float $v) => $v > 0));
        sort($options);
        if ($options === []) {
            $options = [0.5, 1.0, 2.0, 5.0, 10.0, 20.0, 50.0];
        }
        $chips = array_slice($options, 0, 3);
        while (count($chips) < 3) {
            $chips[] = $chips[count($chips) - 1];
        }

        return [$options[0], $options[count($options) - 1], $chips];
    }

    /** @return list<mixed> the login array, as Betboy's (only Keno on; a player terminal) */
    private function login(GameContext $context): array
    {
        [$min, $max, $chips] = self::limits($context);

        return ['0', 0, (string) $context->user->id, '1', null, '0', '0', '0', '0', '0', '1', '0', '0', '0', '0',
            round($context->balance(), 2), '0', '0', $chips[0], $chips[1], $chips[2], $min, $max];
    }

    /** @return array<string, mixed> */
    private function lastDraw(GameContext $context): array
    {
        $round = KenoServer::lastRound();
        $draw = $this->server->draw($round);
        $row = ['sec' => KenoServer::secondsLeft(), 'round' => (string) $round];

        return $row + $this->balls($draw) + ['mlt' => '0', 'pogodjeni' => $this->wintable($context, $round)];
    }

    /** @return array<string, string> i1…i22 (i21, i22: bonus balls — never) */
    private function balls(?KenoDraw $draw): array
    {
        $row = [];
        for ($i = 0; $i < 22; $i++) {
            $row['i'.($i + 1)] = (string) ($draw->numbers[$i] ?? 0);
        }

        return $row;
    }

    /** JSON (as a string) of 20 rows p1…p10: tickets of the shop on `$round` with that many hits after each ball */
    private function wintable(GameContext $context, int $round): string
    {
        $draw = KenoDraw::find($round);
        $tickets = $draw ? KenoTicket::query()->where('round', $round)->where('shop_id', $context->game->shop_id)->pluck('numbers') : collect();
        $rows = [];
        for ($ball = 1; $ball <= KenoMath::DRAWN; $ball++) {
            $row = array_fill_keys(array_map(fn (int $h) => "p{$h}", range(1, 10)), 0);
            foreach ($tickets as $numbers) {
                $h = KenoMath::hits((array) $numbers, $draw->numbers, $ball);
                if ($h > 0) {
                    $row["p{$h}"]++;
                }
            }
            $rows[] = $row;
        }

        return (string) json_encode($rows);
    }

    /** @return list<array{tikid: string, win: float, jacks: string}> */
    private function winners(GameContext $context): array
    {
        $round = KenoServer::lastRound();
        $this->server->draw($round);

        return KenoTicket::query()->where('round', $round)->where('shop_id', $context->game->shop_id)
            ->where('payout', '>', 0)->orderByDesc('payout')->limit(20)->get()
            ->map(fn (KenoTicket $t) => ['tikid' => (string) $t->id, 'win' => (float) $t->payout, 'jacks' => '0'])->all();
    }

    /** @return list<array<string, mixed>> the player's tickets of the day asked (newest first) */
    private function tickets(GameContext $context, string $param): array
    {
        [$from, $to] = $this->days($param);
        $tickets = KenoTicket::query()->where('user_id', $context->user->id)->where('game_id', $context->game->id)
            ->whereBetween('created_at', [$from, $to])->orderByDesc('id')->limit(200)->get();
        $draws = KenoDraw::query()->whereIn('round', $tickets->where('status', '!=', KenoTicket::OPEN)->pluck('round')->unique())
            ->get()->keyBy('round');

        return $tickets->map(function (KenoTicket $t) use ($draws) {
            $row = ['tkt' => (string) $t->id, 'tme' => $t->created_at->timezone(config('app.timezone'))->format('d/m/Y H:i'), 'round' => (string) $t->round];
            for ($i = 0; $i < 10; $i++) {
                $row['b'.$i] = isset($t->numbers[$i]) ? (string) $t->numbers[$i] : 0;
            }
            $row['stk'] = self::amount((float) $t->stake);
            $draw = $t->status === KenoTicket::OPEN ? null : $draws->get($t->round);
            for ($i = 0; $i < 22; $i++) {   // the draw once settled (open: the client marks the balls shown so far)
                $row['i'.($i + 1)] = $draw ? (string) ($draw->numbers[$i] ?? 0) : null;
            }

            return $row + ['status' => $t->status, 'payout' => number_format((float) ($t->status === KenoTicket::OPEN ? 0 : $t->payout), 2, '.', '')];
        })->all();
    }

    /** @return list<array<string, string>> the draws of the day asked (newest first, up to now) */
    private function results(string $param): array
    {
        [$from, $to] = $this->days($param);
        $lo = intdiv($from->getTimestamp() + KenoServer::CYCLE - 1, KenoServer::CYCLE);
        $hi = min(intdiv($to->getTimestamp(), KenoServer::CYCLE), KenoServer::lastRound());

        return KenoDraw::query()->whereBetween('round', [$lo, $hi])->orderByDesc('round')->limit(100)->get()
            ->map(function (KenoDraw $d) {
                $row = ['roundid' => (string) $d->round,
                    'tme' => Carbon::createFromTimestamp($d->round * KenoServer::CYCLE)->timezone(config('app.timezone'))->format('d/m/Y H:i')];
                for ($i = 0; $i < 21; $i++) {
                    $row['i'.($i + 1)] = isset($d->numbers[$i]) ? (string) $d->numbers[$i] : '';
                }

                return $row;
            })->all();
    }

    /** @return array<string, mixed> */
    private function place(GameContext $context, string $param): array
    {
        $p = json_decode($param, true);
        $picks = is_array($p) ? KenoMath::picks((string) ($p['nms'] ?? '')) : null;
        $stake = is_array($p) && is_numeric($p['stk'] ?? null) ? (float) $p['stk'] : 0.0;
        [$min, $max] = self::limits($context);
        [$msg, $ticket] = $picks === null ? ['-1', null] : $this->server->place($context, $stake, $picks, $min, $max);
        if (! $ticket) {
            return ['msg' => $msg, 'remote' => '1'];
        }

        return ['msg' => 0, 'rzlt' => $this->receipt($ticket)];
    }

    /** The printable ticket (cashier terminals print it; a player's client ignores it) */
    private function receipt(KenoTicket $t): string
    {
        $line = fn (string $k, string $v) => '<div><div style="width:50%;float:left;">'.e($k).':</div><div style="width:50%;float:left;text-align:right;">'.e($v).'</div></div></br>';
        $rule = '<div style="font-size:14px;height:14px;text-align:center;border-bottom:2px dashed #000;"></div></br>';

        return '<div style="text-align:center;"><img src="./res/img/pri/pkeno.jpg" height="250" width="300"></div>'
            .'<div style="margin:10px;font-family: Arial; font-size:14px;"></br>'.$rule
            .$line('Ticket Time', $t->created_at->timezone(config('app.timezone'))->format('Y/m/d H:i:s'))
            .$line('Ticket ID', (string) $t->id).$line('Round', (string) $t->round).$rule
            .'<div style="text-align:center;height:30px;line-height:30px; font-size:20px;font-weight:bold;">'.implode('&nbsp;', $t->numbers).'</div>'.$rule
            .'<div style="font-weight:bold;">'.$line('Total stake', self::amount((float) $t->stake)).'</div></div>';
    }

    /** @return array{0: Carbon, 1: Carbon} the day range of {"from":"2026-12-3","to":…} (today if unreadable) */
    private function days(string $param): array
    {
        $p = json_decode($param, true);
        $tz = config('app.timezone');
        try {
            $from = Carbon::parse((string) ($p['from'] ?? 'today'), $tz)->startOfDay();
            $to = Carbon::parse((string) ($p['to'] ?? 'today'), $tz)->endOfDay();
        } catch (\Throwable) {
            [$from, $to] = [Carbon::today($tz), Carbon::today($tz)->endOfDay()];
        }

        return [$from, $to];
    }

    /** 1, 0.5, 2.25 — as the client shows stakes */
    private static function amount(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    private function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_SLASHES);
    }
}
