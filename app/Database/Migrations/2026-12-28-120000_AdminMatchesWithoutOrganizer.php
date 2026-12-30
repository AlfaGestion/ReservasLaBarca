<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AdminMatchesWithoutOrganizer extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('player_matches') && $this->db->fieldExists('organizer_player_id', 'player_matches')) {
            $this->db->query('ALTER TABLE player_matches MODIFY organizer_player_id INT(11) UNSIGNED NULL');
        }
    }

    public function down()
    {
        // No se revierten datos de partidos creados por administración.
    }
}
