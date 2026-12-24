<?php

namespace App\Enums;

use App\Services\GamePlay\Engine\PaylineEngine;
use App\Services\GamePlay\Engine\TumbleEngine;
use App\Services\GamePlay\Keno\KenoServer;
use App\Services\GamePlay\Protocol\ApolloProtocol;
use App\Services\GamePlay\Protocol\AristocratProtocol;
use App\Services\GamePlay\Protocol\BooongoProtocol;
use App\Services\GamePlay\Protocol\EgtProtocol;
use App\Services\GamePlay\Protocol\GaminatorProtocol;
use App\Services\GamePlay\Protocol\HacksawProtocol;
use App\Services\GamePlay\Protocol\IgrosoftProtocol;
use App\Services\GamePlay\Protocol\IgtProtocol;
use App\Services\GamePlay\Protocol\KajotProtocol;
use App\Services\GamePlay\Protocol\KonamiOgsProtocol;
use App\Services\GamePlay\Protocol\KonamiProtocol;
use App\Services\GamePlay\Protocol\MascotProtocol;
use App\Services\GamePlay\Protocol\MerkurProtocol;
use App\Services\GamePlay\Protocol\MicrogamingProtocol;
use App\Services\GamePlay\Protocol\NetEntProtocol;
use App\Services\GamePlay\Protocol\NextgenProtocol;
use App\Services\GamePlay\Protocol\BetsoftProtocol;
use App\Services\GamePlay\Protocol\NolimitProtocol;
use App\Services\GamePlay\Protocol\NovolineProtocol;
use App\Services\GamePlay\Protocol\PlayNGoProtocol;
use App\Services\GamePlay\Protocol\PlaysonProtocol;
use App\Services\GamePlay\Protocol\PushGamingProtocol;
use App\Services\GamePlay\Protocol\RelaxProtocol;
use App\Services\GamePlay\Protocol\PlaytechNgmProtocol;
use App\Services\GamePlay\Protocol\PragmaticPlayProtocol;
use App\Services\GamePlay\Protocol\QuickspinProtocol;
use App\Services\GamePlay\Protocol\RplsProtocol;
use App\Services\GamePlay\Protocol\WazdanProtocol;
use App\Services\GamePlay\Protocol\WmgProtocol;

/**
 * The wire protocol a game's front-end bundle speaks to the server.
 *
 * A game picks one via its resolved config (`client_protocol`, normally
 * inherited from a category — e.g. the "Egt" category → GamePlatform). Each
 * value maps to one handler under App\Services\GamePlay\Protocol; there is no
 * per-provider code. Adding a legacy format (Wazdan, Playtech, …) = one new
 * case + one handler.
 */
enum ClientProtocol: string
{
    /** The rebuild's own JSON contract — POST /api/game/{code}/server (demo shell + generic bundles). */
    case Standard = 'standard';

    /** login / settings / subscribe / bet handshake over a raw `:::`-framed WebSocket (EGT-style bundles). */
    case GamePlatform = 'game_platform';

    /**
     * Legacy VanguardLTE `slotEvent` HTTP protocol: `POST /game/{code}/server`
     * with `{slotEvent:getSettings|bet|freespin|slotGamble|…}` → `{responseEvent,
     * serverResponse}`. Novomatic / Greentube front-end engine (js/loader.js +
     * js/core.js, HTML shell synthesised at request time).
     */
    case SlotEvent = 'slot_event';

    /**
     * Legacy Amatic "amarent" protocol: a WebSocket (shared with GamePlatform,
     * behind App\Services\GamePlay\SocketServer) carrying `{"gameData":"A/uNNN,…"}`
     * frames and packed hex-string replies. Front-end bundle is `amarent/index.html`.
     */
    case Amatic = 'amatic';

    /**
     * Legacy Playtech HTTP protocol: `POST /game/{code}/server?sessionId=…`
     * with a JSON body (`umid`/`ID` housekeeping calls, or a spin's `spinType`/
     * `lines`/`bet`/`index`) → a Socket.IO-v0.9-flavoured plain-text body,
     * multiple `3:::{…}` frames joined by `------` (the legacy platform faked
     * Playtech's real GWT client transport over plain HTTP — no actual
     * WebSocket/socket.io server ever ran). Front-end bundle ships a "platform"
     * GWT app (chrome/login) that hosts a nested "bib" GWT app (the game).
     * NB: legacy game codes with this protocol end in `PT` — not to be
     * confused with real Pragmatic Play (`*PM`), a different legacy protocol.
     */
    case Playtech = 'playtech';

