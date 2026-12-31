<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class PlayerMatchChatThreads extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('player_match_messages') && ! $this->db->fieldExists('reply_to_message_id', 'player_match_messages')) {
            $this->forge->addColumn('player_match_messages', [
                'reply_to_message_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            ]);
        }

        if ($this->db->tableExists('player_match_messages')) {
            try {
                $indexes = $this->db->query("SHOW INDEX FROM player_match_messages WHERE Key_name = 'idx_player_match_messages_reply_to'");
                if ($indexes && $indexes->getNumRows() === 0) {
                    $this->db->query('ALTER TABLE player_match_messages ADD INDEX idx_player_match_messages_reply_to (reply_to_message_id)');
                }
            } catch (\Throwable $e) {
                log_message('debug', 'No se pudo agregar el índice de respuestas del chat: ' . $e->getMessage());
            }
        }

        if (! $this->db->tableExists('player_match_chat_reads')) {
            $this->forge->addField([
                'player_id' => ['type' => 'INT', 'unsigned' => true],
                'match_id' => ['type' => 'INT', 'unsigned' => true],
                'last_read_message_id' => ['type' => 'BIGINT', 'unsigned' => true, 'default' => 0],
                'last_read_at' => ['type' => 'DATETIME', 'null' => true],
                'created_at' => ['type' => 'DATETIME'],
                'updated_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey(['player_id', 'match_id'], true);
            $this->forge->addKey('match_id');
            $this->forge->createTable('player_match_chat_reads', true);
        }
    }

    public function down()
    {
        if ($this->db->tableExists('player_match_chat_reads')) {
            $this->forge->dropTable('player_match_chat_reads', true);
        }
        if ($this->db->fieldExists('reply_to_message_id', 'player_match_messages')) {
            $this->forge->dropColumn('player_match_messages', 'reply_to_message_id');
        }
    }
}
