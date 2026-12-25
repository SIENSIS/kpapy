<?php

declare(strict_types=1);

namespace Kpapy\Auth;

use Kpapy\Config\Kpapy as KpapyConfig;

/**
 * Comptes que poden fer servir l'API: ni bloquejats ni desactivats.
 */
final class Accounts
{
    /**
     * Config\Kpapy::$requireActiveUser = false accepta els comptes amb "active" = 0 (aplicacions
     * que no fan servir aquesta columna de Shield).
     */
    public static function canUseApi(object $user): bool
    {
        if (method_exists($user, 'isBanned') && $user->isBanned()) {
            return false;
        }

        $config = config('Kpapy');

        return ! ($config instanceof KpapyConfig ? $config : new KpapyConfig())->requireActiveUser
            || ! isset($user->active)
            || (bool) $user->active;
    }
}
