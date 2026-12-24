<?php

namespace App\Services\GamePlay\Nolimit;

/** What Nolimit City's clients scramble their messages with: RC4 under the key the server gave them, as hex. */
final class Rc4
{
    public static function encrypt(string $key, string $text): string
    {
        return bin2hex(self::apply($key, $text));
    }

    /** null: not a scrambled message */
    public static function decrypt(string $key, string $hex): ?string
    {
        return $hex !== '' && strlen($hex) % 2 === 0 && ctype_xdigit($hex) ? self::apply($key, (string) hex2bin($hex)) : null;
    }

    private static function apply(string $key, string $text): string
    {
        $s = range(0, 255);
        for ($i = $j = 0, $l = strlen($key); $i < 256; $i++) {
            $j = ($j + $s[$i] + ord($key[$i % $l])) % 256;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
        }
        $out = '';
        for ($i = $j = $n = 0, $l = strlen($text); $n < $l; $n++) {
            $i = ($i + 1) % 256;
            $j = ($j + $s[$i]) % 256;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
            $out .= chr(ord($text[$n]) ^ $s[($s[$i] + $s[$j]) % 256]);
        }

        return $out;
    }
}
