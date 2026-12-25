<?php

namespace Kpapy\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Inici de sessió original dels tokens renovats (php spark migrate -n Kpapy). Només s'omple amb
 * Config\Kpapy::$tokenMaxAge.
 */
class CreateTokenSessions extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'token_id'     => ['type' => 'INT', 'unsigned' => true],
            'signed_in_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('token_id');
        $this->forge->createTable('kpapy_token_sessions', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('kpapy_token_sessions', true);
    }
}
