<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * The text of a WhatsApp message (§13.4, §13.6). Never a notification's own text: a neutral line per kind, the person's first name
 * and, when the setting is on, the link. Short, and under the gateway's 1,600 characters with room for the Free plan's watermark.
 *
 * Pure: no WordPress calls.
 */
final class MessageText
{
    public const MAX = 1500;
    public const NOTIFY_MAX = 300;
    public const PREFIX = 'Workforce One ·';

    /** "Workforce One · Leave: Mona, a decision was made on your leave request. Open: https://…" */
    public static function compose(string $label, string $firstName, string $line, string $link, int $max = self::NOTIFY_MAX): string
    {
        $head = self::PREFIX . ' ' . ($label !== '' ? self::clip($label, 40) . ': ' : '');
        $body = ($firstName !== '' ? self::clip($firstName, 30) . '، ' : '') . $line;
        if (self::isLatin($firstName . $line)) $body = ($firstName !== '' ? self::clip($firstName, 30) . ', ' : '') . $line;
        $text = $head . $body;
        $link = trim($link);
        $room = $max - ($link !== '' ? self::len($link) + 1 : 0);
        $text = self::clip($text, max(40, $room));
        return $link !== '' ? $text . ' ' . $link : $text;
    }

    /** One of a few wordings, the same all day for one person (no identical bulk text, §13.6). @param list<string> $variants */
    public static function variant(array $variants, int $seed): string
    {
        return $variants ? $variants[abs($seed) % count($variants)] : '';
    }

    /** The text without the gateway's watermark line (to recognise our own sent message). */
    public static function stripWatermark(string $text): string
    {
        return rtrim((string) preg_replace('/\s*' . preg_quote(UmGateway::WATERMARK, '/') . '\s*$/u', '', $text));
    }

    /** The first word of a name. */
    public static function firstName(string $name): string
    {
        $name = trim($name);
        $parts = preg_split('/\s+/u', $name);
        return $parts && $parts[0] !== '' ? $parts[0] : '';
    }

    public static function clip(string $s, int $max): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        if (self::len($s) <= $max) return $s;
        return rtrim(self::sub($s, $max - 1)) . '…';
    }

    private static function isLatin(string $s): bool
    {
        return !preg_match('/[\x{0600}-\x{06FF}]/u', $s);
    }

    private static function len(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : (int) preg_match_all('/./us', $s);
    }

    private static function sub(string $s, int $n): string
    {
        if (function_exists('mb_substr')) return mb_substr($s, 0, $n, 'UTF-8');
        preg_match('/^.{0,' . $n . '}/us', $s, $m);
        return $m[0] ?? '';
    }
}
