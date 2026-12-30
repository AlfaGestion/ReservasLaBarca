<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class PlayerMatchChatModerationIndex extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('player_match_messages')) return;
        $indexes = $this->db->query("SHOW INDEX FROM player_match_messages WHERE Key_name = 'idx_player_match_messages_pinned_at'");
        if ($indexes && $indexes->getNumRows() === 0) {
            $this->db->query('ALTER TABLE player_match_messages ADD INDEX idx_player_match_messages_pinned_at (pinned_at)');
        }
    }

    public function down()
    {
        if (! $this->db->tableExists('player_match_messages')) return;
        try {
            $this->db->query('ALTER TABLE player_match_messages DROP INDEX idx_player_match_messages_pinned_at');
        } catch (\Throwable $e) {
            log_message('debug', 'No se pudo quitar el índice del chat fijado: ' . $e->getMessage());
        }
    }
}
