<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/**
 * What a WhatsApp message to the company number asks for (W1: link, stop, help; W2: approve, reject). The whole message must be one
 * command; anything else is "other" and gets no answer. A pasted or forwarded copy of one of our own messages is "echo" and never a
 * command (§13.2). Approve and reject are bare words sent as a swipe-reply to an approval prompt (W2, owner 2026-12-06): which
 * request they decide comes from the message they answer, never from the text.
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
    public const APPROVE = 'approve';
    public const REJECT = 'reject';

    /** @return array{0:string,1:string,2:string} [kind, code, reason (a reject's text after the word)] */
    public static function parse(string $text): array
    {
        if (stripos($text, 'UnlimitedMessaging.app') !== false || strpos($text, 'Workforce One ·') !== false) return [self::ECHO, '', ''];
        $text = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $t = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (preg_match('/^(?:1|approve|approved|ok|okay|yes|موافق|موافقة|اوافق|أوافق|نعم|تمام)[.!]?$/iu', $t)) return [self::APPROVE, '', ''];
        // "No" and "لا" alone only: "لا مانع", "لا بأس" or "no problem" mean yes, and a reject cannot be undone (review W2, 1). A reason
        // follows "2" or "reject" after a space or a colon only ("2-3 days is fine" is not a reject).
        if (preg_match('/^(?:no|لا)[.!]?$/iu', $t)) return [self::REJECT, '', ''];
        if (preg_match('/^(?:2|reject|رفض|ارفض|أرفض)(?:(?:\s*[:،,]\s*|\s+)(.*))?$/isu', trim($text), $m)) {
            $reason = trim((string) ($m[1] ?? ''));
            if (function_exists('mb_substr')) $reason = mb_substr($reason, 0, 500, 'UTF-8');
            return [self::REJECT, '', $reason];
        }
        if (preg_match('/^(?:START|ابدأ|ابدا|إبدأ)\s+(\S{6})$/iu', $t, $m)) {
            $code = Codes::clean($m[1]);
            return $code === '' ? [self::OTHER, '', ''] : [self::START, $code, ''];
        }
        if (preg_match('/^(?:STOP|إيقاف|ايقاف|وقف)$/iu', $t)) return [self::STOP, '', ''];
        if (preg_match('/^(?:HELP|مساعدة|مساعده)$/iu', $t)) return [self::HELP, '', ''];
        return [self::OTHER, '', ''];
    }
}
