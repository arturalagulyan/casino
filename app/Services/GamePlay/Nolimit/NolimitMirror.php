<?php

namespace App\Services\GamePlay\Nolimit;

use App\Services\GamePlay\Kkm\StaticMirror;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Mirrors a Nolimit City client off Betboy's static host
 * (`https://static.joker-entry.link/nl/`) — the bundle ($outDir):
 *
 *   index.html                    Betboy's launch page: nolimit.js and its options, their hosts
 *                                 named {{NL_ROOT}} (the bundle), {{NL_SESSION}} (the game server)
 *   nl/commonStatic/              nl-latest.min.js (nolimit.js), the loading screen, timers' worker
 *   nl/loader/loader.html         the loading screen's page
 *   nl/fonts/                     the Google fonts older clients ask for
 *   nl/games/<id>/info.json       the version nolimit.js loads:
 *   nl/games/<id>/<version>/      game.js, nolimit/ (rules, paytable), resources/ (sheets, spine,
 *                                 sounds), node_modules/@nolimit*…/resources/ (keypad, promo panel…)
 *
 * nolimit.js writes the client into a frame of its own, so what the client needs
 * of ours goes into game.js: its socket over HTTP ({@see SOCKET}).
 *
 * game.js names its files relative to folders it joins on elsewhere: a bare
 * name is looked for in each folder the script names. (Not to be remembered from
 * one game to the next: a package at one version is not whole in every game.)
 */
class NolimitMirror extends StaticMirror
{
    /** An @import of a Google font, with the line break after it (a script's too). */
    private const string FONTS = '~@import\s+url\([\'"]?(https://fonts\.googleapis\.com/[^)\'"]+)[\'"]?\);?(?:\\\\n)?~';

    /** Those met. @var list<string> */
    private array $fonts = [];

    public const string HOST = 'https://static.joker-entry.link/nl/';

    private const string FILE = '(?:json|png|webp|jpe?g|gif|svg|mp3|mp4|webm|woff2?|ttf|TTF|fnt|css|mustache)';

    /** Folders the older clients' scripts put together from pieces. */
    private const array FOLDERS = ['promo-panel/resources/default/icons/', 'slot-keypad/resources/default/icons/', 'slot-keypad/resources/default/img/',
        'slot-launcher/resources/default/gui/', 'slot-launcher/resources/default/fonts/opensans/'];

    /**
     * The client's socket, one POST a message, one at a time: NolimitController
     * answers each as the socket would. A lost one is not sent again: it may have
     * been a bet. Other sockets are left alone.
     */
    private const string SOCKET = <<<'JS'
(function(){var R=window.WebSocket;function S(u){var t=this;t.url=u;t.to=u.replace(/^ws/,"http").replace(/\?.*$/,"");t.readyState=0;t.q=[];t.h={};
setTimeout(function(){t.readyState=1;t.e("open",{type:"open"});},0);}
S.prototype.e=function(n,ev){ev.target=this;if(this["on"+n])this["on"+n](ev);(this.h[n]||[]).forEach(function(f){f(ev);});};
S.prototype.addEventListener=function(n,f){(this.h[n]=this.h[n]||[]).push(f);};
S.prototype.removeEventListener=function(n,f){this.h[n]=(this.h[n]||[]).filter(function(x){return x!==f;});};
S.prototype.send=function(m){this.q.push(m);if(this.q.length===1)this.p();};
S.prototype.p=function(){var t=this,x=new XMLHttpRequest();x.open("POST",t.to);x.setRequestHeader("Content-Type","text/plain");
x.onload=function(){t.q.shift();if(t.q.length)t.p();if(t.readyState!==1)return;x.status===200?t.e("message",{type:"message",data:x.responseText}):t.e("error",{type:"error"});};
x.onerror=function(){t.q=[];t.e("error",{type:"error"});};x.send(t.q[0]);};
S.prototype.close=function(){if(this.readyState===3)return;this.readyState=3;var t=this;setTimeout(function(){t.e("close",{type:"close",code:1000,reason:"",wasClean:true});},0);};
function W(u,p){return /\/nolimit\/\w+\/ws/.test(String(u))?new S(String(u)):(p===undefined?new R(u):new R(u,p));}
W.CONNECTING=S.CONNECTING=0;W.OPEN=S.OPEN=1;W.CLOSING=S.CLOSING=2;W.CLOSED=S.CLOSED=3;W.prototype=R.prototype;window.WebSocket=W;})();

JS;

