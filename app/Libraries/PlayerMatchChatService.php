<?php

namespace App\Libraries;

use App\Models\PlayerAccountsModel;
use App\Models\PlayerMatchMessagesModel;
use App\Models\PlayerMatchParticipantsModel;
use App\Models\PlayerMatchesModel;

class PlayerMatchChatService
{
    private $db;

    public function __construct()
    {
        $this->db = \Config\Database::connect();
    }

    public function available(): bool
    {
        return $this->db->tableExists('player_match_messages');
    }

    public function messages(int $matchId): array
    {
        if (! $this->available() || $matchId <= 0) return [];

        return $this->db->table('player_match_messages m')
            ->select('m.id, m.match_id, m.sender_type, m.sender_player_id, m.message, m.created_at, m.pinned_at, m.deleted_at, p.first_name AS sender_first_name, p.last_name AS sender_last_name')
            ->join('player_accounts p', 'p.id = m.sender_player_id', 'left')
            ->where('m.match_id', $matchId)
            ->orderBy('m.created_at', 'ASC')
            ->orderBy('m.id', 'ASC')
            ->get()->getResultArray();
    }

    public function pinnedMessage(int $matchId): ?array
    {
        if (! $this->available() || $matchId <= 0 || ! $this->db->fieldExists('pinned_at', 'player_match_messages')) return null;

        $message = $this->db->table('player_match_messages m')
            ->select('m.id, m.match_id, m.sender_type, m.sender_player_id, m.message, m.created_at, m.pinned_at, m.deleted_at, p.first_name AS sender_first_name, p.last_name AS sender_last_name')
            ->join('player_accounts p', 'p.id = m.sender_player_id', 'left')
            ->where('m.match_id', $matchId)
            ->where('m.deleted_at', null)
            ->where('m.pinned_at IS NOT NULL', null, false)
            ->orderBy('m.pinned_at', 'DESC')
            ->get()->getRowArray();

        return $message ?: null;
    }

    public function canPlayerAccess(int $matchId, int $playerId): bool
    {
        if ($matchId <= 0 || $playerId <= 0) return false;
        $match = (new PlayerMatchesModel())->find($matchId);
        if (! $match) return false;
        if ((int) ($match['organizer_player_id'] ?? 0) === $playerId) return true;

        return (new PlayerMatchParticipantsModel())
            ->where('match_id', $matchId)
            ->where('player_id', $playerId)
            ->whereIn('status', ['confirmed', 'payment_pending'])
            ->first() !== null;
    }

    /** La moderación de jugadores pertenece exclusivamente al organizador real. */
    public function canPlayerModerateMatch(array $match, int $playerId): bool
    {
        return $playerId > 0 && (int) ($match['organizer_player_id'] ?? 0) === $playerId;
    }

    public function canPlayerModerate(int $matchId, int $playerId): bool
    {
        if ($matchId <= 0 || $playerId <= 0) return false;
        $match = (new PlayerMatchesModel())->find($matchId);

        return $match ? $this->canPlayerModerateMatch($match, $playerId) : false;
    }

    public function sendPlayerMessage(int $matchId, int $playerId, string $message): bool
    {
        if (! $this->canPlayerAccess($matchId, $playerId)) return false;
        $player = (new PlayerAccountsModel())->find($playerId);

        return $player ? $this->insertAndNotify($matchId, 'player', $playerId, null, $message, trim($player['first_name'] . ' ' . $player['last_name'])) : false;
    }

    public function sendAdminMessage(int $matchId, int $adminId, string $message, bool $notify = true): bool
    {
        if (! (new PlayerMatchesModel())->find($matchId)) return false;

        return $this->insertAndNotify($matchId, 'admin', null, $adminId, $message, 'Administración', $notify);
    }

