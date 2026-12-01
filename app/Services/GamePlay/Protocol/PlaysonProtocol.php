<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\PlaysonRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Playson\PlaysonLibrary;
use App\Services\GamePlay\SpinResult;
use Illuminate\Support\Facades\Log;

/**
 * Playson's game server, our side: the client's `<client command="…">` XML
 * messages as it POSTs them to /playson/{session}/engine (Betboy's
 * skvCore/WebEngine.php), answered with `<server …>` XML.
 *
 *   connect / reconnect   the recorded ones, with our balance, currency and coins
 *   bet (next)            no round in play: the stake (coin × the game's
 *                         multiplier) taken, a round drawn from the outcome
 *                         library ({@see PlaysonLibrary}), its whole win paid,
 *                         its first reply served. A round in play (free spins,
 *                         respins): its next recorded reply, no stake
 *   bonus                 the next Hold-and-Win round of the round in play
 *   freespin              the free-spins choice: when the player picks another
 *                         than the recording did, the rest of the round comes
 *                         from a round recorded with that choice (the win
 *                         difference paid or taken back)
 *   sync, gift-*, …       bookkeeping
 *
 * Rounds are recorded at coin c (the smallest); served at coin C, every money
 * attribute is × C/c and the balance shown (`<user_new cash>`, `usercash`) is
 * ours moved by the recorded change × C/c (the round's last reply: our real balance).
 */
class PlaysonProtocol
{
    /** money attributes (cents) */
    private const array MONEY = ['cash', 'bet', 'win', 'usercash', 'line-bet', 'cash-bet', 'cash-bet-game', 'cash-win', 'free-win',
        'round_win', 'jackpot_win', 'power_win', 'total_win', 'totalwin', 'prize', 'last_nfs_win'];

    public function __construct(private readonly PlaysonLibrary $library) {}

    public function dispatch(GameContext $context, string $xml): string
    {
        $command = preg_match('/<client\b[^>]*\bcommand="([^"]+)"/', $xml, $m) ? $m[1] : '';

        // `<meta balance progress>` (Playson's loyalty wheel — the demo sessions the replies come from
        // ignore it): a real-money client would switch the wheel on and load its art, never published
        return (string) preg_replace('#<meta\b[^>]*/>|<meta\b[^>]*>.*?</meta>#s', '', $this->reply($context, $command, $xml));
    }

    private function reply(GameContext $context, string $command, string $xml): string
    {
        return match ($command) {
            'connect' => $this->connect($context),
            'reconnect' => $this->reconnect($context),
            'bet', 'next', 'bonus', 'freespin' => $this->play($context, $command, $xml),
            'sync', 'feed' => '<server command="'.$command.'">'.$this->cashTag($this->balanceCents($context)).'</server>',
            'gift-info', 'gift-sync', 'gift-postpone', 'ft-postpone' => '<server/>',
            'logout', 'leave' => '<server command="'.$command.'" status="ok"/>',
            default => '<server command="'.htmlspecialchars($command, ENT_XML1 | ENT_QUOTES).'" session="'.$this->session($context).'" status="ok"/>',
        };
    }

    private function connect(GameContext $context): string
    {
        $cfg = $this->config($context);
        $xml = (string) ($cfg['connect'] ?? '<server command="connect" status="ok"/>');
        $xml = $this->stakesInto($xml, $context);
        $xml = (string) preg_replace('/\bcurrency-id="[^"]*"/', 'currency-id="'.$context->currency->value.'"', $xml);

        return $this->withCash($this->sessionInto($xml, $context), $this->balanceCents($context));
    }

    private function reconnect(GameContext $context): string
    {
        $context->statePut(['playson' => null]);   // a round left unfinished was already paid
        $cfg = $this->config($context);
        $xml = (string) ($cfg['reconnect'] ?? '<server command="reconnect" status="ok"><state current_state="idle"/></server>');
        $xml = $this->stakesInto($xml, $context);
        $xml = (string) preg_replace('#<spin_cmd\b.*?</spin_cmd>#s', '', $xml);

        return $this->withCash($this->sessionInto($xml, $context), $this->balanceCents($context));
    }

