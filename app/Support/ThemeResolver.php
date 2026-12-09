<?php

namespace App\Support;

use App\Models\User;
use App\Services\AppSettingResolver;

final class ThemeResolver
{
    public static function tintaEnabledFor(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        $value = app(AppSettingResolver::class)->value('theme_tinta');
        if (! is_array($value)) {
            return false;
        }

        return $value['mode'] === 'all'
            || ($user->branch_id !== null
                && $value['mode'] === 'branches'
                && in_array($user->branch_id, $value['branch_ids'], true));
    }
}