    /**
     * Real Pragmatic Play HTTP protocol: `POST /game/{code}/server?sessionId=…`
     * with a URL-encoded (not JSON) body (`action=doInit|doSpin|slotGamble|…`)
     * → a bespoke `key=value&key2=value2` plain-text body (their own HTML5
     * "gs2c" client wire format — a few sub-actions like gamble reply in JSON
     * instead). Front-end bundle is a self-contained root `index.html`; no
     * WebSocket. Legacy game codes end in `PM` (`*PMM` = mobile).
     */
    case Pragmatic = 'pragmatic';

    /**
     * Real Pragmatic Play's MODERN "gs2c" HTML5 client (the actual current
     * Pragmatic engine — SweetBonanza, GatesofOlympus, WolfGold, … ~100
     * titles, discovered categorised as "Pragmatic" in the legacy DB despite
     * carrying no `PM` suffix). A different generation entirely from
     * {@see self::Pragmatic} (the older `*PM` titles' engine):
     *   - Bundle entry is `gs2c/html5Game.html`, not a root `index.html`.
     *   - Command endpoint is `POST /games/{code}/gs2c/v3/gameService` (baked
     *     into the bundle itself, under the asset path — not our usual
     *     `/game/{code}/server`), body/response shape otherwise similar
     *     (`action=doInit|doSpin|…` → `key=value&…` plain text).
     *   - Math model varies by game family: scatter-pays + tumble/cascade
     *     (Sweet Bonanza-style — wins counted anywhere on the grid, winning
     *     symbols removed and refilled, repeat until no more matches) for
     *     some titles, classic paylines + bespoke features (money-collect,
     *     pick-bonus, …) for others. Each legacy game folder ships its OWN
     *     copy of a `PragmaticLib` math engine (not one shared class) — this
     *     protocol currently only implements the tumble family
     *     ({@see TumbleEngine}), piloted on
     *     SweetBonanza.
     */
    case PragmaticTumble = 'pragmatic_tumble';

    /**
     * The other big branch of the modern Pragmatic "gs2c" family (see
     * {@see self::PragmaticTumble} for the split rationale) — classic
     * paylines (5x3, wild substitution, count-indexed-from-the-end paytable)
     * plus a "money/coin" symbol carrying a weighted-random cash value
     * summed into the win every spin, and a separate `doMysteryScatter`
     * action that grants an ungated free-spins round (legacy quirk, ported
     * as-is). No tumble/cascade — each `doSpin` is one independent board
     * draw; free spins are just a persisted counter. Same transport as
     * {@see self::PragmaticTumble} (`POST /games/{code}/gs2c/v3/gameService`),
     * different math entirely — {@see PaylineEngine},
     * piloted on AztecKing. Per-title extras this doesn't cover (WolfGold's
     * "hold and spin" money-collect bonus round, mystery-symbol stacking
     * during free spins, pick-a-prize wheels) are the same class of gap as
     * every other provider's bespoke bonus mechanics.
     */
    case PragmaticPayline = 'pragmatic_payline';

    /**
     * Play'n GO's line protocol (`d=<seq>\r\n<session>\r\n<command lines>`)
     * over plain HTTP POST to `/playngo/{session}/server` — the client's
     * `defaultProtocol: http` transport (Play'n GO's own servers also carry it
     * over a SignalR hub). The page is a synthesised ContainerLauncher shell;
     * its config endpoints live under `/playngo/{session}/`. Spins are served
     * from an outcome library of rounds recorded on Play'n GO's practice
     * server ({@see PlayNGoProtocol}).
     */
    case PlayNGo = 'playngo';

