<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class PlayerMatchChat extends Migration
{
    public function up()
    {
        if (! $this->db->fieldExists('last_seen_at', 'player_accounts')) {
            $this->forge->addColumn('player_accounts', [
                'last_seen_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'session_version'],
            ]);
        }

        if (! $this->db->tableExists('player_match_messages')) {
            $this->forge->addField([
                'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
                'match_id' => ['type' => 'INT', 'unsigned' => true],
                'sender_type' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'player'],
                'sender_player_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'sender_admin_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'message' => ['type' => 'TEXT'],
                'created_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['match_id', 'created_at']);
            $this->forge->createTable('player_match_messages', true);
        }
    }

    public function down()
    {
        $this->forge->dropTable('player_match_messages', true);
        if ($this->db->fieldExists('last_seen_at', 'player_accounts')) $this->forge->dropColumn('player_accounts', 'last_seen_at');
    }
}