    /**
     * @param  string  $html  the launch page
     * @param  list<string>  $features  bought features' names (their pictures)
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null, array $features = []): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        if (! preg_match('#location\.search2\s*=\s*\'\?game=([\w-]+)&title=([^&]*)&#', $html, $m)) {
            throw new RuntimeException('Not a Nolimit City launch page');
        }
        $game = $m[1];
        $title = trim(rawurldecode($m[2]));

        // 1. nolimit.js, the loading screen, the timers
        $common = $this->fetch(self::HOST, ['commonStatic/nl-latest.min.js', 'commonStatic/messages/messages.json', 'commonStatic/timeframer.html', 'commonStatic/timeframer-worker.js'], $outDir, true, 'nl/');
        File::put("{$outDir}/nl/commonStatic/nl-latest.min.js", self::patched($common['commonStatic/nl-latest.min.js'], [
            'LOADER_URL = "/nl/loader/loader.php?' => 'LOADER_URL = "{CDN}/nl/loader/loader.html?',
            'var r = [e.staticRoot, e.game]' => 'var r = [window.baseSTATIC + e.staticRoot, e.game]',
        ]));
        $loader = '1.2.431';
        $this->fetch(self::HOST, ["commonStatic/{$loader}/loader.js", "commonStatic/{$loader}/loader.css", "commonStatic/{$loader}/loader.png"], $outDir, true, 'nl/');
        File::ensureDirectoryExists("{$outDir}/nl/loader");
        File::put("{$outDir}/nl/loader/loader.html", str_replace('{V}', $loader, <<<'HTML'
            <!DOCTYPE html>
            <html data-device="desktop">
            <head>
                <base href="../commonStatic/">
                <meta charset="UTF-8">
                <title>Nolimit Game Loader</title>
                <link rel="stylesheet" href="{V}/loader.css">
            </head>
            <body>
            <div id="container">
                <img id="logo" src="{V}/loader.png">
                <div id="progress"></div>
                <img id="operator">
            </div>
            <div id="containermessage">
                <div id="information">
                    <div class="box" id="message-info">
                    </div>
                </div>
            </div>
            <script src="{V}/loader.js"></script>
            </body>
            </html>
            HTML));

        // 2. the client
        $info = (array) json_decode($this->fetch(self::HOST, ["games/{$game}/info.json"], $outDir, true, 'nl/')["games/{$game}/info.json"], true);
        // (theirs reports every session to their Google Analytics)
        File::put("{$outDir}/nl/games/{$game}/analytics.html", '<!DOCTYPE html><title></title>');
        $at = "games/{$game}/{$info['version']}/";
        $base = self::HOST.$at;
        $to = "nl/{$at}";
        $this->fonts = [];
        $js = $this->fetch($base, ['game.js'], $outDir, true, $to)['game.js'];
        $ours = (string) preg_replace('#(["\'])(/nl/commonStatic/[\w./-]+)\1#', '(window.nolimit.options.cdn+"$2")', $js);
        // (nginx takes *.php for a script of ours)
        $ours = (string) preg_replace('#(["\'])(?:/nl)?/socket\.php\1#', '"/socket"', $ours, -1, $sockets);
        if ($sockets === 0) {
            throw new RuntimeException("{$game}: no socket.php in the client");
        }

        // 3. the files it names, and those they name
        [$sure, $maybe] = $this->named($js, $features);
        $this->follow($this->fetch($base, $sure, $outDir, false, $to), $base, $outDir, $to);
        $missing = $this->missing;
        $this->follow($this->fetch($base, $maybe, $outDir, false, $to), $base, $outDir, $to);
        $this->missing = $missing;   // not a loss: a name looked for in every folder
        File::put("{$outDir}/{$to}game.js", self::SOCKET.$this->fonts($ours, $outDir));
        if (preg_grep('#/resources/sheets/.+\.(png|webp|jpe?g)$#', array_keys($this->written)) === []) {
            throw new RuntimeException("{$game}: no sprite sheets found in the client");
        }

        // 4. the launch page
        $page = (string) preg_replace('#<script>\(function\(\)\{function c\(\).*?</script>(<script></script>)?#s', '', $html);
        $page = (string) preg_replace('#window\.(LOADERURL|baseCDN)\s*=\s*[\'"][^\'"]*[\'"];\s*#', '', $page);
        $page = (string) preg_replace(['#(window\.COMMONSTATIC\s*=\s*)[\'"][^\'"]*[\'"]#', '#(window\.baseSTATIC\s*=\s*)[\'"][^\'"]*[\'"]#', '#(window\.SESSION\s*=\s*)[\'"][^\'"]*[\'"]#',
            '#<script src="[^"]*nl-latest\.min\.js"#', '#staticRoot=nl/games/\'#'],
            ["$1'{{NL_ROOT}}nl/commonStatic/'", "$1'{{NL_ROOT}}'", "$1'{{NL_SESSION}}'", '<script src="{{NL_ROOT}}nl/commonStatic/nl-latest.min.js"', "staticRoot=nl/games&cdn={{NL_CDN}}&serverHost={{NL_HOST}}'"], $page);
        if (preg_match('#joker-entry|betboy|__CF\$cv#i', $page) || substr_count($page, '{{NL_') !== 6) {
            throw new RuntimeException("{$game}: an unfamiliar launch page");
        }
        File::put("{$outDir}/index.html", $page);
        $this->assertAnswered();

        return ['game' => $game, 'title' => $title !== '' ? $title : $game] + $this->summary();
    }

    /**
     * The files game.js names: under the folder their name tells, and those to be
     * looked for.
     *
     * @param  list<string>  $features
     * @return array{0: list<string>, 1: list<string>}
     */
    private function named(string $js, array $features): array
    {
        $scope = str_contains($js, '@nolimitcity/slot-keypad') ? 'node_modules/@nolimitcity/' : 'node_modules/@nolimit/';
        $sure = ['nolimit/config.json', 'nolimit/css/blankslot.css', 'nolimit/translations/en.json', 'nolimit/screens/rules.mustache', 'nolimit/screens/paytable.mustache',
            'resources/sounds/audio.json', "{$scope}slot-translations/resources/translations/en.json"];
        $maybe = ["{$scope}game-api/resources/translations/en.json", "{$scope}promo-panel/resources/default/intro/NolimitBonusAnimation.json"];

        preg_match_all('#["\'`]/?((?:nolimit|resources|node_modules/@[\w-]+/[\w-]+/resources)/(?:[\w@.-]+/)*)["\'`]#', $js, $f);
        // (translations, and the roots of the packages and the game, are asked for by whole paths)
        $folders = preg_grep('#/translations/$|^nolimit/(bonus/|promo-panel/action-spins/)?$|resources/(default/)?$#', array_unique([...$f[1], ...array_map(fn (string $d) => $scope.$d, self::FOLDERS), 'resources/images/', 'nolimit/screens/images/']), PREG_GREP_INVERT) ?: [];
        preg_match_all('#["\'`(](?:\.\./|/)?((?:[\w@.+-]+/)*[\w@.+-]+\.'.self::FILE.')["\'`)]#', $js, $n);
        preg_match_all('#["\']/?(\w[\w@.+,/ -]*\.'.self::FILE.')["\']#', $js, $odd);   // "syms_8,5.json", "veteran typewriter.ttf"
        $odd = array_filter($odd[1], fn (string $f) => strpbrk($f, ' ,') !== false && ! str_contains($f, '//'));
        foreach (array_unique([...$n[1], ...$odd]) as $name) {
            if (preg_match('#^(nolimit|resources|node_modules)/#', $name)) {
                $sure[] = $name;
            } elseif (preg_match('#^(sheets|spine|spines|fonts|sounds|images|videos?)/#i', $name)) {
                $sure[] = "resources/{$name}";
            } elseif (preg_match('#\.(png|jpe?g|gif|svg|webp|woff2?|ttf|TTF)$#', $name, $ext) && ! str_starts_with($name, '.')) {
                foreach ($folders as $d) {
                    if (str_contains($d, '/fonts/') !== in_array($ext[1], ['woff', 'woff2', 'ttf', 'TTF'], true) || (str_contains($name, '/') && ! str_contains($d, 'node_modules'))) {
                        continue;
                    }
                    $maybe[] = $d.$name;
                    if (str_ends_with($d, 'slot-keypad/resources/default/icons/')) {
                        $maybe[] = "{$d}keypad_icons/{$name}";
                    }
                }
            }
        }
        // the keypad's icons (some in a folder of theirs) and guides, by the constants they are named with
        preg_match_all('#"((?:\w+/)+)"\s*\+\s*\w+\.([A-Z][A-Z_\d]+)\b|make(Img|Guide)Url\(\s*\w+\.([A-Z][A-Z_\d]+)#', $js, $icons, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($icons as [, $folder, $inFolder, $kind, $plain]) {
            preg_match_all('#\.'.($inFolder ?? $plain).'\s*=\s*"([\w.-]+)"#', $js, $names);
            foreach (array_unique($names[1]) as $name) {
                $at = "{$scope}slot-keypad/resources/default/".($kind === 'Guide' ? 'gui_guide_images/' : 'icons/'.$folder).$name;
                array_push($maybe, ...(str_contains($name, '.') ? [$at] : ["{$at}@2x.png", "{$at}.png"]));
            }
        }
        if (str_contains($js, '"GAME_LOGO.png"')) {
            $maybe[] = 'nolimit/promo-panel/action-spins/GAME_LOGO.png';
        }
        $sure = [...$sure, ...self::pages($js)];
        // the paytable's symbols, by their codes
        preg_match_all('#gamePath\}+((?:screens/images|game-history)/symbols/)\$\{\w+\}([\w-]*\.png)#', $js, $t, PREG_SET_ORDER);
        foreach ($t as [, $folder, $rest]) {
            foreach (['H', 'M', 'L'] as $c) {
                array_push($maybe, ...array_map(fn (int $i) => "nolimit/{$folder}{$c}{$i}{$rest}", range(1, 9)));
            }
        }
        foreach (['NORMAL', 'Collect', 'Gamble', ...$features] as $feature) {
            foreach (['nolimit/promo-panel/', 'nolimit/bonus/', 'nolimit/promo-panel/action-spins/'] as $d) {
                $maybe = [...$maybe, "{$d}{$feature}.png", "{$d}{$feature}@2x.png"];
            }
        }
        foreach ($sure as $name) {   // the sheets' smaller sizes: phones, and a quick start
            if (preg_match('#^(.*/sheets/.+)\.json$#', $name, $s)) {
                $maybe = [...$maybe, "{$s[1]}@0.5x.json", "{$s[1]}@0.25x.json"];
            }
        }

        return [array_values(array_unique($sure)), array_values(array_unique($maybe))];
    }

    /**
     * The pictures of the rules and the paytable: `{{gamePath}}` is nolimit/, a
     * second variable after it (imagePath, skinPath) screens/images/.
     *
     * @return list<string>
     */
    private static function pages(string $html): array
    {
        preg_match_all('#\{\{\{?gamePath\}?\}\}(\{\{\{?\w+\}?\}\})?((?:\.\./)?[\w@./ ,-]+\.'.self::FILE.')#', $html, $t, PREG_SET_ORDER);

        return array_map(fn (array $m) => self::normalize('nolimit/'.($m[1] !== '' ? 'screens/images/' : '').$m[2]), $t);
    }

    /** @param array<string, string> $bodies fetched files, by path in the version's folder */
    private function follow(array $bodies, string $base, string $outDir, string $to): void
    {
        for ($depth = 0; $depth < 3 && $bodies !== []; $depth++) {
            $next = [];
            foreach ($bodies as $rel => $body) {
                $dir = dirname($rel).'/';
                if (str_ends_with($rel, 'sounds/audio.json')) {
                    preg_match_all('#"([\w@.-]+\.(?:mp4|webm|mp3|m4a|ogg))"#', $body, $r);
                    $next = [...$next, ...array_map(fn (string $f) => $dir.$f, $r[1])];
                } elseif (str_ends_with($rel, '.json')) {
                    preg_match_all('#"image"\s*:\s*"([^"]+\.(?:png|webp|jpe?g))"#', $body, $r);
                    $next = [...$next, ...array_map(fn (string $f) => self::normalize($dir.$f), $r[1])];
                } elseif (str_ends_with($rel, '.fnt')) {
                    preg_match_all('#file=(["\']?)([^"\'>]+?\.png)\1#', $body, $r);
                    $next = [...$next, ...array_map(fn (string $f) => self::normalize($dir.$f), $r[2])];
                } elseif (str_ends_with($rel, '.mustache')) {
                    $next = [...$next, ...self::pages($body)];
                } elseif (str_ends_with($rel, '.css')) {
                    $next = [...$next, ...self::cssUrls($body, $rel)];
                    $css = (string) preg_replace_callback(self::FONTS, function (array $m) {
                        $this->fonts[] = $m[1];

                        return '';
                    }, $body);
                    if ($css !== $body) {
                        File::put("{$outDir}/{$to}{$rel}", $css);
                    }
                }
            }
            $bodies = $this->fetch($base, array_values(array_unique($next)), $outDir, false, $to);
        }
    }

    /**
     * The script with the Google fonts it (or a stylesheet of its) imports ours:
     * nl/fonts/fonts.css, which it links to first.
     */
    private function fonts(string $js, string $outDir): string
    {
        $js = (string) preg_replace_callback(self::FONTS, function (array $m) {
            $this->fonts[] = $m[1];

            return '';
        }, $js);
        $all = '';
        foreach (array_unique($this->fonts) as $url) {
            $css = Http::withUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')->timeout(60)->retry(3, 1000)->get(html_entity_decode($url))->throw()->body();
            preg_match_all('#url\((https://fonts\.gstatic\.com/([^)]+))\)#', $css, $f);
            $this->fetch('https://fonts.gstatic.com/', $f[2], $outDir, true, 'nl/fonts/');
            $all .= str_replace('https://fonts.gstatic.com/', '', $css);
        }
        if ($all === '') {
            return $js;
        }
        File::put("{$outDir}/nl/fonts/fonts.css", $all);

        return "(function(l){l.rel='stylesheet';l.href=window.nolimit.options.cdn+'/nl/fonts/fonts.css';document.head.appendChild(l)})(document.createElement('link'));\n".$js;
    }

    /** @param array<string, string> $changes */
    private static function patched(string $js, array $changes): string
    {
        foreach ($changes as $from => $to) {
            $pattern = '#'.preg_replace('#\\\\? +#', '\s*', preg_quote($from, '#')).'#';
            $js = (string) preg_replace_callback($pattern, fn () => $to, $js, -1, $n);
            if ($n === 0) {
                throw new RuntimeException("nolimit.js is not the one known: no `{$from}`");
            }
        }

        return $js;
    }
}
