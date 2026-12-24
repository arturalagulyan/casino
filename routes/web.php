<?php

use App\Http\Controllers\Api\GameServerController;
use App\Http\Controllers\ApolloController;
use App\Http\Controllers\AristocratController;
use App\Http\Controllers\BooongoController;
use App\Http\Controllers\CrashController;
use App\Http\Controllers\DemoPlayController;
use App\Http\Controllers\EgtController;
use App\Http\Controllers\GameAssetController;
use App\Http\Controllers\IgtController;
use App\Http\Controllers\MerkurController;
use App\Http\Controllers\MicrogamingController;
use App\Http\Controllers\NetEntController;
use App\Http\Controllers\NextgenController;
use App\Http\Controllers\NovolineController;
use App\Http\Controllers\PlayNGoController;
use App\Http\Controllers\GaminatorController;
use App\Http\Controllers\IgrosoftController;
use App\Http\Controllers\KajotController;
use App\Http\Controllers\KonamiController;
use App\Http\Controllers\HacksawController;
use App\Http\Controllers\BetsoftController;
use App\Http\Controllers\NolimitController;
use App\Http\Controllers\PushGamingController;
use App\Http\Controllers\RelaxController;
use App\Http\Controllers\MascotController;
use App\Http\Controllers\PlaysonController;
use App\Http\Controllers\PlaytechNgmController;
use App\Http\Controllers\PragmaticPlayController;
use App\Http\Controllers\QuickspinController;
use App\Http\Controllers\RoyalSpinPackAssetController;
use App\Http\Controllers\RplsController;
use App\Http\Controllers\RtpSimulationReportController;
use App\Http\Controllers\WazdanController;
use App\Http\Controllers\KenoController;
use App\Http\Controllers\WmgController;
use Illuminate\Support\Facades\Route;

/*
 * The site root (`/`) and the rest of the player-facing casino are defined in
 * routes/frontend.php (registered from bootstrap/app.php).
 *
 * Game front-end delivery.
 *   /games/{code}?token=…  → boot a play session, serve the game shell
 *   /games/{code}/{path}   → static asset from the uploaded bundle
 */
// "Play demo" from the admin panel — staff only (see DemoPlayController).
Route::get('games/demo/{code}', [DemoPlayController::class, 'start'])->name('games.demo');

// "Test RTP" run results — staff only (see RtpSimulationReportController).
Route::get('admin/rtp-simulations/{token}', [RtpSimulationReportController::class, 'show'])
    ->where('token', '[0-9a-f-]{36}')
    ->name('admin.rtp-simulations.show');
Route::get('admin/rtp-simulations/{token}/download', [RtpSimulationReportController::class, 'download'])
    ->where('token', '[0-9a-f-]{36}')
    ->name('admin.rtp-simulations.download');

// Game Builder: stock art-pack previews (staff only — see RoyalSpinPackAssetController).
Route::get('admin/royalspin-packs/{pack}/{path}', RoyalSpinPackAssetController::class)
    ->where('path', '.*')
    ->name('admin.royalspin-packs.file');

Route::get('games/{code}', [GameAssetController::class, 'play'])->name('games.play');

/*
 * Real Pragmatic Play's modern "gs2c" HTML5 client hard-codes its game-command
 * endpoint at this exact path (baked into the bundle's own bootstrap config —
 * see html5Game.html's `gameConfig.gameService`), unlike the legacy `slotEvent`
 * bundles' `/game/{code}/server`. Must be registered before the asset wildcard
 * below (a GET-only route, so no ordering hazard, but kept adjacent for clarity).
 */
Route::post('games/{code}/gs2c/v3/gameService', [GameServerController::class, 'handle'])
    ->name('games.server.gs2c');

/*
 * Play'n GO: its ContainerLauncher page reads its game and configuration from
 * a "CoreWeb" base (our shell points it at /playngo/{session}/) and posts every
 * line-protocol packet to `server` — auth is the game-session token in the
 * path, CSRF-excluded in bootstrap/app.php.
 */
Route::prefix('playngo/{token}')->group(function () {
    Route::get('games/getgamebygid/{gid}', [PlayNGoController::class, 'game']);
    Route::get('games/{id}', [PlayNGoController::class, 'game'])->whereNumber('id');
    Route::get('configuration/prelaunchconfiguration', [PlayNGoController::class, 'prelaunch']);
    Route::get('configuration/v2', [PlayNGoController::class, 'configuration']);
    Route::post('server', [PlayNGoController::class, 'server'])->name('games.server.playngo');
});

