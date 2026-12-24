<?php

namespace App\Services\GamePlay\Betsoft;

use App\Services\GamePlay\Kkm\StaticMirror;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Mirrors a Betsoft slot off Betboy's static host. Bundle:
 *
 *   index.html                    our page: the client in a frame, {{BS_CLIENT}}
 *   bs/<game>/index.html          the client's page; its server (SERVLET_URL) comes in its query
 *   bs/<game>/_current_version/   the game, bs/common/html5/…: what the games share, bs/js/util.js
 *
 * The newer games list their files in descriptors (`network_assets`: pictures in
 * two sizes, sounds in three formats); their JSON (xmls/) and translations are
 * named in the client's code. The older ones compose picture names from a folder
 * and a name, both in the code: every such pair is tried, and the numbered ones
 * ({@see NUMBERED}) are listed here.
 */
class BetsoftMirror extends StaticMirror
{
    private const array SIZES = [960, 1280];

    private const string SHARED = 'bs/common/html5/crossgame_shared_storage/';

    /** The older games' numbered pictures, under resources/: {a-b} is a range. */
    private const array NUMBERED = [
        'enchanted' => ['imgs/uis/custom/lines/line_{0-29}.png', 'imgs/uis/custom/reels/icons/icon_{0-12}.jpg', 'imgs/uis/custom/bonus/mainbonus/fairy/attacking/{0-6}.png',
            'imgs/uis/custom/bonus/mainbonus/ogre/left/starting/{0-6}.png', 'imgs/uis/custom/bonus/mainbonus/ogre/left/running/{0-6}.png', 'imgs/uis/custom/bonus/mainbonus/ogre/left/stopping/{0-6}.png',
            'imgs/uis/custom/bonus/mainbonus/ogre/right/starting/{0-6}.png', 'imgs/uis/custom/bonus/mainbonus/ogre/right/running/{0-6}.png', 'imgs/uis/custom/bonus/mainbonus/ogre/right/stopping/{0-6}.png',
            'imgs/uis/custom/bonus/mainbonus/ogre/suffering/final/{0-1}.png', 'imgs/uis/custom/bonus/mainbonus/ogre/suffering/non_final/{0-7}.png',
            'imgs/uis/custom/bonus/crazyhat/tornado_{0-1}.png',
            'imgs/uis/custom/bonus/mainbonus/fairy/idle/idle_{0-3}.png',
            'imgs/uis/custom/bonus/mainbonus/fairy/turning/left_{0-6}.png',
            'imgs/uis/custom/bonus/mainbonus/fairy/turning/right_{0-6}.png',
            'imgs/uis/custom/freespins_spinner/fairy_idle/idle_{0-3}.png'],
        'magic_shoppe' => ['imgs/uis/custom/reels/icons/icon_{0-13}.png', 'imgs/uis/custom/reels/icons/motion_blur/icon_{0-13}.png', 'imgs/uis/custom/reels/icons/blackout/icon_{0-13}.png',
            'imgs/uis/custom/reels/icons/highlighting/icon_{0-13}.png', 'imgs/uis/custom/reels/icons/magic_gloves/gloves_animation/{0-17}.png', 'imgs/uis/infobar/icons/icon_{0-10}.png',
            'imgs/uis/custom/bonus/freespins/moon_fx/{0-99}.jpg', 'imgs/uis/custom/common_features/sun_fx/{0-99}.jpg', 'translations/en/infobar/icons/icon_{0-13}.png',
            'translations/en/icons/wild/letter{0-3}.png', 'translations/en/icons/highlighted/wild/letter{0-3}.jpg', 'translations/en/icons/blackout/wild/letter{0-3}.png',
            'translations/en/icons/highlighted/ringed_icon_base.jpg', 'translations/en/icons/blackout/ringed_icon_base.png', 'translations/en/icons/ring.png',
            'translations/en/caption/caption_glow_off.png', 'translations/en/caption/caption_glow_on.png', 'translations/en/caption/caption_glow.jpg', 'images/backgrounds/753/bg.jpg', 'images/backgrounds/753/logo.png',
            'imgs/uis/custom/bonus/doubleup/du_collect_button.png',
            'imgs/uis/custom/bonus/doubleup/du_collect_button_cover.png',
            'imgs/uis/custom/bonus/doubleup/du_h_button.png',
            'imgs/uis/custom/bonus/doubleup/du_t_button.png',
            'imgs/uis/custom/bonus/freespins/triggering/triggering_panel_highlight.png',
            'imgs/uis/custom/bonus/freespins/sun_box/{0-33}.png',
            'imgs/uis/custom/bonus/freespins/sun_box_glow.jpg',
            'imgs/uis/custom/bonus/freespins/indicator_panel_sun.png',
            'imgs/uis/custom/bonus/freespins/effects/exit_smoke_sun.jpg',
            'imgs/uis/custom/bonus/freespins/effects/exit_sparks_sun.jpg',
            'imgs/uis/custom/bonus/freespins/effects/spinner_still_sun.jpg',
            'imgs/uis/custom/bonus/freespins/triggering/triggering_panel_sun.png',
            'imgs/uis/custom/bonus/freespins/triggering/triggering_panel_burst_sun.jpg',
            'imgs/uis/custom/bonus/freespins/triggering/triggering_panel_spinner_sun.jpg',
            'imgs/uis/custom/bonus/freespins/moon_box/{0-33}.png',
            'imgs/uis/custom/bonus/freespins/moon_box_glow.jpg',
            'imgs/uis/custom/bonus/freespins/indicator_panel_moon.png',
            'imgs/uis/custom/bonus/freespins/effects/exit_smoke_moon.jpg',
            'imgs/uis/custom/bonus/freespins/effects/exit_sparks_moon.jpg',
            'imgs/uis/custom/bonus/freespins/effects/spinner_still_moon.jpg',
            'imgs/uis/custom/bonus/freespins/triggering/triggering_panel_moon.png',
            'imgs/uis/custom/bonus/freespins/triggering/triggering_panel_burst_moon.jpg',
            'imgs/uis/custom/bonus/freespins/triggering/triggering_panel_spinner_moon.jpg'],
        'gold_diggers' => ['imgs/uis/custom/lines/line_{0-29}.png', 'imgs/uis/custom/reels/icons/icon_{0-10}.png', 'imgs/uis/custom/reels/icons/motion_blur/icon_{0-10}.png',
            'imgs/uis/custom/bonus/clickme/dig_in/frame_{0-17}.png',
            'imgs/uis/custom/bonus/clickme/pop_out/frame_{0-12}.png',
            'imgs/uis/custom/bonus/mainbonus/wall_parts/part_{0-5}.png',
            'imgs/uis/custom/cascade/dynamite/frame_{0-13}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/triggering/frame_{0-12}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/spectator/turn_right/frame_{0-5}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/spectator/applausing/frame_{0-7}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/spectator/collect/frame_{0-11}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/miners/turn_right/frame_{0-3}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/miners/turn_left/frame_{0-3}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/miners/turn_to_wall/frame_{0-3}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/miners/turn_to_default/frame_{0-2}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/miners/mining/frame_{0-5}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/miners/mining_success/frame_{0-6}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/miners/collecting/frame_{0-12}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/miners/move_right/frame_{0-4}.png',
            'imgs/uis/custom/bonus/mainbonus/animations/miners/move_left/frame_{0-4}.png'],
    ];

