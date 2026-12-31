<?php

namespace App\Models;

use CodeIgniter\Model;

class PlayerMatchMessagesModel extends Model
{
    protected $table = 'player_match_messages';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = [
        'match_id', 'sender_type', 'sender_player_id', 'sender_admin_id', 'message', 'created_at',
        'pinned_at', 'pinned_by_type', 'pinned_by_id', 'deleted_at', 'deleted_by_admin_id', 'deletion_reason', 'reply_to_message_id',
    ];
    protected $useTimestamps = false;
}