    private function play(GameContext $context, string $command, string $xml): string
    {
        $state = $context->stateGet('playson');
        if (is_array($state)) {   // the round in play
            $round = PlaysonRound::query()->find($state['round']);
            if ($round !== null && isset($round->steps[$state['next']])) {
                if ($command === 'freespin' && $round->choice !== null
                    && preg_match('/<freespin\b[^>]*\btype="(\d+)"/', $xml, $t) && (int) $t[1] !== $round->choice) {
                    [$round, $state] = $this->switchChoice($context, $round, $state, (int) $t[1]);
                }

                return $this->serve($context, $round, (int) $state['next'], $state);
            }
            Log::info("Playson round {$state['round']}: a {$command} past the recording's end");
            $context->statePut(['playson' => null]);
        }
        if ($command !== 'bet' && $command !== 'next') {
            return $this->error($command, 'INVALID_REQUEST');
        }

        if (preg_match('/<buy\b/', $xml)) {   // the bonus buy is off in our page (never recorded)
            return $this->error($command, 'BET_INVALID');
        }
        $cfg = $this->config($context);
        $coin = preg_match('/<bet\b[^>]*\bcash="(\d+)"/', $xml, $c) ? (int) $c[1] : 0;
        if (! in_array($coin, $this->coins($context), true)) {
            return $this->error($command, 'BET_INVALID');
        }
        $mult = max(1, (int) $cfg['mult']);
        $stake = round($coin * $mult / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return $this->error($command, 'NOT_ENOUGH_MONEY');
        }
        $before = $context->balance();
        $context->placeBet($stake);
        $f = $coin / max(1, (int) ($cfg['record_coin'] ?? 1));
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $f));
        $win = round($round->win_cents * $f / 100, 2);
        $paid = $context->awardWin($win);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['playson_round' => $round->id]),
            json_encode(['round' => $round->id, 'coin' => $coin]) ?: '');

        return $this->serve($context, $round, 0, [
            'round' => $round->id, 'f' => $f, 'stake' => $stake,
            // the balance shown: ours before the bet, moved by the recording's change since its own
            'anchor' => (int) round($before * 100), 'anchor_rec' => $round->start_credit,
        ]);
    }

    /**
     * Serve recorded step `$i`, rescaled; keeps or ends the round state.
     *
     * @param  array<string, mixed>  $state
     */
    private function serve(GameContext $context, PlaysonRound $round, int $i, array $state): string
    {
        $f = (float) $state['f'];
        $step = $round->steps[$i];
        $last = ! isset($round->steps[$i + 1]);
        $shown = fn (int $rec) => (int) round((int) $state['anchor'] + ($rec - (int) $state['anchor_rec']) * $f);
        $xml = (string) $step['reply'];
        $recCash = self::cash($xml);
        $recUser = preg_match('/<game\b[^>]*\busercash="(-?\d+)"/', $xml, $u) ? (int) $u[1] : null;
        $xml = $this->scale($xml, $f);
        if ($recUser !== null) {
            $xml = (string) preg_replace('/(<game\b[^>]*\busercash=")-?\d+"/', '${1}'.$shown($recUser).'"', $xml, 1);
        }
        $cash = $last ? $this->balanceCents($context) : ($recCash !== null ? $shown($recCash) : null);
        if ($cash !== null) {
            $xml = $this->withCash($xml, $cash);
        }
        $xml = $this->sessionInto($xml, $context);

        $context->statePut(['playson' => $last ? null : array_merge($state, ['next' => $i + 1])]);

        return $xml;
    }

    /**
     * The player picked another free-spins choice than the round was recorded
     * with: carry on with a round recorded with theirs, from its own choice
     * step — the win difference settled now.
     *
     * @param  array<string, mixed>  $state
     * @return array{0: PlaysonRound, 1: array<string, mixed>}
     */
    private function switchChoice(GameContext $context, PlaysonRound $round, array $state, int $choice): array
    {
        $f = (float) $state['f'];
        $budget = (int) floor(min($context->bankAvailable(), $context->maxWin((float) ($state['stake'] ?? 0))) * 100 / max(0.01, $f));
        $other = $this->library->withChoice($round->game_key, $choice, $round->bet_cents, $budget);
        $k2 = $other ? self::choiceStep($other) : null;
        $k = (int) $state['next'];
        if ($other === null || $k2 === null) {
            Log::info("Playson round {$round->id}: no recorded round with choice {$choice} — the recorded one is played");

            return [$round, $state];
        }
        // what the rest of each round pays: from the reply before its choice to its end
        $restOld = $round->win_cents - (self::cash((string) $round->steps[$k - 1]['reply']) - $round->start_credit + $round->bet_cents);
        $restNew = $other->win_cents - (self::cash((string) $other->steps[$k2 - 1]['reply']) - $other->start_credit + $other->bet_cents);
        $delta = round(($restNew - $restOld) * $f / 100, 2);
        if ($delta > 0) {
            $context->awardWin($delta);
        } elseif ($delta < 0) {
            $context->clawback(min(-$delta, $context->balance()));
        }
        $context->recordRound(new SpinResult(0.0, max(0.0, $delta), [], [], 'choice', ['playson_round' => $other->id]),
            json_encode(['choice' => $choice, 'from' => $round->id, 'to' => $other->id, 'delta' => $delta]) ?: '');
        $shownNow = (int) round((int) $state['anchor'] + (self::cash((string) $round->steps[$k - 1]['reply']) - (int) $state['anchor_rec']) * $f);

        return [$other, array_merge($state, ['round' => $other->id, 'next' => $k2,
            'anchor' => $shownNow, 'anchor_rec' => self::cash((string) $other->steps[$k2 - 1]['reply'])])];
    }

    /** The index of a round's free-spins choice step. */
    public static function choiceStep(PlaysonRound $round): ?int
    {
        foreach ($round->steps as $i => $s) {
            if ($i > 0 && $s['cmd'] === 'freespin') {
                return $i;
            }
        }

        return null;
    }

    /** Money attributes × f (whole cents). */
    private function scale(string $xml, float $f): string
    {
        if (abs($f - 1.0) < 1e-9) {
            return $xml;
        }
        $names = implode('|', array_map(fn ($n) => preg_quote($n, '/'), self::MONEY));

        return (string) preg_replace_callback('/(?<=\s)('.$names.')="(-?\d+)"/', fn ($m) => $m[1].'="'.(int) round((int) $m[2] * $f).'"', $xml);
    }

    /** Our coins in the connect / reconnect `<stakeIncrement>`. */
    private function stakesInto(string $xml, GameContext $context): string
    {
        return (string) preg_replace('#<stakeIncrement>[^<]*</stakeIncrement>#', '<stakeIncrement>'.implode(',', $this->coins($context)).'</stakeIncrement>', $xml);
    }

    private function sessionInto(string $xml, GameContext $context): string
    {
        return (string) preg_replace('/(<server\b[^>]*\bsession=")[^"]*"/', '${1}'.$this->session($context).'"', $xml, 1);
    }

    private function withCash(string $xml, int $cents): string
    {
        if (preg_match('/<user_new\b[^>]*\bcash="/', $xml)) {
            return (string) preg_replace('/(<user_new\b[^>]*\bcash=")-?\d+"/', '${1}'.$cents.'"', $xml);
        }

        return (string) preg_replace('#</server>\s*$#', $this->cashTag($cents).'</server>', $xml);
    }

    private function cashTag(int $cents): string
    {
        return '<user_new cash="'.$cents.'"/>';
    }

    private static function cash(string $xml): int
    {
        return preg_match('/<user_new\b[^>]*\bcash="(-?\d+)"/', $xml, $m) ? (int) $m[1] : 0;
    }

    private function balanceCents(GameContext $context): int
    {
        return (int) round($context->balance() * 100);
    }

    /** A number the client echoes back; the token itself stays in the URL. */
    private function session(GameContext $context): string
    {
        return (string) $context->session()->id;
    }

    /**
     * The coins (cents) a player may pick: the game's bet options ÷ its
     * multiplier, else the recorded stakes.
     *
     * @return list<int>
     */
    public function coins(GameContext $context): array
    {
        $cfg = $this->config($context);
        $mult = max(1, (int) ($cfg['mult'] ?? 1));
        $coins = array_values(array_unique(array_filter(array_map(
            fn ($v) => (int) round((float) $v * 100 / $mult), $context->betOptions()), fn (int $c) => $c > 0)));
        if ($coins === []) {
            $coins = array_map('intval', (array) ($cfg['coins'] ?? [1]));
        }
        sort($coins);

        return $coins;
    }

    private function error(string $command, string $code): string
    {
        return '<server command="'.$command.'" status="error"><extra><error code="'.$code.'"><msg></msg></error></extra></server>';
    }

    /** @return array<string, mixed> the template's captured Playson setup */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['playson'] ?? []);
    }
}
