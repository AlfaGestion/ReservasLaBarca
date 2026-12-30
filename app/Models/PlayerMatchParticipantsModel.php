<?php

namespace App\Models;

use CodeIgniter\Model;

class PlayerMatchParticipantsModel extends Model
{
    protected $table = 'player_match_participants';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = ['match_id', 'player_id', 'role', 'status', 'withdrawn_at', 'withdrawal_reason', 'amount_due', 'amount_paid', 'payment_status', 'payment_expires_at', 'payment_confirmed_at', 'attendance_status', 'attendance_confirmed_at', 'attendance_confirmed_by', 'created_at', 'updated_at'];
    protected $useTimestamps = false;
}