/*
 * NetEnt: its HTML5 client calls `{server}servlet/CasinoGameServlet;jsession=<s>?action=…`
 * (GET); our page sets `server=/netent/{session}/`. The `;jsession=…` path
 * parameter is part of the last segment.
 */
Route::get('netent/{token}/servlet/{servlet}', [NetEntController::class, 'servlet'])
    ->where('servlet', '(CasinoGameServlet|InfoServlet).*')   // InfoServlet: roulette statistics
    ->name('games.server.netent');

/*
 * Apollo Games: our page tunnels the client's WebSocket frames
 * (`name=casino.spin…`) to `POST /apollo/{session}/casino.spin`.
 */
Route::post('apollo/{token}/{action}', [ApolloController::class, 'action'])
    ->where('action', 'casino\.[A-Za-z.]+')
    ->name('games.server.apollo');

/*
 * IGT: its client calls `{server}/<action>&…` with `server=/igt/{session}/rgs?`.
 */
Route::match(['get', 'post'], 'igt/{token}/rgs', [IgtController::class, 'engine'])
    ->name('games.server.igt');

/*
 * Novoline (Greentube): our page's WebSocket shim POSTs each client frame.
 */
Route::post('novoline/{token}/ws', [NovolineController::class, 'frame'])
    ->name('games.server.novoline');

/*
 * Booongo: its game runner POSTs `{server_url}?gsc=<command>` with `server_url=/booongo/{session}/engine`.
 */
Route::post('booongo/{token}/engine', [BooongoController::class, 'engine'])
    ->name('games.server.booongo');

/*
 * EGT: our page's WebSocket shim POSTs each client frame (JSON, or a bare `ping`).
 */
Route::post('egt/{token}/ws', [EgtController::class, 'frame'])
    ->name('games.server.egt');

/*
 * Merkur (Edict): the launcher calls `serverURL` + `<path>` — our
 * /merkur/{session}/engine?<path>, the path being the raw query string.
 */
Route::match(['get', 'post', 'put', 'delete'], 'merkur/{token}/engine', [MerkurController::class, 'engine'])
    ->name('games.server.merkur');

/*
 * Pragmatic Play: its client calls `<contextPath>gameService` (and saveSettings.do, …)
 * with contextPath = /pragmatic/{session}/ — form bodies, `key=value&…` replies.
 */
Route::match(['get', 'post'], 'pragmatic/{token}/{endpoint?}', [PragmaticPlayController::class, 'endpoint'])
    ->where('endpoint', '.*')
    ->name('games.server.pragmatic');

/*
 * Microgaming (Titan): the shell's config is /microgaming/{session}/config.js
 * (Betboy's mg/config.php — not `.php`: nginx hands those to fastcgi) and its
 * API root /microgaming/{session}/engine?<path> (Betboy's WebEngine.php?<path>).
 */
Route::get('microgaming/{token}/config.js', [MicrogamingController::class, 'config'])
    ->name('games.server.microgaming.config');
Route::match(['get', 'post', 'delete'], 'microgaming/{token}/engine', [MicrogamingController::class, 'engine'])
    ->name('games.server.microgaming');
Route::match(['get', 'post'], 'microgaming/{token}/{path}', [MicrogamingController::class, 'page'])
    ->where('path', '.*')
    ->name('games.server.microgaming.page');

/*
 * Wazdan: our page's WebSocket shim POSTs each client frame (hex of the
 * AES-encrypted JSON) to /wazdan/{session}; the client's rules page comes
 * from its `help_url` = /wazdan/{session}/help (not get.php: nginx hands any `.php` path to fastcgi). Its error reporter posts
 * to the host's /wz/common/envelope.json — taken and dropped; its diag_url
 * (the host's /wz/common/api.json, POSTed) answers ok.
 */
Route::post('wazdan/{token}', [WazdanController::class, 'frame'])
    ->name('games.server.wazdan');
Route::get('wazdan/{token}/help', [WazdanController::class, 'help'])
    ->name('games.server.wazdan.help');
Route::match(['get', 'post'], 'wz/common/envelope.json', fn () => response()->noContent());

/*
 * Playtech (NGM HTML5): our page's WebSocket shim POSTs each Socket.IO
 * message to /playtech/{session}; the reply is the list of messages to hand back.
 */
