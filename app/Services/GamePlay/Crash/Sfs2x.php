<?php

namespace App\Services\GamePlay\Crash;

use RuntimeException;

/**
 * SmartFoxServer 2X's binary packets, as its JavaScript API (Aviator's
 * client) frames them over a WebSocket:
 *
 *   header byte  0x80 binary | 0x20 zlib | 0x08 4-byte length
 *   length       2 bytes (4 with 0x08)
 *   body         a serialized SFSObject
 *
 * Values decode to PHP: numbers, strings, bools, null; SFSArray → list,
 * SFSObject → array. Encoding maps PHP back: int → INT, float → DOUBLE,
 * string → UTF_STRING, bool, null, list → SFSArray, array → SFSObject;
 * {@see self::byte()}, short(), long(), obj() force a type.
 */
final class Sfs2x
{
    private const int NULL = 0;

    private const BOOL = 1;

    private const BYTE = 2;

    private const SHORT = 3;

    private const INT = 4;

    private const LONG = 5;

    private const FLOAT = 6;

    private const DOUBLE = 7;

    private const UTF = 8;

    private const BOOL_ARR = 9;

    private const BYTE_ARR = 10;

    private const SHORT_ARR = 11;

    private const INT_ARR = 12;

    private const LONG_ARR = 13;

    private const FLOAT_ARR = 14;

    private const DOUBLE_ARR = 15;

    private const UTF_ARR = 16;

    private const ARR = 17;

    private const OBJ = 18;

    private const TEXT = 20;

    // ---- typed values for encoding --------------------------------------

    public static function byte(int $v): array
    {
        return ['__sfs' => self::BYTE, 'v' => $v];
    }

    public static function short(int $v): array
    {
        return ['__sfs' => self::SHORT, 'v' => $v];
    }

    public static function long(int $v): array
    {
        return ['__sfs' => self::LONG, 'v' => $v];
    }

    /** an SFSObject even when empty */
    public static function obj(array $v = []): array
    {
        return ['__sfs' => self::OBJ, 'v' => $v];
    }

    // ---- packets ---------------------------------------------------------

    /** @return array<string, mixed> the packet's SFSObject */
    public static function decode(string $packet): array
    {
        if (strlen($packet) < 3) {
            throw new RuntimeException('SFS2X packet too short');
        }
        $h = ord($packet[0]);
        $i = 1;
        if ($h & 0x08) {
            $size = unpack('N', substr($packet, $i, 4))[1];
            $i += 4;
        } else {
            $size = unpack('n', substr($packet, $i, 2))[1];
            $i += 2;
        }
        $body = substr($packet, $i, $size);
        if ($h & 0x20) {
            $body = (string) @gzuncompress($body);
        }
        $pos = 0;
        $value = self::readValue($body, $pos);
        if (! is_array($value)) {
            throw new RuntimeException('SFS2X packet body is not an object');
        }

        return $value;
    }

    /** @param array<string, mixed> $object */
    public static function encode(array $object): string
    {
        $body = self::writeValue(self::obj($object));
        $len = strlen($body);

        return $len > 0xFFFF ? chr(0x88).pack('N', $len).$body : chr(0x80).pack('n', $len).$body;
    }

    /** A system controller reply ({c:0, a:<action>, p:{…}}). */
    public static function system(int $action, array $params): string
    {
        return self::encode(['c' => self::byte(0), 'a' => self::short($action), 'p' => self::obj($params)]);
    }

    /** An extension response: {c:1, a:13, p:{c:<cmd>, r:-1, p:{…}}}. */
    public static function extension(string $cmd, array $params): string
    {
        return self::encode(['c' => self::byte(1), 'a' => self::short(13),
            'p' => self::obj(['c' => $cmd, 'r' => -1, 'p' => self::obj($params)])]);
    }

    // ---- values ------------------------------------------------------------