    public function pinMessage(int $matchId, int $messageId, string $actorType, int $actorId): array
    {
        $message = $this->messageById($matchId, $messageId);
        if (! $message) return ['ok' => false, 'message' => 'No encontramos ese mensaje.'];
        if (! empty($message['deleted_at'])) return ['ok' => false, 'message' => 'No se puede fijar un mensaje eliminado.'];
        if (! $this->canModerate($matchId, $actorType, $actorId)) return ['ok' => false, 'message' => 'No tenés permisos para fijar mensajes.'];

        $this->db->transStart();
        $this->lockMatch($matchId);
        $current = $this->lockedPinnedMessage($matchId);
        if ($current && (int) $current['id'] === $messageId) {
            $this->db->transComplete();

            return ['ok' => true, 'message' => 'El mensaje ya estaba fijado.', 'replaced' => false];
        }

        if ($current) {
            $this->db->table('player_match_messages')->where('id', (int) $current['id'])->update([
                'pinned_at' => null,
                'pinned_by_type' => null,
                'pinned_by_id' => null,
            ]);
            $this->audit('replaced', $current, $actorType, $actorId, 'Se reemplazó el mensaje fijado.');
        }

        $this->db->table('player_match_messages')->where('id', $messageId)->where('match_id', $matchId)->update([
            'pinned_at' => date('Y-m-d H:i:s'),
            'pinned_by_type' => $actorType,
            'pinned_by_id' => $actorId,
        ]);
        $this->audit('pinned', $message, $actorType, $actorId, 'Mensaje fijado en el chat.');
        $this->db->transComplete();

        if ($this->db->transStatus() === false) return ['ok' => false, 'message' => 'No pudimos fijar el mensaje.'];

        return ['ok' => true, 'message' => $current ? 'Mensaje fijado y reemplazado.' : 'Mensaje fijado.', 'replaced' => (bool) $current];
    }

    public function unpinMessage(int $matchId, int $messageId, string $actorType, int $actorId): array
    {
        $message = $this->messageById($matchId, $messageId);
        if (! $message) return ['ok' => false, 'message' => 'No encontramos ese mensaje.'];
        if (! $this->canModerate($matchId, $actorType, $actorId)) return ['ok' => false, 'message' => 'No tenés permisos para desfijar mensajes.'];
        if (empty($message['pinned_at'])) return ['ok' => true, 'message' => 'El mensaje ya no está fijado.'];

        $this->db->transStart();
        $this->lockMatch($matchId);
        $locked = $this->messageById($matchId, $messageId, true);
        if ($locked && ! empty($locked['pinned_at'])) {
            $this->db->table('player_match_messages')->where('id', $messageId)->update([
                'pinned_at' => null,
                'pinned_by_type' => null,
                'pinned_by_id' => null,
            ]);
            $this->audit('unpinned', $locked, $actorType, $actorId, 'Mensaje desfijado del chat.');
        }
        $this->db->transComplete();

        if ($this->db->transStatus() === false) return ['ok' => false, 'message' => 'No pudimos desfijar el mensaje.'];

        return ['ok' => true, 'message' => 'Mensaje desfijado.'];
    }

    public function deleteMessage(int $matchId, int $messageId, int $adminId, string $reason = ''): array
    {
        if ($adminId <= 0) return ['ok' => false, 'message' => 'No pudimos identificar al administrador.'];
        $message = $this->messageById($matchId, $messageId);
        if (! $message) return ['ok' => false, 'message' => 'No encontramos ese mensaje.'];
        if (! empty($message['deleted_at'])) return ['ok' => true, 'message' => 'El mensaje ya estaba eliminado.'];

        $reason = trim($reason);
        if (mb_strlen($reason) > 500) $reason = mb_substr($reason, 0, 500);
        $this->db->transStart();
        $this->lockMatch($matchId);
        $locked = $this->messageById($matchId, $messageId, true);
        if (! $locked || ! empty($locked['deleted_at'])) {
            $this->db->transComplete();

            return ['ok' => true, 'message' => 'El mensaje ya estaba eliminado.'];
        }
        $this->db->table('player_match_messages')->where('id', $messageId)->where('match_id', $matchId)->update([
            'deleted_at' => date('Y-m-d H:i:s'),
            'deleted_by_admin_id' => $adminId,
            'deletion_reason' => $reason !== '' ? $reason : null,
            'pinned_at' => null,
            'pinned_by_type' => null,
            'pinned_by_id' => null,
        ]);
        $this->audit('deleted', $locked, 'admin', $adminId, $reason);
        $this->db->transComplete();

        if ($this->db->transStatus() === false) return ['ok' => false, 'message' => 'No pudimos eliminar el mensaje.'];

        return ['ok' => true, 'message' => 'Mensaje eliminado por la administración.'];
    }