Route::post('playtech/{token}', [PlaytechNgmController::class, 'message'])
    ->name('games.server.playtech');
Route::match(['get', 'post'], 'wz/common/api.json', fn () => response()->json(['status' => 'ok']));   // its diag_url

/*
 * Playson: the client POSTs its `<client command=…>` XML to `server_url` = /playson/{session}/engine.
 */
Route::post('playson/{token}/engine', [PlaysonController::class, 'engine'])
    ->name('games.server.playson');

/*
 * Igrosoft: the client POSTs `{"req-id":…}` JSON to `server` + `<game>/<token>/<cmd>`,
 * server = /igrosoft/{session}/spin? — the command rides in the query string.
 */
Route::post('igrosoft/{token}/spin', [IgrosoftController::class, 'spin'])
    ->name('games.server.igrosoft');

/*
 * Gaminator: the client GETs `serverUrl?params={"command":…}`, serverUrl =
 * /gaminator/{session}/spin.
 */
Route::get('gaminator/{token}/spin', [GaminatorController::class, 'spin'])
    ->name('games.server.gaminator');

/*
 * Aristocrat: the client form-POSTs `cmd=…&session=…` to its server (also with
 * the command in the query string), server = /aristocrat/{session}/spin.
 */
Route::match(['get', 'post'], 'aristocrat/{token}/spin', [AristocratController::class, 'spin'])
    ->name('games.server.aristocrat');

/*
 * Quickspin: the client POSTs JSON to SESSION + `/game/play/` etc., SESSION =
 * /quickspin/{session}/engine? — the path rides in the query string.
 */
Route::match(['get', 'post'], 'quickspin/{token}/engine', [QuickspinController::class, 'engine'])
    ->name('games.server.quickspin');

/*
 * NextGen (Aristocrat on NextGen's client): `<gdmRequest>` XML POSTed to the
 * page's nyxroot, /nextgen/{session}/spin.
 */
Route::post('nextgen/{token}/spin', [NextgenController::class, 'spin'])
    ->name('games.server.nextgen');

/*
 * rpls (Aristocrat's Pompeii, Wild Splash): JSON POSTed to `<server>/ah/spin.php?action=…`,
 * server = /rpls/{session}/.
 */
Route::post('rpls/{token}/ah/spin.php', [RplsController::class, 'spin'])
    ->name('games.server.rpls');

/*
 * Kajot: our page's GAMEURL is /kajot/{session} — the client loads config/config.php
 * (its server URLs) and config/translations.js from there, then calls the REST
 * engine at /kajot/{session}/engine?<path> (the path rides in the query string).
 */
Route::get('kajot/{token}/config/config.php', [KajotController::class, 'config'])->name('games.server.kajot.config');
Route::get('kajot/{token}/config/translations.js', [KajotController::class, 'translations']);
Route::match(['get', 'post', 'delete', 'put'], 'kajot/{token}/engine', [KajotController::class, 'engine'])
    ->name('games.server.kajot');

/*
 * Konami: the client's Socket.IO events on /game, POSTed by our page's shim as
 * [event, data]; the reply lists the events to hand back.
 */
Route::post('konami/{token}', [KonamiController::class, 'emit'])->name('games.server.konami');
// All Aboard (OGS): ENDPOINT /konami-ogs/{session}? + command (initialize, play, …)
Route::match(['get', 'post'], 'konami-ogs/{token}', [KonamiController::class, 'ogs'])->name('games.server.konami-ogs');

/*
 * WMG: the client POSTs its JSON messages to REQUESTLINK (/wmg/{session}/engine) and
 * loads SESSIONBASE (/wmg/{session}/) + config/merkur_realplay_client_configs.php.
 */
Route::post('wmg/{token}/engine', [WmgController::class, 'engine'])->name('games.server.wmg');
Route::get('wmg/{token}/config/merkur_realplay_client_configs.php', [WmgController::class, 'clientConfigs']);

// Keno Austria: the client form-posts c=<command>&p=<param> to SESSION (/keno/{session}/engine?)
Route::post('keno/{token}/engine', [KenoController::class, 'engine'])->name('games.server.keno');

/*
 * Mascot: the client POSTs its JSON actions to window.serverUrl (spin.php).
 */
Route::post('mascot/{token}/spin.php', [MascotController::class, 'spin'])->name('games.server.mascot');

/*
 * Hacksaw: the client calls its RGS (env = /hacksaw/{session}): POST play/…, GET meta/gameInfo.
 */