    private static function readValue(string $b, int &$i): mixed
    {
        $t = ord($b[$i++]);

        return match ($t) {
            self::NULL => null,
            self::BOOL => ord($b[$i++]) === 1,
            self::BYTE => self::signed(ord($b[$i++]), 8),
            self::SHORT => self::signed(self::take($b, $i, 2, 'n'), 16),
            self::INT => self::signed(self::take($b, $i, 4, 'N'), 32),
            self::LONG => self::take($b, $i, 8, 'J'),
            self::FLOAT => self::take($b, $i, 4, 'G'),
            self::DOUBLE => self::take($b, $i, 8, 'E'),
            self::UTF => self::str($b, $i, self::take($b, $i, 2, 'n')),
            self::TEXT => self::str($b, $i, self::take($b, $i, 4, 'N')),
            self::ARR => self::readArray($b, $i),
            self::OBJ => self::readObject($b, $i),
            self::BYTE_ARR => self::str($b, $i, self::take($b, $i, 4, 'N')),
            self::BOOL_ARR, self::SHORT_ARR, self::INT_ARR, self::LONG_ARR, self::FLOAT_ARR, self::DOUBLE_ARR, self::UTF_ARR => self::readTyped($b, $i, $t),
            default => throw new RuntimeException("SFS2X type {$t} not supported"),
        };
    }

    private static function readObject(string $b, int &$i): array
    {
        $n = self::signed(self::take($b, $i, 2, 'n'), 16);
        $o = [];
        for ($k = 0; $k < $n; $k++) {
            $key = self::str($b, $i, self::take($b, $i, 2, 'n'));
            $o[$key] = self::readValue($b, $i);
        }

        return $o;
    }

    private static function readArray(string $b, int &$i): array
    {
        $n = self::signed(self::take($b, $i, 2, 'n'), 16);
        $a = [];
        for ($k = 0; $k < $n; $k++) {
            $a[] = self::readValue($b, $i);
        }

        return $a;
    }

    private static function readTyped(string $b, int &$i, int $t): array
    {
        $n = self::signed(self::take($b, $i, 2, 'n'), 16);
        $a = [];
        for ($k = 0; $k < $n; $k++) {
            $a[] = match ($t) {
                self::BOOL_ARR => ord($b[$i++]) === 1,
                self::SHORT_ARR => self::signed(self::take($b, $i, 2, 'n'), 16),
                self::INT_ARR => self::signed(self::take($b, $i, 4, 'N'), 32),
                self::LONG_ARR => self::take($b, $i, 8, 'J'),
                self::FLOAT_ARR => self::take($b, $i, 4, 'G'),
                self::DOUBLE_ARR => self::take($b, $i, 8, 'E'),
                default => self::str($b, $i, self::take($b, $i, 2, 'n')),
            };
        }

        return $a;
    }

    private static function writeValue(mixed $v): string
    {
        if (is_array($v) && isset($v['__sfs'])) {
            return match ($v['__sfs']) {
                self::BYTE => chr(self::BYTE).chr($v['v'] & 0xFF),
                self::SHORT => chr(self::SHORT).pack('n', $v['v'] & 0xFFFF),
                self::LONG => chr(self::LONG).pack('J', $v['v']),
                self::OBJ => self::writeObject((array) $v['v']),
            };
        }

        return match (true) {
            $v === null => chr(self::NULL),
            is_bool($v) => chr(self::BOOL).chr($v ? 1 : 0),
            is_int($v) => $v >= -2147483648 && $v <= 2147483647 ? chr(self::INT).pack('N', $v & 0xFFFFFFFF) : chr(self::LONG).pack('J', $v),
            is_float($v) => chr(self::DOUBLE).pack('E', $v),
            is_string($v) => strlen($v) > 0xFFFF ? chr(self::TEXT).pack('N', strlen($v)).$v : chr(self::UTF).pack('n', strlen($v)).$v,
            is_array($v) && array_is_list($v) => chr(self::ARR).pack('n', count($v)).implode('', array_map(self::writeValue(...), $v)),
            is_array($v) => self::writeObject($v),
            default => chr(self::UTF).pack('n', strlen((string) $v)).$v,
        };
    }

    private static function writeObject(array $o): string
    {
        $out = chr(self::OBJ).pack('n', count($o));
        foreach ($o as $k => $v) {
            $k = (string) $k;
            $out .= pack('n', strlen($k)).$k.self::writeValue($v);
        }

        return $out;
    }

    private static function take(string $b, int &$i, int $n, string $f): int|float
    {
        if ($i + $n > strlen($b)) {
            throw new RuntimeException('SFS2X packet truncated');
        }
        $v = unpack($f, substr($b, $i, $n))[1];
        $i += $n;

        return $v;
    }

    private static function str(string $b, int &$i, int $n): string
    {
        $s = substr($b, $i, $n);
        $i += $n;

        return $s;
    }

    private static function signed(int $v, int $bits): int
    {
        return $v >= (1 << ($bits - 1)) ? $v - (1 << $bits) : $v;
    }
}