    /**
     * NetEnt's classic HTML5 client protocol: `GET {server}servlet/
     * CasinoGameServlet;jsession=<session>?action=init|paytable|spin|freespin…`
     * → a flat `key=value&…` body. Our page hands the client
     * `server=/netent/{session}/` and `sessId=<session>` in its query string
     * (the parameters NetEnt's launcher would add). Spins are served from an
     * outcome library of rounds recorded on a NetEnt demo session
     * ({@see NetEntProtocol}).
     */
    case NetEnt = 'netent';

    /**
     * Apollo Games' casino server protocol: `casino.init` / `casino.spin` /
     * `casino.gamble` / … with JSON bodies. Apollo's client sends them as
     * WebSocket text frames (`name=<action>\n<headers>\n\n<json>`); our page
     * replaces the browser's WebSocket for that one URL with a shim that
     * POSTs each frame to `/apollo/{session}/<action>` and hands the reply back
     * as a frame. Spins are served from an outcome library of rounds recorded
     * on a Betboy demo session ({@see ApolloProtocol}).
     */
    case Apollo = 'apollo';

    /**
     * IGT's RGS protocol ("Skateboard" HTML5 clients): `GET|POST
     * {server}/<action>&…` — authenticate, paytable, currency, initstate,
     * play — JSON in and out. Our page sets `server=/igt/{session}/rgs?`.
     * Spins are served from an outcome library of rounds recorded on a
     * Betboy demo session ({@see IgtProtocol}).
     */
    case Igt = 'igt';

    /**
     * Greentube's game server (Novoline HTML5 slots): one WebSocket of text
     * frames (type character + ÿ-separated fields). Our page's WebSocket shim
     * POSTs each frame to /novoline/{session}/ws. Spins are served from an
     * outcome library of rounds recorded on a Betboy demo session
     * ({@see NovolineProtocol}).
     */
    case Novoline = 'novoline';

    /**
     * Booongo's game server: the game runner POSTs `{server_url}?gsc=<command>`
     * (login / start / play / sync) with JSON bodies. Our page sets
     * `server_url=/booongo/{session}/engine`. Spins are served from an outcome
     * library of rounds recorded on a Betboy demo session ({@see BooongoProtocol}).
     */
    case Booongo = 'booongo';

    /**
     * EGT's (Amusnet's) game server: one WebSocket of JSON frames — login /
     * settings / subscribe / bet {gameCommand: bet|gamble|collect} — plus a
     * bare `ping`. Our page's WebSocket shim POSTs each frame to
     * /egt/{session}/ws. Spins are served from an outcome library of rounds
     * recorded on a Betboy demo session ({@see EgtProtocol}). The legacy
     * {@see self::GamePlatform} emulates the same wire with our own maths.
     */
    case Egt = 'egt';

    /**
     * Merkur's (Edict "EOC") game server: the launcher calls
     * `WebEngine.php?<path>` with JSON bodies — the gateway's launcher data,
     * then `…/commands/commands` {gameActionId: INIT | PLAY | FINISH_GAME |
     * RISK_*}. Our page sets `serverURL=/merkur/{session}/engine?`. Spins are
     * served from an outcome library of rounds recorded on a Betboy demo
     * session ({@see MerkurProtocol}).
     */
    case Merkur = 'merkur';

    /**
     * Pragmatic Play's real game service ("gs2c", the client Betboy serves):
     * `POST <contextPath>gameService` with a form body (`action=doInit|doSpin|
     * doCollect|doBonus|…`) → a flat `key=value&…` body. Our page sets
     * `gameService=/pragmatic/{session}/gameService`. Spins are served from an
     * outcome library of rounds recorded on a Betboy demo session
     * ({@see PragmaticPlayProtocol}). Not to
     * be confused with {@see self::Pragmatic} / {@see self::PragmaticTumble} /
     * {@see self::PragmaticPayline}, the legacy re-implementations with our own maths.
     */
    case PragmaticPlay = 'pragmatic_play';

    /**
     * Wazdan's RGS (the GWT client Betboy serves): JSON requests
     * `{service, act: START|PRIZE_TO_BANK|GAMBLING_*|…, arg, id}` over a
     * WebSocket, AES-encrypted with the client's default key. Our page's
     * WebSocket shim POSTs each frame to `/wazdan/{session}`. Spins are served
     * from an outcome library of rounds recorded on a Betboy demo session
     * ({@see WazdanProtocol}).
     */
    case Wazdan = 'wazdan';

