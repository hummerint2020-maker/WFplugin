<?php
namespace WorkforceOne\Ai;

if (!defined('ABSPATH')) exit;

use WorkforceOne\Requests\HubReport;

/**
 * AI on reports, requests (3.31.175, docs/tasks/ai-reports-2.md §3): how the request kinds the questions use map to the Requests
 * Hub's types and statuses, and to the approval workflows, so the counts are the Hub's own. Time and attendance requests only
 * (owner, 2026-12-01); a leave cancellation is its own kind (Q2); a request with no approval path is never overdue (Q1).
 *
 * Pure: no WordPress calls.
 */
final class RequestFacts
{
    /** Kind => the Hub's types (HubReport::TYPE_CODES). A schedule change is not in the Hub: it is counted from its own table. */
    public const HUB_TYPES = ['leave' => ['leave', 'legacy_vacation'], 'leave_cancellation' => ['leave_cancellation'], 'overtime' => ['overtime'],
        'early_leave' => ['early_leave'], 'correction' => ['correction'], 'shift_swap' => ['shift_swap']];

    /** The workflows whose waiting levels can be overdue (an early leave has none: never overdue). */
    public const WORKFLOWS = ['vacation', 'overtime', 'attendance_correction', 'shift_swap', 'schedule_change'];

    /** A schedule change request's status => the Hub's status names (design §3). */
    public const CHANGE_STATUS = ['pending' => 'waiting', 'approved' => 'approved', 'partial' => 'approved', 'rejected' => 'rejected',
        'withdrawn' => 'withdrawn', 'expired' => 'cancelled', 'closed' => 'cancelled'];

    /** The kind of a Hub type code, or '' for one the questions never count (HR letters, face resets, advances). */
    public static function kindOfType(int $code): string
    {
        foreach (self::HUB_TYPES as $kind => $types) {
            foreach ($types as $t) if ((int) (HubReport::TYPE_CODES[$t] ?? -1) === $code) return $kind;
        }
        return '';
    }

    /** The Hub types of the kinds asked about ('' = every kind on). @param list<string> $on the kinds whose feature is on @return list<string> */
    public static function hubTypes(string $kind, array $on): array
    {
        $kinds = $kind !== '' ? [$kind] : $on;
        $out = [];
        foreach ($kinds as $k) foreach (self::HUB_TYPES[$k] ?? [] as $t) $out[] = $t;
        return array_values(array_unique($out));
    }

    /** The kind of a waiting approval level: by its workflow and the request's entity type. */
    public static function kindOfStep(string $workflow, string $entityType): string
    {
        switch ($workflow) {
            case 'vacation': return in_array($entityType, ['leave_cancellation', 'leave_round'], true) ? 'leave_cancellation' : 'leave';
            case 'overtime': return 'overtime';
            case 'attendance_correction': return 'correction';
            case 'shift_swap': return 'shift_swap';
            case 'schedule_change': return 'schedule_change';
        }
        return '';
    }

    /** An empty row of counts. @return array<string,int> */
    public static function zero(): array
    {
        return array_fill_keys(ReportQueries::REQUESTS, 0);
    }

    /** Adds $n of a Hub status code to a row of counts. @param array<string,int> $row @return array<string,int> */
    public static function add(array $row, int $statusCode, int $n): array
    {
        $name = HubReport::STATUSES[$statusCode] ?? '';
        if ($name === '' || $n <= 0) return $row;
        $row[$name] = ($row[$name] ?? 0) + $n;
        $row['all'] = ($row['all'] ?? 0) + $n;
        return $row;
    }

    /** Adds one schedule change request of a stored status. @param array<string,int> $row @return array<string,int> */
    public static function addChange(array $row, string $status, int $n = 1): array
    {
        $name = self::CHANGE_STATUS[$status] ?? '';
        if ($name === '' || $n <= 0) return $row;
        $row[$name] = ($row[$name] ?? 0) + $n;
        $row['all'] = ($row['all'] ?? 0) + $n;
        return $row;
    }

    /** Overdue: waiting at least the step's hours (as My approvals). A level with no start is never overdue. */
    public static function overdue(?float $hours, int $limit): bool
    {
        return $hours !== null && $limit > 0 && $hours >= $limit;
    }
}
