<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * What a WhatsApp message to the company number asks for (W1: link, stop, help). The whole message must be one command; anything
 * else is "other" and gets no answer. A pasted or forwarded copy of one of our own messages is "echo" and never a command (§13.2).
 *
 * Pure: no WordPress calls.
 */
final class ReplyParser
{
    public const START = 'start';
    public const STOP = 'stop';
    public const HELP = 'help';
    public const ECHO = 'echo';
    public const OTHER = 'other';

    /** @return array{0:string,1:string} [kind, code] */
    public static function parse(string $text): array
    {
        if (stripos($text, 'UnlimitedMessaging.app') !== false || strpos($text, 'Workforce One ·') !== false) return [self::ECHO, ''];
        $t = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (preg_match('/^(?:START|ابدأ|ابدا|إبدأ)\s+(\S{6})$/iu', $t, $m)) {
            $code = Codes::clean($m[1]);
            return $code === '' ? [self::OTHER, ''] : [self::START, $code];
        }
        if (preg_match('/^(?:STOP|إيقاف|ايقاف|وقف)$/iu', $t)) return [self::STOP, ''];
        if (preg_match('/^(?:HELP|مساعدة|مساعده)$/iu', $t)) return [self::HELP, ''];
        return [self::OTHER, ''];
    }
}
