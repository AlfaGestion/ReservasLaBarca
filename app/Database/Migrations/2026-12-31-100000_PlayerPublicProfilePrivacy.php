<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class PlayerPublicProfilePrivacy extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('player_accounts')) return;

        $columns = [
            'show_age' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'date_of_birth'],
            'show_locality' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'locality'],
            'show_sport_profile' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'sport_profiles'],
        ];

        foreach ($columns as $name => $definition) {
            if (! $this->db->fieldExists($name, 'player_accounts')) $this->forge->addColumn('player_accounts', [$name => $definition]);
        }
    }

    public function down()
    {
        if (! $this->db->tableExists('player_accounts')) return;

        foreach (['show_age', 'show_locality', 'show_sport_profile'] as $column) {
            if ($this->db->fieldExists($column, 'player_accounts')) $this->forge->dropColumn('player_accounts', $column);
        }
    }
}