    public function isOnline(?string $lastSeenAt): bool
    {
        return $lastSeenAt !== null && $lastSeenAt !== '' && strtotime($lastSeenAt) >= time() - 300;
    }

    private function canModerate(int $matchId, string $actorType, int $actorId): bool
    {
        if ($actorId <= 0) return false;
        if ($actorType === 'admin') return true;

        return $actorType === 'player' && $this->canPlayerModerate($matchId, $actorId);
    }

    private function messageById(int $matchId, int $messageId, bool $lock = false): ?array
    {
        if (! $this->available() || $matchId <= 0 || $messageId <= 0) return null;
        $sql = 'SELECT m.*, p.first_name AS sender_first_name, p.last_name AS sender_last_name
                FROM player_match_messages m
                LEFT JOIN player_accounts p ON p.id = m.sender_player_id
                WHERE m.match_id = ? AND m.id = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
        $row = $this->db->query($sql, [$matchId, $messageId])->getRowArray();

        return $row ?: null;
    }

    private function lockedPinnedMessage(int $matchId): ?array
    {
        $sql = 'SELECT * FROM player_match_messages
                WHERE match_id = ? AND pinned_at IS NOT NULL AND deleted_at IS NULL
                ORDER BY pinned_at DESC LIMIT 1 FOR UPDATE';
        $row = $this->db->query($sql, [$matchId])->getRowArray();

        return $row ?: null;
    }

    private function lockMatch(int $matchId): void
    {
        $this->db->query('SELECT id FROM player_matches WHERE id = ? LIMIT 1 FOR UPDATE', [$matchId]);
    }

    private function audit(string $action, array $message, string $actorType, int $actorId, string $reason = ''): void
    {
        if (! $this->db->tableExists('player_match_chat_audit')) return;
        $this->db->table('player_match_chat_audit')->insert([
            'match_id' => (int) ($message['match_id'] ?? 0),
            'message_id' => (int) ($message['id'] ?? 0),
            'action' => $action,
            'actor_type' => $actorType,
            'actor_player_id' => $actorType === 'player' ? $actorId : null,
            'admin_id' => $actorType === 'admin' ? $actorId : null,
            'author_player_id' => ! empty($message['sender_player_id']) ? (int) $message['sender_player_id'] : null,
            'author_admin_id' => ! empty($message['sender_admin_id']) ? (int) $message['sender_admin_id'] : null,
            'message_snapshot' => json_encode($message, JSON_UNESCAPED_UNICODE),
            'reason' => $reason !== '' ? $reason : null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertAndNotify(int $matchId, string $senderType, ?int $senderPlayerId, ?int $senderAdminId, string $message, string $senderName, bool $notify = true): bool
    {
        if (! $this->available()) return false;
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 1000) return false;
        $inserted = (new PlayerMatchMessagesModel())->insert([
            'match_id' => $matchId,
            'sender_type' => $senderType,
            'sender_player_id' => $senderPlayerId,
            'sender_admin_id' => $senderAdminId,
            'message' => $message,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        if (! $inserted) return false;
        if (! $notify) return true;

        $participants = (new PlayerMatchParticipantsModel())->where('match_id', $matchId)->whereIn('status', ['confirmed', 'payment_pending'])->findAll();
        $match = (new PlayerMatchesModel())->find($matchId);
        $recipientIds = array_map(static fn ($row) => (int) ($row['player_id'] ?? 0), $participants);
        if ($match && (int) ($match['organizer_player_id'] ?? 0) > 0) $recipientIds[] = (int) $match['organizer_player_id'];
        $recipientIds = array_values(array_unique(array_filter($recipientIds, static fn ($id) => $id > 0 && $id !== $senderPlayerId)));
        $notifications = new PlayerNotificationService();
        $preview = mb_strlen($message) > 100 ? mb_substr($message, 0, 100) . '…' : $message;
        foreach ($recipientIds as $recipientId) $notifications->create($recipientId, 'match_chat', 'Nuevo mensaje en el partido', $senderName . ': ' . $preview, 'app/partidos/detalle/' . $matchId);

        return true;
    }
}