    /** The older engine's own pictures, under the shared resources/imgs/uis/: none of its files lists them. */
    private const array ENGINE = [
        'bg_notifications/bg_notification_cover.png', 'controls/buttons/common_buttons.png', 'controls/buttons/doubleup/doubleup_button_base.png', 'controls/buttons/go_home_button.png',
        'controls/buttons/quick_actions/button_assets.png', 'controls/components/checkbox/default_checkbox.png',
        'controls/components/checkbox/quick_actions/checkbox_assets.png', 'controls/components/checkbox/quick_actions_checkbox.png',
        'controls/components/selector/default_selector.png', 'controls/components/tap_to_set/default_tap_to_set.png', 'custom/bg/main_overlay/main_overlay_bg.png',
        'custom/preloading/preloading_caption_background.png', 'custom/preloading/preloading_pb.png',
        'custom/preloading/preloading_pb_bg.png', 'custom/settings_screen/settings_pages_assets.png', 'dialogs/dialog_checkbox_bg.png',
        'dialogs/dialog_selector_new.png', 'dialogs/dialog_selector_next_button_disabled.png', 'dialogs/dialog_selector_next_button_enabled.png',
        'dialogs/dialog_selector_prev_button_disabled.png', 'dialogs/dialog_selector_prev_button_enabled.png', 'dialogs/dialogs_assets.png',
        'dialogs/refresh_button_caption.png', 'dialogs/tap_to_set_backspace_button.png', 'dialogs/tap_to_set_del_button.png',
        'dialogs/tap_to_set_input_value_bg.png', 'dialogs/tap_to_set_symbol_button.png', 'indicators/indicators_bg.png',
        'indicators/non_credits_mode_main_overlay_indicators_bg.png',
    ];

