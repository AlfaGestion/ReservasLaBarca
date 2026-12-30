<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class PlayerMatchChatModeration extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('player_match_messages')) {
            return;
        }

        foreach ([
            'pinned_at' => ['type' => 'DATETIME', 'null' => true],
            'pinned_by_type' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'pinned_by_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
            'deleted_by_admin_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'deletion_reason' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
        ] as $name => $definition) {
            if (! $this->db->fieldExists($name, 'player_match_messages')) {
                $this->forge->addColumn('player_match_messages', [$name => $definition]);
            }
        }

        if (! $this->db->tableExists('player_match_chat_audit')) {
            $this->forge->addField([
                'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
                'match_id' => ['type' => 'INT', 'unsigned' => true],
                'message_id' => ['type' => 'BIGINT', 'unsigned' => true],
                'action' => ['type' => 'VARCHAR', 'constraint' => 30],
                'actor_type' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'admin'],
                'actor_player_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'admin_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'author_player_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'author_admin_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'message_snapshot' => ['type' => 'TEXT', 'null' => true],
                'reason' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
                'created_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['match_id', 'message_id']);
            $this->forge->addKey(['match_id', 'action', 'created_at']);
            $this->forge->createTable('player_match_chat_audit', true);
        }

        // El índice se agrega de forma tolerante porque algunas instalaciones
        // pueden haberlo creado durante una prueba anterior.
        try {
            $this->forge->addKey('pinned_at', false, false, 'idx_player_match_messages_pinned_at');
        } catch (\Throwable $e) {
            log_message('debug', 'No se pudo agregar el índice del chat fijado: ' . $e->getMessage());
        }
    }

    public function down()
    {
        if ($this->db->tableExists('player_match_chat_audit')) {
            $this->forge->dropTable('player_match_chat_audit', true);
        }

        foreach (['pinned_at', 'pinned_by_type', 'pinned_by_id', 'deleted_at', 'deleted_by_admin_id', 'deletion_reason'] as $column) {
            if ($this->db->fieldExists($column, 'player_match_messages')) {
                $this->forge->dropColumn('player_match_messages', $column);
            }
        }
    }
}