    /**
     * Playtech's NGM HTML5 games as Betboy serves them (the GWT "platform"
     * chrome + a GWT game module) — not the legacy Playtech bundles above.
     * Socket.IO 0.9 over a WebSocket, JSON messages typed by `ID`
     * (40021 CasinoSpinRequest → the game's spin response …). Our page's
     * WebSocket shim POSTs each message to `/playtech/{session}`. Spins are
     * served from an outcome library of rounds recorded on a Betboy demo
     * session ({@see PlaytechNgmProtocol}).
     */
    case PlaytechNgm = 'playtech_ngm';

    /**
     * Microgaming's Titan HTML5 games as Betboy serves them: the shell calls
     * the casino's "Veyron" API (`/accounts/login/…`, then
     * `/games/module/<mid>/client/<cid>/play` with an XML game packet wrapped in
     * JSON) — our page points it at /microgaming/{session}/engine?<path>. Spins
     * are served from an outcome library of rounds recorded on a Betboy demo
     * session ({@see MicrogamingProtocol}).
     */
    case Microgaming = 'microgaming';

    /**
     * Playson's HTML5 games as Betboy serves them: the client POSTs
     * `<client command="…">` XML messages (connect, reconnect, bet, bonus,
     * freespin, …) to its `server_url` — our page names
     * /playson/{session}/engine. Spins are served from an outcome library of
     * rounds recorded on a Betboy demo session
     * ({@see PlaysonProtocol}).
     */
    case Playson = 'playson';

    /**
     * Betboy's "Crash Games" — Aviator, JetX, Rocketman (multiplier rounds
     * run live on game:socket, one table per player, each client's own wire:
     * SmartFox / SignalR / Socket.IO, see App\Services\GamePlay\Crash\CrashHub)
     * and Plinko (GraphQL over HTTP). Template bonus_config.crash.kind says which.
     */
    case Crash = 'crash';

    /**
     * Igrosoft's HTML5 games as Betboy serves them (Crazy Monkey, Fruit
     * Cocktail, …): the client POSTs `{"req-id":…}` JSON to its `server` +
     * `<game>/<token>/<cmd>` (init, start, finish, risk, meta, …) — our page
     * names /igrosoft/{session}/spin?. A round (bonus games and free games
     * included) is one `start` reply, served from an outcome library recorded
     * on a Betboy demo session ({@see IgrosoftProtocol}).
     */
    case Igrosoft = 'igrosoft';

    /**
     * Novomatic's classic Gaminator HTML5 games as Betboy serves them (Book of
     * Ra, Sizzling Hot, …): a Phaser client GETs `serverUrl?params={"command":
     * init|spin|double|collect,…}` — our page names /gaminator/{session}/spin.
     * A round (free games included) is served from an outcome library recorded
     * on a Betboy demo session ({@see GaminatorProtocol}).
     */
    case Gaminator = 'gaminator';

    /**
     * Aristocrat's HTML5 games as Betboy serves them — the PIXI client (*_html,
     * Werewolf Wild, Queen of the Nile 2, …) and the Cocos one (*_at, Geisha,
     * Buffalo 2, …): form POSTs `cmd=gameSpin&session=…` to the game server —
     * our page names /aristocrat/{session}/spin. A round (free spins included)
     * is served from an outcome library recorded on a Betboy demo session
     * ({@see AristocratProtocol}).
     */
    case Aristocrat = 'aristocrat';

    /**
     * Quickspin's HTML5 games as Betboy serves them (Sevens High, Big Bad Wolf,
     * …): JSON POSTs to `SESSION` + `/game/play/` etc. (the path in the query
     * string) — our page names /quickspin/{session}/engine?. A round (respins,
     * free spins, picks) is served from an outcome library recorded on a Betboy
     * demo session ({@see QuickspinProtocol}).
     */
    case Quickspin = 'quickspin';