    /** @return array{game: string, files: int, fetched: int, missing: list<string>} */
    public function mirror(string $page, string $outDir, ?callable $progress = null): array
    {
        if (! preg_match('#src=[\'"]?(https://[\w.-]+/)bs/(\w+)/index\.html\?GAMESERVERURL=#', $page, $m)) {
            throw new RuntimeException('Not a Betsoft launch page.');
        }
        [, $host, $game] = $m;
        $this->reset($outDir, $progress);
        $root = "bs/{$game}/_current_version/";
        $html = $this->fetch($host, ["bs/{$game}/index.html"], $outDir, true)["bs/{$game}/index.html"];
        $js = $this->fetch($host, ['bs/js/util.js', "{$root}src/js/src.js"], $outDir, true)["{$root}src/js/src.js"];
        $shared = self::SHARED;
        $this->fetch($host, ["{$root}gl_content_version_id.txt", "{$root}gl_config.json", "{$shared}cgs_content_version_id.txt", "{$shared}x_config.json",
            // which sounds the browser plays: without a sample the client gives up
            self::SHARED.'resources/snds/formats_samples/audio_sample_vorbis.ogg', self::SHARED.'resources/snds/formats_samples/audio_sample_aaclc.mp4',
            // (the older games' own is without the u_)
            "{$shared}u_crossgame_shared_config_descriptor.xml", "{$shared}crossgame_shared_config_descriptor.xml", 'bs/common/html5/crossgame_shared_lu_storage/crossgame_shared_config_id.xml',
            "{$shared}resources/data/currencies_descriptor.json"], $outDir, true);

        $this->described($host, $game, $outDir);
        $this->named($host, $root, $js, $outDir);

        File::put("{$outDir}/bs/{$game}/index.html", self::patch($html));
        File::put("{$outDir}/index.html", self::page($page));
        $this->assertAnswered();

        return ['game' => $game] + $this->summary();
    }

