<?php
namespace WorkforceOne\Settings;

if (!defined('ABSPATH')) exit;

use WorkforceOne\Leave\LeaveFileRules;

/**
 * Leave attachments settings (3.31.174, docs/tasks/leave-attachments.md; option ews_leave_files). Which leave types take files
 * (none / optional / required, set on the Leaves page) and how many months after a leave's last day its files are deleted
 * (owner: 12 by default). A type that is not listed takes none. Keys at their defaults are not stored.
 * Pure: no WordPress calls.
 */
final class LeaveFileSettings
{
    public const MONTHS = [3, 6, 12, 24, 36];
    public const DEFAULT_MONTHS = 12;

    /** @param mixed $saved @return array{types:array<int,string>,months:int} */
    public static function config($saved): array
    {
        $s = is_array($saved) ? $saved : [];
        $types = [];
        foreach ((array) ($s['types'] ?? []) as $id => $rule) {
            if ((int) $id > 0 && in_array($rule, [LeaveFileRules::OPTIONAL, LeaveFileRules::REQUIRED], true)) $types[(int) $id] = (string) $rule;
        }
        $months = isset($s['months']) && in_array((int) $s['months'], self::MONTHS, true) ? (int) $s['months'] : self::DEFAULT_MONTHS;
        return ['types' => $types, 'months' => $months];
    }

    /** @param array{types:array<int,string>,months:int} $c */
    public static function rule(array $c, int $typeId): string
    {
        return $c['types'][$typeId] ?? LeaveFileRules::NONE;
    }

    /** What to store for $c (null: nothing differs from the defaults). @param array{types:array<int,string>,months:int} $c @return array<string,mixed>|null */
    public static function stored(array $c): ?array
    {
        $out = [];
        if ($c['types']) { ksort($c['types']); $out['types'] = $c['types']; }
        if ($c['months'] !== self::DEFAULT_MONTHS) $out['months'] = $c['months'];
        return $out ?: null;
    }

    /** $c with one type's rule changed. @param array{types:array<int,string>,months:int} $c @return array{types:array<int,string>,months:int} */
    public static function withType(array $c, int $typeId, string $rule): array
    {
        if ($rule === LeaveFileRules::OPTIONAL || $rule === LeaveFileRules::REQUIRED) $c['types'][$typeId] = $rule;
        else unset($c['types'][$typeId]);
        return $c;
    }

    /** The months chosen on Feature Configuration, or null when not one of the choices. */
    public static function monthsFromPost(string $raw): ?int
    {
        $raw = trim($raw);
        return ctype_digit($raw) && in_array((int) $raw, self::MONTHS, true) ? (int) $raw : null;
    }
}
