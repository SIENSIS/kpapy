<?php

declare(strict_types=1);

namespace Kpapy\Auth;

/**
 * Quan es va iniciar la sessió dels tokens renovats (taula kpapy_token_sessions, només amb
 * Config\Kpapy::$tokenMaxAge).
 */
class TokenSessions
{
    public const TABLE = 'kpapy_token_sessions';

    public function startedAt(int $tokenId): ?int
    {
        $row = db_connect()->table(self::TABLE)->where('token_id', $tokenId)->get()->getRowArray();

        return $row === null ? null : (int) strtotime((string) $row['signed_in_at']);
    }

    /**
     * El token nou continua la sessió de l'antic.
     */
    public function move(int $oldId, int $newId, int $startedAt): void
    {
        $table = db_connect()->table(self::TABLE);
        $table->where('token_id', $oldId)->delete();
        $table->insert(['token_id' => $newId, 'signed_in_at' => date('Y-m-d H:i:s', $startedAt)]);
    }
}
