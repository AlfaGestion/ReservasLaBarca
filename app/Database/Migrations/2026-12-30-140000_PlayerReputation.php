<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class PlayerReputation extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('player_reputation_settings')) {
            $this->forge->addField([
                'id' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true],
                'enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'initial_score' => ['type' => 'INT', 'default' => 100],
                'min_score' => ['type' => 'INT', 'default' => 0],
                'max_score' => ['type' => 'INT', 'default' => 100],
                'public_ranking_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'cancel_24_hours_points' => ['type' => 'INT', 'default' => 0],
                'cancel_24_hours_min' => ['type' => 'INT', 'default' => 1440],
                'cancel_2_hours_points' => ['type' => 'INT', 'default' => -5],
                'cancel_2_hours_min' => ['type' => 'INT', 'default' => 120],
                'cancel_30_minutes_points' => ['type' => 'INT', 'default' => -15],
                'cancel_30_minutes_min' => ['type' => 'INT', 'default' => 30],
                'cancel_under_30_points' => ['type' => 'INT', 'default' => -25],
                'no_show_points' => ['type' => 'INT', 'default' => -40],
                'attendance_points' => ['type' => 'INT', 'default' => 5],
                'advance_payment_restriction_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'min_score_without_advance_payment' => ['type' => 'INT', 'default' => 60],
                'open_match_restriction_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'min_score_open_match' => ['type' => 'INT', 'default' => 30],
                'suspension_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'suspension_days' => ['type' => 'INT', 'unsigned' => true, 'default' => 7],
                'implementation_started_at' => ['type' => 'DATETIME'],
                'updated_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->createTable('player_reputation_settings');
            $this->db->table('player_reputation_settings')->insert([
                'id' => 1,
                'enabled' => 0,
                'initial_score' => 100,
                'min_score' => 0,
                'max_score' => 100,
                'public_ranking_enabled' => 0,
                'cancel_24_hours_points' => 0,
                'cancel_24_hours_min' => 1440,
                'cancel_2_hours_points' => -5,
                'cancel_2_hours_min' => 120,
                'cancel_30_minutes_points' => -15,
                'cancel_30_minutes_min' => 30,
                'cancel_under_30_points' => -25,
                'no_show_points' => -40,
                'attendance_points' => 5,
                'advance_payment_restriction_enabled' => 0,
                'min_score_without_advance_payment' => 60,
                'open_match_restriction_enabled' => 0,
                'min_score_open_match' => 30,
                'suspension_enabled' => 0,
                'suspension_days' => 7,
                'implementation_started_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        if (! $this->db->tableExists('player_reputation_levels')) {
            $this->forge->addField([
                'id' => ['type' => 'TINYINT', 'constraint' => 2, 'unsigned' => true, 'auto_increment' => true],
                'name' => ['type' => 'VARCHAR', 'constraint' => 60],
                'min_score' => ['type' => 'INT', 'default' => 0],
                'max_score' => ['type' => 'INT', 'default' => 100],
                'color' => ['type' => 'VARCHAR', 'constraint' => 30, 'default' => 'success'],
                'sort_order' => ['type' => 'TINYINT', 'constraint' => 2, 'default' => 0],
                'updated_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['min_score', 'max_score']);
            $this->forge->createTable('player_reputation_levels');
            $now = date('Y-m-d H:i:s');
            $this->db->table('player_reputation_levels')->insertBatch([
                ['name' => 'Excelente', 'min_score' => 90, 'max_score' => 100, 'color' => 'success', 'sort_order' => 1, 'updated_at' => $now],
                ['name' => 'Confiable', 'min_score' => 75, 'max_score' => 89, 'color' => 'info', 'sort_order' => 2, 'updated_at' => $now],
                ['name' => 'Regular', 'min_score' => 60, 'max_score' => 74, 'color' => 'warning', 'sort_order' => 3, 'updated_at' => $now],
                ['name' => 'Baja confiabilidad', 'min_score' => 30, 'max_score' => 59, 'color' => 'orange', 'sort_order' => 4, 'updated_at' => $now],
                ['name' => 'Crítico', 'min_score' => 0, 'max_score' => 29, 'color' => 'danger', 'sort_order' => 5, 'updated_at' => $now],
            ]);
        }

        if (! $this->db->tableExists('player_reputation_scores')) {
            $this->forge->addField([
                'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
                'player_id' => ['type' => 'INT', 'unsigned' => true],
                'current_score' => ['type' => 'INT', 'default' => 100],
                'suspended_until' => ['type' => 'DATETIME', 'null' => true],
                'created_at' => ['type' => 'DATETIME'],
                'updated_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey('player_id');
            $this->forge->createTable('player_reputation_scores');
        }

        if (! $this->db->tableExists('player_reputation_movements')) {
            $this->forge->addField([
                'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
                'player_id' => ['type' => 'INT', 'unsigned' => true],
                'match_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'movement_type' => ['type' => 'VARCHAR', 'constraint' => 40],
                'reason' => ['type' => 'VARCHAR', 'constraint' => 500],
                'previous_score' => ['type' => 'INT'],
                'points' => ['type' => 'INT'],
                'resulting_score' => ['type' => 'INT'],
                'source' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'automatic'],
                'admin_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'idempotency_key' => ['type' => 'VARCHAR', 'constraint' => 190, 'null' => true],
                'created_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['player_id', 'created_at']);
            $this->forge->addKey(['match_id', 'movement_type']);
            $this->forge->addUniqueKey('idempotency_key');
            $this->forge->createTable('player_reputation_movements');
        }

        if ($this->db->tableExists('player_match_participants')) {
            $columns = [
                'attendance_status' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'pending'],
                'attendance_confirmed_at' => ['type' => 'DATETIME', 'null' => true],
                'attendance_confirmed_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            ];
            foreach ($columns as $name => $definition) {
                if (! $this->db->fieldExists($name, 'player_match_participants')) $this->forge->addColumn('player_match_participants', [$name => $definition]);
            }
        }
    }

    public function down()
    {
        foreach (['player_reputation_movements', 'player_reputation_scores', 'player_reputation_levels', 'player_reputation_settings'] as $table) {
            if ($this->db->tableExists($table)) $this->forge->dropTable($table);
        }
    }
}