    /** What the descriptors list. */
    private function described(string $host, string $game, string $dir): void
    {
        $root = "bs/{$game}/_current_version/";
        $rels = ["{$root}resources/snds/assets_descriptor_low.json", "{$root}resources/snds/assets_descriptor_medium.json"];
        foreach (self::SIZES as $w) {
            array_push($rels, "{$root}resources/imgs/u_uis/assets_descriptor_w{$w}.json", "{$root}resources/u_translations/en/assets_descriptor_w{$w}.json",
                self::SHARED."resources/imgs/u_rd_2_uis/assets_descriptor_w{$w}.json");
        }
        $files = [];
        foreach ($this->optional($host, $rels, $dir) as $json) {
            foreach ((array) (json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $json), true)['network_assets'] ?? []) as $a) {
                $files[] = strtr((string) $a['url'], ['ph_xs/' => self::SHARED, 'ph_s/' => $root]);
            }
        }
        if ($files === []) {
            throw new RuntimeException("{$game}: no descriptor of its files");
        }
        $this->fetch($host, $files, $dir, false);
    }

    /** What the client's code names. */
    private function named(string $host, string $root, string $js, string $dir): void
    {
        preg_match_all('#"([\w./-]{2,120}?)(?:\?output_type=\w+)?"#', $js, $m);
        $names = array_unique($m[1]);
        $folders = array_values(array_filter($names, fn (string $n) => preg_match('#^[a-z][\w./-]*/$#', $n) && ! str_contains($n, '//')));
        $try = [];
        foreach (["{$root}resources/translations/", "{$root}resources/u_translations/", self::SHARED.'resources/u_rd_2_translations/', self::SHARED.'resources/translations/'] as $t) {
            $try[] = "{$t}translations_support_descriptor.json";
            foreach (['', 'preloading/', ...array_filter($folders, fn (string $f) => ! preg_match('#^(resources|uis|uv_|ph_)#', $f))] as $f) {
                array_push($try, "{$t}en/{$f}translation_descriptor.xml", "{$t}en/{$f}logo_translation_descriptor.xml");
            }
        }
        foreach ($names as $n) {
            if (str_ends_with($n, '.ttf') && ! str_contains($n, '_unusual')) {
                $f = 'resources/fonts/'.basename($n);
                array_push($try, self::SHARED.$f, $root.$f);
            } elseif (str_ends_with($n, '.json') && ! str_contains($n, '/') && $n !== '.json') {
                $try[] = "{$root}resources/xmls/{$n}";
            }
        }
        $old = ! isset($this->written["{$root}resources/imgs/u_uis/assets_descriptor_w960.json"]);
        if ($old) {
            foreach (preg_grep('#\w\.(png|jpg)$#', $names) ?: [] as $n) {
                array_push($try, ...self::composed($n, $folders, "{$root}resources/"));
            }
            array_push($try, ...self::engine($names));
            foreach (self::NUMBERED[explode('/', $root)[1]] ?? [] as $pattern) {
                array_push($try, ...array_map(fn (string $f) => "{$root}resources/{$f}", self::expand($pattern)));
            }
        }
        $found = $this->optional($host, $try, $dir);
        // the translations name pictures too, and fonts
        $more = [];
        foreach ($found as $rel => $body) {
            if (str_ends_with($rel, 'translation_descriptor.xml')) {
                preg_match_all('#url="([^"?]+\.(?:png|jpg))#', $body, $u);
                preg_match_all('#\b[\w-]+\.(?:ttf|otf)\b#', $body, $t);
                array_push($more, ...array_map(fn (string $f) => self::SHARED.'resources/fonts/'.$f, array_unique($t[0])));
                $base = (string) preg_replace('#(/en/).*$#', '$1', $rel);
                foreach ($u[1] as $x) {
                    if (str_starts_with($x, '[root_resources_path]')) {
                        $more[] = "{$root}resources/".substr($x, 21);

                        continue;
                    }
                    $x = (string) preg_replace('#^.*?(?:translations/en/|\]/?)#', '', $x);
                    array_push($more, $base.$x, dirname($rel).'/'.$x);
                }
            }
        }
        $this->optional($host, $more, $dir);
    }

    /**
     * The older engine's shared files: the known ones, those of its other
     * screens (named in the code, in the same folders), and its fonts.
     *
     * @param  array<string>  $names
     * @return list<string>
     */
    private static function engine(array $names): array
    {
        $uis = self::SHARED.'resources/imgs/uis/';
        $all = array_map(fn (string $f) => $uis.$f, self::ENGINE);
        foreach ([960, 1067] as $w) {
            $all[] = "{$uis}custom/preloading/preloading_bg_{$w}.jpg";
        }
        $folders = array_unique(array_map(fn (string $f) => (string) preg_replace('#(quick_actions/)?[^/]+$#', '', $f), self::ENGINE));
        foreach (preg_grep('#^(quick_actions/)?\w+\.(png|jpg)$#', $names) ?: [] as $n) {
            array_push($all, ...array_map(fn (string $f) => $uis.$f.$n, array_values($folders)));
        }
        foreach (preg_grep('#^[\w-]+\.(otf|ttf|woff2?)$#', $names) ?: [] as $n) {
            $all[] = self::SHARED.'resources/fonts/'.$n;
        }

        return $all;
    }

    /** @param list<string> $folders @return list<string> where a picture named in the code may be */
    private static function composed(string $name, array $folders, string $root): array
    {
        if (str_starts_with($name, 'resources/')) {
            return [$root.substr($name, strlen('resources/'))];
        }
        if (str_starts_with($name, 'uis/')) {
            return ["{$root}imgs/{$name}"];
        }
        // what the shared engine names (its own controls' pictures) is in the games' standard places, above
        if (preg_match('#(button|checkbox|selector|tap_to_set|main_overlay|quick_actions|preloading|settings_pages|bg_notification|network_profile)#', $name)) {
            return [];
        }
        $at = [];
        foreach ($folders as $f) {
            if (str_starts_with($f, 'uis/custom/')) {
                $at[] = "{$root}imgs/{$f}{$name}";
            } elseif (! preg_match('#^(resources|uis|uv_|ph_|unj|promo|imgs|fonts|snds|txts|texts|xmls|tst2|translations|demo_|bot_|game_rules)#', $f)) {
                $at[] = "{$root}translations/en/{$f}{$name}";
            }
        }

        return $at;
    }

    /** `a_{0-2}.png` → a_0.png, a_1.png, a_2.png. @return list<string> */
    public static function expand(string $pattern): array
    {
        if (! preg_match('#^(.*?)\{(\d+)-(\d+)\}(.*)$#', $pattern, $m)) {
            return [$pattern];
        }

        return array_merge(...array_map(fn (int $i) => self::expand($m[1].$i.$m[4]), range((int) $m[2], (int) $m[3])));
    }

    /** Files that may not be there: a miss is nothing to report. @param list<string> $rels @return array<string, string> */
    private function optional(string $host, array $rels, string $dir): array
    {
        $before = $this->missing;
        $got = $this->fetch($host, $rels, $dir, false);
        $this->missing = $before;

        return $got;
    }

    /** The client's page: its server's URL is given whole. */
    private static function patch(string $html): string
    {
        $html = str_replace('"SERVLET_URL=https://"+v.GAMESERVERURL+"/bs/spin.php"', '"SERVLET_URL="+decodeURIComponent(v.SERVLET)', $html, $n);
        $html = str_replace('v.GAMESERVERURL', 'v.host', $html);
        if ($n !== 1) {
            throw new RuntimeException('The Betsoft client\'s page names its server differently.');
        }

        return $html;
    }

    private static function page(string $page): string
    {
        $page = (string) preg_replace('#src=[\'"]?https://[\w.-]+/bs/\w+/index\.html\?[^\s\'">]+[\'"]?#', 'src="{{BS_CLIENT}}"', $page, -1, $n);
        $page = (string) preg_replace('#<link rel="shortcut icon"[^>]*>|<meta name="google-site-verification"[^>]*>#', '', $page);
        if ($n !== 1 || preg_match('#joker-entry|betboy#i', $page)) {
            throw new RuntimeException('Betboy\'s launch page has changed.');
        }

        return $page;
    }
}
