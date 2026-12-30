<?php

namespace App\Support;

use App\Enums\TeamRole;

final class CloudPromotion
{
    public static function forRole(?string $role, bool $storagePage): ?string
    {
        if (config()->has('cloud')
            || ! in_array($role, [TeamRole::Owner->value, TeamRole::Admin->value], true)) {
            return null;
        }

        // The analytics period only covers selected payloads. Check the local
        // application volume instead, and never expose disk sizes or paths.
        if ($storagePage && function_exists('disk_total_space') && function_exists('disk_free_space')
            && self::lowSpace(@disk_total_space(storage_path()), @disk_free_space(storage_path()))) {
            return 'low-space';
        }

        return 'available';
    }

    public static function lowSpace(float|false $total, float|false $free): bool
    {
        return $total > 0 && $free !== false && $free >= 0 && $free <= $total * 0.15;
    }
}
