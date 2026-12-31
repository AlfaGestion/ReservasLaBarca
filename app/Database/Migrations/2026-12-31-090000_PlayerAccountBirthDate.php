<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class PlayerAccountBirthDate extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('player_accounts') && ! $this->db->fieldExists('date_of_birth', 'player_accounts')) {
            $this->forge->addColumn('player_accounts', [
                'date_of_birth' => ['type' => 'DATE', 'null' => true],
            ]);
        }
    }

    public function down()
    {
        if ($this->db->tableExists('player_accounts') && $this->db->fieldExists('date_of_birth', 'player_accounts')) {
            $this->forge->dropColumn('player_accounts', 'date_of_birth');
        }
    }
}