Route::match(['get', 'post'], 'hacksaw/{token}/{path}', [HacksawController::class, 'handle'])
    ->where('path', '(play|meta|promotions|history)/[A-Za-z]+')->name('games.server.hacksaw');

/*
 * Relax: the client POSTs to its server `engine?/<action>` (gettoken, rmlogin, play…);
 * its page's CONFIGURL is cdnconfig, which names clientconfig.
 */
Route::match(['get', 'post'], 'relax/{token}/engine', [RelaxController::class, 'engine'])->name('games.server.relax');
Route::get('relax/{token}/cdnconfig', [RelaxController::class, 'cdnconfig']);
Route::get('relax/{token}/clientconfig', [RelaxController::class, 'clientconfig']);

/*
 * Push Gaming: the client calls its server `engine?/<path>` (sessions, settings, actions-v2…),
 * REQUESTURL in its frame's URL.
 */
Route::match(['get', 'post', 'put'], 'pushgaming/{token}/engine', [PushGamingController::class, 'engine'])->name('games.server.pushgaming');

/*
 * Nolimit City: `{SESSION}/socket.php` names the client's socket; its messages come one a request.
 */
Route::post('nolimit/{token}/socket', [NolimitController::class, 'open'])->name('games.server.nolimit');
Route::post('nolimit/{token}/ws', [NolimitController::class, 'message']);

/*
 * Betsoft: every command of the client is a form posted to its server (SERVLET_URL).
 */
Route::post('betsoft/{token}/spin', [BetsoftController::class, 'spin'])->name('games.server.betsoft');

/*
 * Crash games (Aviator, JetX, Rocketman, Plinko): what each client asks its session
 * host for over HTTP — the rounds themselves run on game:socket (CrashHub).
 */
Route::prefix('crash')->group(function () {
    Route::get('{token}/sp/aviator_spribe/demo.php', [CrashController::class, 'aviatorConfig']);
    Route::get('{token}/sp/aviator_spribe/empty.php', [CrashController::class, 'empty']);
    Route::get('{token}/sg/negotiate.php', [CrashController::class, 'negotiate']);
    Route::get('sg/start.php', [CrashController::class, 'start']);
    Route::get('{token}/sg/start.php', [CrashController::class, 'start']);
    Route::match(['get', 'post'], '{token}/sg/jetx_ssg/ws/{any}', [CrashController::class, 'empty'])->where('any', '.*');
    Route::post('{token}/st/ws', [CrashController::class, 'graphql']);
});
// JetX's SignalR resolves start / abort against the page's origin, as Betboy's /sg/ host had them
Route::get('sg/start.php', [CrashController::class, 'start']);
Route::match(['get', 'post'], 'sg/abort.php', [CrashController::class, 'empty']);
// Plinko's app loads its files from the host root, /st/_app/… (Betboy redirected them to its static host)
Route::get('st/{path}', [CrashController::class, 'plinkoStatic'])->where('path', '(_app/.+|[\w.-]+\.(svg|js|css|png))');

// Microgaming's classic shell POSTs its version check to the static host's commonStatic/validate.json
Route::post('games/{code}/{path}', [GameAssetController::class, 'asset'])
    ->where('path', '(.*/)?commonStatic/validate\\.json')
    ->name('games.asset.post');
Route::get('games/{code}/{path}', [GameAssetController::class, 'asset'])
    ->where('path', '.*')
    ->name('games.asset');

/*
 * Legacy per-game command endpoint. Novomatic / Greentube (`slotEvent`) bundles
 * hard-code `POST /game/<Code>/server?sessionId=…` — auth is the game-session
 * token, CSRF-excluded in bootstrap/app.php.
 */
Route::post('game/{code}/server', [GameServerController::class, 'handle'])->name('games.server.legacy');

/*
 * Legacy EGT "GamePlatform" bundles fetch this from an absolute path to learn
 * where the game WebSocket lives (see `php artisan game:socket`).
 */
Route::get('socket_config.json', function () {
    $s = config('games.socket');

    return response()->json([
        'port' => $s['public_port'].$s['path'],
        'host' => $s['public_host'],
        'prefix' => 'http://',
        'host_ws' => $s['public_host'],
        'prefix_ws' => $s['scheme'].'://',
        'ssl' => $s['scheme'] === 'wss',
    ]);
})->name('games.socket-config');
