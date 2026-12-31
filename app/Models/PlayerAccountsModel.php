<?php

namespace App\Models;

use CodeIgniter\Model;

class PlayerAccountsModel extends Model
{
    protected $table = 'player_accounts';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = [
        'first_name', 'last_name', 'email', 'phone', 'locality', 'date_of_birth', 'show_age', 'show_locality', 'show_sport_profile', 'password_hash', 'avatar_path',
        'favorite_sports', 'sport_profiles', 'reset_token_hash', 'reset_expires_at', 'reset_used_at',
        'email_verified_at', 'verification_token_hash', 'verification_expires_at',
        'verification_sent_at', 'session_version', 'status', 'notify_favorite_matches',
        'created_at', 'updated_at', 'last_seen_at',
    ];
    protected $useTimestamps = false;
}
