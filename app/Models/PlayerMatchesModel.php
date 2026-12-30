<?php

namespace App\Models;

use CodeIgniter\Model;

class PlayerMatchesModel extends Model
{
    protected $table = 'player_matches';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = ['booking_id', 'organizer_player_id', 'max_players', 'confirmed_players', 'max_starters', 'confirmed_starters', 'max_substitutes', 'confirmed_substitutes', 'description', 'level', 'padel_category_min', 'padel_category_max', 'join_mode', 'payment_mode', 'payment_total', 'participant_share', 'reserved_players', 'payment_policy', 'status', 'minimum_players', 'auto_cancel_state', 'manual_completion_confirmed', 'manual_completion_confirmed_at', 'manual_completion_confirmed_by', 'auto_cancel_warning_sent_at', 'auto_cancel_cancelled_at', 'auto_cancel_reason', 'auto_cancel_last_error', 'created_at', 'updated_at'];
    protected $useTimestamps = false;
}