    /**
     * Aristocrat games on NextGen's client as Betboy serves them (Zorro, Queen of
     * the Nile 2, Red Baron, Choy Sun Doa): `<gdmRequest>` XML, its payload
     * `MSGID=BET|FREE_GAME|FEATURE_*&…` — our page names /nextgen/{session}/spin.
     * A round (features, free games) is served from an outcome library recorded on
     * a Betboy demo session ({@see NextgenProtocol}).
     */
    case Nextgen = 'nextgen';

    /**
     * Aristocrat's Pompeii and Wild Splash as Betboy serves them (ah/wrapper2.html:
     * the PIXI engine behind the rpls adapter): JSON POSTed to
     * `<server>/ah/spin.php?action=init|get|take|double|quad` — our page names
     * /rpls/{session}/. A round (its free games in one reply) is served from an
     * outcome library recorded on a Betboy demo session ({@see RplsProtocol}).
     */
    case Rpls = 'rpls';

    /**
     * Kajot's HTML5 games as Betboy serves them (`*_kjt_html`): the client loads
     * its server config from `GAMEURL/config/config.php` (ours: /kajot/{session})
     * and calls `<serverUrl>/api/1/casinos/0/…` — settings, sessions, rounds/N/add
     * (the whole round, free spins included), rounds/N/update, balance. Rounds
     * are served from an outcome library recorded on a Betboy demo session
     * ({@see KajotProtocol}).
     */
    case Kajot = 'kajot';

    /**
     * Konami's HTML5 games as Betboy serves them (`*_knm_html`): Socket.IO on the
     * `/game` namespace — `open`, `reels`, `spin`, … — shimmed to HTTP posts to
     * /konami/{session}. Rounds are served from an outcome library recorded on a
     * Betboy demo session ({@see KonamiProtocol}).
     */
    case Konami = 'konami';

    /**
     * Konami's All Aboard games (`allaboard*_knm`, a Phaser client): JSON POSTed to
     * `ENDPOINT` + `initialize` / `play` — ours: /konami-ogs/{session}/engine?.
     * Rounds are served from an outcome library recorded on a Betboy demo session
     * ({@see KonamiOgsProtocol}).
     */
    case KonamiOgs = 'konami_ogs';

    /**
     * Mascot Gaming's games as Betboy serves them: JSON POSTed to `serverUrl`
     * (`{"action":"init"|"spin"|…}`) — ours: /mascot/{session}/spin.php. Rounds are
     * served from an outcome library recorded on a Betboy demo session
     * ({@see MascotProtocol}).
     */
    case Mascot = 'mascot';

    /**
     * WMG's slots as Betboy serves them (`*_wmg`, spin 1 / hold / spin 2 and a pick
     * bonus): JSON messages POSTed to `REQUESTLINK` (MTP = WMG_GAME_START1_REQUEST, …)
     * — ours: /wmg/{session}/engine. Rounds are served from an outcome library
     * recorded on a Betboy demo session, spin 2 played out by the game's own prize
     * table where the player's holds differ ({@see WmgProtocol}).
     */
    case Wmg = 'wmg';

    /**
     * Keno Austria (Betboy's "virtual games" client): form posts `c=<command>&p=…`
     * to SESSION — ours: /keno/{session}/engine?. Its draws are our own, shared by
     * every player: one every 180 s, tickets on the next ({@see KenoServer}).
     */
    case Keno = 'keno';

    /**
     * Hacksaw Gaming's games as Betboy serves them: JSON POSTed to the RGS `env` +
     * play/authenticate, play/bet (a whole round per bet, then continueInstructions)
     * — ours: /hacksaw/{session}/…. Rounds are served from an outcome library
     * recorded on a Betboy demo session ({@see HacksawProtocol}).
     */
    case Hacksaw = 'hacksaw';

    /**
     * Relax Gaming's games as Betboy serves them: JSON POSTed to the game server's
     * `?/<action>` (gettoken, rmlogin, play {ga: spin | pick…}) — a whole round per
     * spin unless it waits for the player's pick; ours: /relax/{session}/engine.
     * Rounds are served from an outcome library recorded on a Betboy demo session
     * ({@see RelaxProtocol}).
     */
    case Relax = 'relax';

