<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class PlayerMatchAutoManagement extends Migration
{
    public function up()
    {
        $this->addColumns('player_match_settings', [
            'auto_cancel_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'auto_cancel_warning_minutes' => ['type' => 'INT', 'unsigned' => true, 'default' => 120],
            'auto_cancel_deadline_minutes' => ['type' => 'INT', 'unsigned' => true, 'default' => 60],
            'auto_cancel_missing_tolerance' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'auto_cancel_max_incomplete_per_organizer' => ['type' => 'INT', 'unsigned' => true, 'default' => 1],
            'auto_cancel_allow_organizer_confirmation' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'auto_cancel_send_warning_email' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'auto_cancel_send_cancellation_email' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'auto_cancel_send_completion_email' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);

        $this->addColumns('player_service_match_settings', [
            'auto_cancel_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true],
            'auto_cancel_warning_minutes' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'auto_cancel_deadline_minutes' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'auto_cancel_missing_tolerance' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'auto_cancel_max_incomplete_per_organizer' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'auto_cancel_allow_organizer_confirmation' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true],
            'auto_cancel_send_warning_email' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true],
            'auto_cancel_send_cancellation_email' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true],
            'auto_cancel_send_completion_email' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true],
        ]);

        $this->addColumns('player_matches', [
            'minimum_players' => ['type' => 'INT', 'unsigned' => true, 'default' => 2],
            'auto_cancel_state' => ['type' => 'VARCHAR', 'constraint' => 30, 'default' => 'pending'],
            'manual_completion_confirmed' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'manual_completion_confirmed_at' => ['type' => 'DATETIME', 'null' => true],
            'manual_completion_confirmed_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'auto_cancel_warning_sent_at' => ['type' => 'DATETIME', 'null' => true],
            'auto_cancel_cancelled_at' => ['type' => 'DATETIME', 'null' => true],
            'auto_cancel_reason' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'auto_cancel_last_error' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
        ]);

        if ($this->db->tableExists('player_matches') && $this->db->tableExists('bookings') && $this->db->tableExists('fields') && $this->db->tableExists('services') && $this->db->tableExists('player_service_match_settings')) {
            // Las filas históricas toman la configuración del servicio vigente.
            // La automatización sigue apagada hasta que el administrador la habilite.
            $this->db->query("UPDATE player_matches m
                INNER JOIN bookings b ON b.id = m.booking_id
                INNER JOIN fields f ON f.id = b.id_field
                INNER JOIN services s ON s.code = f.service_type
                INNER JOIN player_service_match_settings psm ON psm.service_id = s.id
                SET m.minimum_players = GREATEST(2, COALESCE(psm.default_starters, psm.min_players, 2))
                WHERE m.minimum_players = 2 AND COALESCE(psm.default_starters, 2) > 2");
        }

        if (! $this->db->tableExists('player_match_auto_events')) {
            $this->forge->addField([
                'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
                'match_id' => ['type' => 'INT', 'unsigned' => true],
                'event_type' => ['type' => 'VARCHAR', 'constraint' => 40],
                'status' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'pending'],
                'attempts' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
                'payload' => ['type' => 'TEXT', 'null' => true],
                'last_error' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
                'scheduled_at' => ['type' => 'DATETIME', 'null' => true],
                'processed_at' => ['type' => 'DATETIME', 'null' => true],
                'created_at' => ['type' => 'DATETIME'],
                'updated_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey(['match_id', 'event_type']);
            $this->forge->addKey(['status', 'scheduled_at']);
            $this->forge->createTable('player_match_auto_events');
        }

        if (! $this->db->tableExists('player_match_auto_refunds')) {
            $this->forge->addField([
                'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
                'match_id' => ['type' => 'INT', 'unsigned' => true],
                'participant_id' => ['type' => 'INT', 'unsigned' => true],
                'player_id' => ['type' => 'INT', 'unsigned' => true],
                'payment_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
                'amount' => ['type' => 'DECIMAL', 'constraint' => '12,2', 'default' => 0],
                'provider' => ['type' => 'VARCHAR', 'constraint' => 30, 'default' => 'mercadopago'],
                'status' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'pending'],
                'provider_refund_id' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
                'attempts' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
                'last_error' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
                'requested_at' => ['type' => 'DATETIME', 'null' => true],
                'processed_at' => ['type' => 'DATETIME', 'null' => true],
                'created_at' => ['type' => 'DATETIME'],
                'updated_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey(['match_id', 'participant_id']);
            $this->forge->addKey(['status', 'updated_at']);
            $this->forge->createTable('player_match_auto_refunds');
        }

        $this->seedDefaults();
    }

    private function addColumns(string $table, array $columns): void
    {
        if (! $this->db->tableExists($table)) return;
        foreach ($columns as $name => $definition) {
            if (! $this->db->fieldExists($name, $table)) $this->forge->addColumn($table, [$name => $definition]);
        }
    }

    private function seedDefaults(): void
    {
        if (! $this->db->tableExists('player_match_settings')) return;
        if (! $this->db->table('player_match_settings')->where('id', 1)->get()->getRowArray()) {
            $this->db->table('player_match_settings')->insert(['id' => 1, 'updated_at' => date('Y-m-d H:i:s')]);
        }
        $this->db->table('player_match_settings')->where('id', 1)->update([
            'auto_cancel_enabled' => 0,
            'auto_cancel_warning_minutes' => 120,
            'auto_cancel_deadline_minutes' => 60,
            'auto_cancel_missing_tolerance' => 0,
            'auto_cancel_max_incomplete_per_organizer' => 1,
            'auto_cancel_allow_organizer_confirmation' => 1,
            'auto_cancel_send_warning_email' => 1,
            'auto_cancel_send_cancellation_email' => 1,
            'auto_cancel_send_completion_email' => 1,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function down()
    {
        foreach (['player_match_auto_refunds', 'player_match_auto_events'] as $table) {
            if ($this->db->tableExists($table)) $this->forge->dropTable($table);
        }
        // No se eliminan columnas de tablas operativas en rollback para no poner
        // en riesgo reservas ni el historial del portal.
    }
}
