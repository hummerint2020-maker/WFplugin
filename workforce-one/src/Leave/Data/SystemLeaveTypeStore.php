<?php
namespace WorkforceOne\Leave\Data;

if (!defined('ABSPATH')) exit;

/** The leave types the plugin makes for a feature (ews_leave_types.system_key, 3.31.237): found by their key, whatever the company calls them. */
interface SystemLeaveTypeStore
{
    /** The type of this key, or null. */
    public function find(string $key): ?object;

    /**
     * The type of this key, there and in use: switched on again when it was off, else made once: planned, fully paid, no yearly balance.
     * A type of the company's own with the same name is left alone: the new one takes $other.
     * @return array{ok:bool,id:int,name:string} id and name: of one just made, 0 and '' otherwise
     */
    public function ensure(string $key, string $name, string $other): array;
}