    /**
     * Push Gaming's games as Betboy serves them: JSON over HTTP on `REQUESTURL/<path>`
     * (sessions, settings, actions-v2 — a whole round per action unless it waits for
     * the player's choice); ours: /pushgaming/{session}/engine?. Rounds are served
     * from an outcome library recorded on a Betboy demo session ({@see PushGamingProtocol}).
     */
    case PushGaming = 'pushgaming';

    /**
     * Nolimit City's game server as Betboy runs it: {@see NolimitProtocol}. The client
     * opens a WebSocket its server names (`socket.php`) and sends RC4-scrambled JSON
     * (init, normalBet, featureBet, zeroBet); the mirrored client's goes over HTTP:
     * /nolimit/{session}/ws. Rounds are served from an outcome library recorded on a
     * Betboy demo session.
     */
    case Nolimit = 'nolimit';

    /**
     * Betsoft's game server as Betboy runs it: {@see BetsoftProtocol}. A form POST per
     * command (ENTER, PLACEBET, DOBONUS…), answered with a query string; ours:
     * /betsoft/{session}/spin. Rounds are served from an outcome library recorded on
     * a Betboy demo session.
     */
    case Betsoft = 'betsoft';

    public function label(): string
    {
        return match ($this) {
            self::Standard => 'Standard (HTTP JSON)',
            self::GamePlatform => 'GamePlatform (WebSocket)',
            self::SlotEvent => 'slotEvent (legacy HTTP)',
            self::Amatic => 'Amatic amarent (WebSocket)',
            self::Playtech => 'Playtech (legacy HTTP)',
            self::Pragmatic => 'Pragmatic Play (legacy HTTP)',
            self::PragmaticTumble => 'Pragmatic Play gs2c (modern HTTP)',
            self::PragmaticPayline => 'Pragmatic Play gs2c payline (modern HTTP)',
            self::PlayNGo => "Play'n GO (line protocol over HTTP)",
            self::NetEnt => 'NetEnt (CasinoGameServlet over HTTP)',
            self::Apollo => 'Apollo Games (casino.* over HTTP)',
            self::Igt => 'IGT (RGS WebEngine over HTTP)',
            self::Novoline => 'Novoline / Greentube (WebSocket shim → HTTP)',
            self::Booongo => 'Booongo (WebEngine over HTTP)',
            self::Egt => 'EGT (WebSocket shim → HTTP)',
            self::Merkur => 'Merkur / Edict (WebEngine over HTTP)',
            self::PragmaticPlay => 'Pragmatic Play (recorded gs2c over HTTP)',
            self::Wazdan => 'Wazdan (WebSocket shim → HTTP)',
            self::PlaytechNgm => 'Playtech NGM (Socket.IO shim → HTTP)',
            self::Microgaming => 'Microgaming Titan (Veyron XML packets over HTTP)',
            self::Playson => 'Playson (XML over HTTP)',
            self::Crash => 'Crash games (live rounds on game:socket / GraphQL)',
            self::Igrosoft => 'Igrosoft (JSON over HTTP)',
            self::Gaminator => 'Gaminator (JSON over HTTP GET)',
            self::Aristocrat => 'Aristocrat (form POST, JSON)',
            self::Quickspin => 'Quickspin (JSON over HTTP)',
            self::Nextgen => 'NextGen (GDM XML over HTTP)',
            self::Rpls => 'Aristocrat rpls (JSON over HTTP)',
            self::Kajot => 'Kajot (REST over HTTP)',
            self::Konami => 'Konami (Socket.IO shim → HTTP)',
            self::KonamiOgs => 'Konami All Aboard (JSON over HTTP)',
            self::Mascot => 'Mascot (JSON over HTTP)',
            self::Wmg => 'WMG (JSON messages over HTTP)',
            self::Keno => 'Keno Austria (shared draws, form posts over HTTP)',
            self::Hacksaw => 'Hacksaw Gaming (RGS JSON over HTTP)',
            self::Relax => 'Relax Gaming (JSON over HTTP)',
            self::PushGaming => 'Push Gaming (JSON over HTTP)',
            self::Nolimit => 'Nolimit City (WebSocket messages over HTTP)',
            self::Betsoft => 'Betsoft (forms over HTTP)',
        };
    }

    public function usesWebSocket(): bool
    {
        return $this === self::GamePlatform || $this === self::Amatic;
    }
}
