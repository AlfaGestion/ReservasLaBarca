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

        $messages = $this->messageBuilder()
            ->where('m.match_id', $matchId)
            ->orderBy('m.created_at', 'ASC')
            ->orderBy('m.id', 'ASC')
            ->get()->getResultArray();

        return $this->redactMessages($messages);
    }

    /**
     * Devuelve una página del historial. Sin cursor trae los mensajes más
     * recientes; con after_id trae solamente los nuevos y con before_id
     * permite cargar mensajes anteriores sin mover el scroll del usuario.
     */
    public function messagePage(int $matchId, int $beforeId = 0, int $afterId = 0, int $limit = 50, string $changesSince = '', int $aroundId = 0): array
    {
        if (! $this->available() || $matchId <= 0) return ['messages' => [], 'has_more' => false, 'next_before_id' => 0];

        $limit = max(10, min(100, $limit));
        $builder = $this->messageBuilder()->where('m.match_id', $matchId);
        $loadingAround = $aroundId > 0;
        if ($loadingAround) {
            $beforeLimit = max(1, (int) floor($limit / 2));
            $beforeRows = $this->messageBuilder()->where('m.match_id', $matchId)->where('m.id <=', $aroundId)->orderBy('m.id', 'DESC')->get($beforeLimit + 1)->getResultArray();
            $afterRows = $this->messageBuilder()->where('m.match_id', $matchId)->where('m.id >', $aroundId)->orderBy('m.id', 'ASC')->get($limit - min($beforeLimit, count($beforeRows)))->getResultArray();
            $hasMore = count($beforeRows) > $beforeLimit;
            if ($hasMore) $beforeRows = array_slice($beforeRows, 0, $beforeLimit);
            $rows = array_merge(array_reverse($beforeRows), $afterRows);
            $rows = $this->redactMessages($rows);
            return [
                'messages' => $rows,
                'has_more' => $hasMore,
                'next_before_id' => $rows !== [] ? (int) $rows[0]['id'] : 0,
                'last_message_id' => $rows !== [] ? (int) $rows[count($rows) - 1]['id'] : 0,
            ];
        }
        $loadingOlder = $beforeId > 0;
        $loadingNewer = ! $loadingOlder && $afterId > 0;
        if ($loadingOlder) {
            $builder->where('m.id <', $beforeId)->orderBy('m.id', 'DESC');
        } elseif ($loadingNewer) {
            $builder->groupStart()->where('m.id >', $afterId);
            if ($changesSince !== '') $builder->orWhere('m.deleted_at >=', $changesSince);
            $builder->groupEnd()->orderBy('m.id', 'ASC');
        } else {
            $builder->orderBy('m.id', 'DESC');
        }

        $rows = $builder->get($limit + 1)->getResultArray();
        $hasMore = count($rows) > $limit;
        if ($hasMore) $rows = array_slice($rows, 0, $limit);
        if (! $loadingNewer) $rows = array_reverse($rows);
        $rows = $this->redactMessages($rows);

        return [
            'messages' => $rows,
            'has_more' => $hasMore,
            'next_before_id' => $rows !== [] ? (int) $rows[0]['id'] : 0,
            'last_message_id' => $rows !== [] ? (int) $rows[count($rows) - 1]['id'] : 0,
        ];
    }

    public function pinnedMessage(int $matchId): ?array
    {
        if (! $this->available() || $matchId <= 0 || ! $this->db->fieldExists('pinned_at', 'player_match_messages')) return null;

        $message = $this->messageBuilder()
            ->where('m.match_id', $matchId)
            ->where('m.deleted_at', null)
            ->where('m.pinned_at IS NOT NULL', null, false)
            ->orderBy('m.pinned_at', 'DESC')
            ->get()->getRowArray();

        return $message ? $this->redactMessages([$message])[0] : null;
    }

    /**
     * Lista solo los partidos donde el jugador es organizador o participante
     * confirmado. Los contadores se calculan con la marca de lectura propia,
     * no con la tabla de notificaciones.
     */
    public function conversations(int $playerId): array
    {
        if (! $this->available() || $playerId <= 0) return [];

        $participantMatches = (new PlayerMatchParticipantsModel())
            ->select('match_id')
            ->where('player_id', $playerId)
            ->whereIn('status', ['confirmed', 'payment_pending'])
            ->findColumn('match_id') ?: [];

        $builder = $this->db->table('player_matches m')
            ->select('m.id AS match_id, m.organizer_player_id, m.status, b.date, b.time_from, b.time_until, f.name AS field_name, s.name AS service_name')
            ->join('bookings b', 'b.id = m.booking_id')
            ->join('fields f', 'f.id = b.id_field', 'left')
            ->join('services s', 's.code = f.service_type', 'left')
            ->groupStart()
            ->where('m.organizer_player_id', $playerId);
        if ($participantMatches !== []) $builder->orWhereIn('m.id', array_map('intval', $participantMatches));
        $builder->groupEnd()
            ->orderBy('b.date', 'DESC')
            ->orderBy('b.time_from', 'DESC');

        $matches = $builder->get()->getResultArray();
        if ($matches === []) return [];

        $matchIds = array_values(array_map(static fn ($row) => (int) $row['match_id'], $matches));
        $lastMessages = $this->lastMessagesForMatches($matchIds);
        $unread = $this->unreadForMatches($playerId, $matchIds);
        $pinned = $this->pinnedForMatches($matchIds);

        foreach ($matches as &$match) {
            $matchId = (int) $match['match_id'];
            $last = $lastMessages[$matchId] ?? null;
            $match['last_message_id'] = $last ? (int) $last['id'] : null;
            $match['last_message'] = $last ? (! empty($last['deleted_at']) ? 'Mensaje eliminado por la administración.' : (string) $last['message']) : '';
            $match['last_message_deleted'] = $last && ! empty($last['deleted_at']);
            $match['last_sender_type'] = $last['sender_type'] ?? null;
            $match['last_sender_name'] = $last ? $this->senderName($last) : '';
            $match['last_message_at'] = $last['created_at'] ?? null;
            $match['unread_count'] = (int) ($unread[$matchId] ?? 0);
            $match['has_pinned'] = ! empty($pinned[$matchId]);
        }
        unset($match);

        usort($matches, static function (array $left, array $right): int {
            $leftDate = (string) ($left['last_message_at'] ?? $left['date'] . ' ' . $left['time_from']);
            $rightDate = (string) ($right['last_message_at'] ?? $right['date'] . ' ' . $right['time_from']);
            return strcmp($rightDate, $leftDate);
        });

        return $matches;
    }

    public function unreadTotal(int $playerId): int
    {
        return array_sum(array_map(static fn ($row) => (int) ($row['unread_count'] ?? 0), $this->conversations($playerId)));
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

    public function markRead(int $matchId, int $playerId, int $lastReadMessageId = 0): array
    {
        if (! $this->canPlayerAccess($matchId, $playerId) || ! $this->db->tableExists('player_match_chat_reads')) {
            return ['ok' => false, 'unread' => $this->unreadTotal($playerId)];
        }

        if ($lastReadMessageId <= 0) return ['ok' => true, 'unread' => $this->unreadTotal($playerId)];
        $visibleMessage = $this->db->table('player_match_messages')
            ->select('id')
            ->where('match_id', $matchId)
            ->where('id', $lastReadMessageId)
            ->get()->getRowArray();
        if (! $visibleMessage) return ['ok' => true, 'unread' => $this->unreadTotal($playerId)];
        $lastId = (int) $visibleMessage['id'];
        $latest = $this->db->table('player_match_messages')
            ->selectMax('id', 'last_id')
            ->where('match_id', $matchId)
            ->get()->getRowArray();
        $latestId = (int) ($latest['last_id'] ?? 0);
        $now = date('Y-m-d H:i:s');
        $sql = 'INSERT INTO player_match_chat_reads (player_id, match_id, last_read_message_id, last_read_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    last_read_message_id = GREATEST(last_read_message_id, VALUES(last_read_message_id)),
                    last_read_at = VALUES(last_read_at), updated_at = VALUES(updated_at)';
        $this->db->query($sql, [$playerId, $matchId, $lastId, $now, $now, $now]);
        if ($lastId >= $latestId) (new PlayerNotificationService())->markMatchChatRead($playerId, $matchId);

        return ['ok' => true, 'unread' => $this->unreadTotal($playerId)];
    }

    public function sendPlayerMessage(int $matchId, int $playerId, string $message, ?int $replyToMessageId = null): bool
    {
        if (! $this->canPlayerAccess($matchId, $playerId)) return false;
        $player = (new PlayerAccountsModel())->find($playerId);
        if (! $player || ! $this->validReply($matchId, $replyToMessageId)) return false;

        return $this->insertAndNotify($matchId, 'player', $playerId, null, $message, trim($player['first_name'] . ' ' . $player['last_name']), true, $replyToMessageId);
    }

    public function sendAdminMessage(int $matchId, int $adminId, string $message, bool $notify = true, ?int $replyToMessageId = null): bool
    {
        if (! (new PlayerMatchesModel())->find($matchId) || ! $this->validReply($matchId, $replyToMessageId)) return false;

        return $this->insertAndNotify($matchId, 'admin', null, $adminId, $message, 'Administración', $notify, $replyToMessageId);
    }

    public function pinMessage(int $matchId, int $messageId, string $actorType, int $actorId): array
    {
        if (! $this->canModerate($matchId, $actorType, $actorId)) return ['ok' => false, 'message' => 'No tenés permisos para fijar mensajes.'];

        $this->db->transStart();
        $this->lockMatch($matchId);
        $message = $this->messageById($matchId, $messageId, true);
        if (! $message) {
            $this->db->transComplete();
            return ['ok' => false, 'message' => 'No encontramos ese mensaje.'];
        }
        if (! empty($message['deleted_at'])) {
            $this->db->transComplete();
            return ['ok' => false, 'message' => 'No se puede fijar un mensaje eliminado.'];
        }
        $current = $this->lockedPinnedMessage($matchId);
        if ($current && (int) $current['id'] === $messageId) {
            $this->db->transComplete();
            return ['ok' => true, 'message' => 'El mensaje ya estaba fijado.', 'replaced' => false];
        }

        if ($current) {
            $this->db->table('player_match_messages')->where('id', (int) $current['id'])->update(['pinned_at' => null, 'pinned_by_type' => null, 'pinned_by_id' => null]);
            $this->audit('replaced', $current, $actorType, $actorId, 'Se reemplazó el mensaje fijado.');
        }
        $this->db->table('player_match_messages')->where('id', $messageId)->where('match_id', $matchId)->update(['pinned_at' => date('Y-m-d H:i:s'), 'pinned_by_type' => $actorType, 'pinned_by_id' => $actorId]);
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
            $this->db->table('player_match_messages')->where('id', $messageId)->update(['pinned_at' => null, 'pinned_by_type' => null, 'pinned_by_id' => null]);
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
        $this->db->table('player_match_messages')->where('id', $messageId)->where('match_id', $matchId)->update(['deleted_at' => date('Y-m-d H:i:s'), 'deleted_by_admin_id' => $adminId, 'deletion_reason' => $reason !== '' ? $reason : null, 'pinned_at' => null, 'pinned_by_type' => null, 'pinned_by_id' => null]);
        $this->audit('deleted', $locked, 'admin', $adminId, $reason);
        $this->db->transComplete();

        if ($this->db->transStatus() === false) return ['ok' => false, 'message' => 'No pudimos eliminar el mensaje.'];
        (new PlayerNotificationService())->redactMatchChatNotifications($matchId);
        return ['ok' => true, 'message' => 'Mensaje eliminado por la administración.'];
    }

    public function isOnline(?string $lastSeenAt): bool
    {
        return $lastSeenAt !== null && $lastSeenAt !== '' && strtotime($lastSeenAt) >= time() - 300;
    }

    private function messageBuilder()
    {
        $hasReplies = $this->db->fieldExists('reply_to_message_id', 'player_match_messages');
        $replyFields = $hasReplies
            ? 'm.reply_to_message_id, r.message AS reply_to_message, r.deleted_at AS reply_to_deleted_at, r.sender_type AS reply_to_sender_type, rp.first_name AS reply_to_first_name, rp.last_name AS reply_to_last_name'
            : 'NULL AS reply_to_message_id, NULL AS reply_to_message, NULL AS reply_to_deleted_at, NULL AS reply_to_sender_type, NULL AS reply_to_first_name, NULL AS reply_to_last_name';
        return $this->db->table('player_match_messages m')
            ->select('m.id, m.match_id, m.sender_type, m.sender_player_id, m.message, m.created_at, m.pinned_at, m.deleted_at, ' . $replyFields . ', p.first_name AS sender_first_name, p.last_name AS sender_last_name', false)
            ->join('player_accounts p', 'p.id = m.sender_player_id', 'left')
            ->join('player_match_messages r', $hasReplies ? 'r.id = m.reply_to_message_id' : '1 = 0', 'left', false)
            ->join('player_accounts rp', $hasReplies ? 'rp.id = r.sender_player_id' : '1 = 0', 'left', false);
    }

    private function lastMessagesForMatches(array $matchIds): array
    {
        if ($matchIds === []) return [];
        $placeholders = implode(',', array_fill(0, count($matchIds), '?'));
        $rows = $this->db->query("SELECT m.id, m.match_id, m.sender_type, m.sender_player_id, m.message, m.created_at, m.deleted_at, p.first_name AS sender_first_name, p.last_name AS sender_last_name
            FROM player_match_messages m
            LEFT JOIN player_accounts p ON p.id = m.sender_player_id
            INNER JOIN (SELECT match_id, MAX(id) AS id FROM player_match_messages WHERE match_id IN ($placeholders) GROUP BY match_id) latest ON latest.id = m.id", $matchIds)->getResultArray();
        $result = [];
        foreach ($rows as $row) $result[(int) $row['match_id']] = $row;
        return $result;
    }

    private function unreadForMatches(int $playerId, array $matchIds): array
    {
        if ($matchIds === [] || ! $this->db->tableExists('player_match_chat_reads')) return [];
        $placeholders = implode(',', array_fill(0, count($matchIds), '?'));
        $rows = $this->db->query("SELECT m.match_id, COUNT(*) AS unread_count
            FROM player_match_messages m
            LEFT JOIN player_match_chat_reads r ON r.match_id = m.match_id AND r.player_id = ?
            WHERE m.match_id IN ($placeholders)
              AND m.deleted_at IS NULL
              AND m.id > COALESCE(r.last_read_message_id, 0)
              AND NOT (m.sender_type = 'player' AND m.sender_player_id = ?)
            GROUP BY m.match_id", array_merge([$playerId], $matchIds, [$playerId]))->getResultArray();
        $result = [];
        foreach ($rows as $row) $result[(int) $row['match_id']] = (int) $row['unread_count'];
        return $result;
    }

    private function pinnedForMatches(array $matchIds): array
    {
        if ($matchIds === []) return [];
        $builder = $this->db->table('player_match_messages')->select('match_id')->whereIn('match_id', $matchIds)->where('deleted_at', null)->where('pinned_at IS NOT NULL', null, false)->groupBy('match_id')->get()->getResultArray();
        $result = [];
        foreach ($builder as $row) $result[(int) $row['match_id']] = true;
        return $result;
    }

    private function senderName(array $message): string
    {
        if (($message['sender_type'] ?? '') === 'admin') return 'Administración';
        return trim(($message['sender_first_name'] ?? '') . ' ' . ($message['sender_last_name'] ?? '')) ?: 'Jugador';
    }

    private function redactMessages(array $messages): array
    {
        foreach ($messages as &$message) {
            if (! empty($message['deleted_at'])) $message['message'] = '';
            if (! empty($message['reply_to_deleted_at'])) $message['reply_to_message'] = '';
        }
        unset($message);

        return $messages;
    }

    private function validReply(int $matchId, ?int $replyToMessageId): bool
    {
        if ($replyToMessageId === null || $replyToMessageId <= 0) return true;
        return $this->db->fieldExists('reply_to_message_id', 'player_match_messages') && $this->messageById($matchId, $replyToMessageId) !== null;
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
        $row = $this->db->query('SELECT * FROM player_match_messages WHERE match_id = ? AND pinned_at IS NOT NULL AND deleted_at IS NULL ORDER BY pinned_at DESC LIMIT 1 FOR UPDATE', [$matchId])->getRowArray();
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
            'match_id' => (int) ($message['match_id'] ?? 0), 'message_id' => (int) ($message['id'] ?? 0), 'action' => $action,
            'actor_type' => $actorType, 'actor_player_id' => $actorType === 'player' ? $actorId : null, 'admin_id' => $actorType === 'admin' ? $actorId : null,
            'author_player_id' => ! empty($message['sender_player_id']) ? (int) $message['sender_player_id'] : null,
            'author_admin_id' => ! empty($message['sender_admin_id']) ? (int) $message['sender_admin_id'] : null,
            'message_snapshot' => json_encode($message, JSON_UNESCAPED_UNICODE), 'reason' => $reason !== '' ? $reason : null, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertAndNotify(int $matchId, string $senderType, ?int $senderPlayerId, ?int $senderAdminId, string $message, string $senderName, bool $notify = true, ?int $replyToMessageId = null): bool
    {
        if (! $this->available()) return false;
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 1000) return false;
        $insertData = [
            'match_id' => $matchId, 'sender_type' => $senderType, 'sender_player_id' => $senderPlayerId, 'sender_admin_id' => $senderAdminId,
            'message' => $message, 'created_at' => date('Y-m-d H:i:s'),
        ];
        if ($this->db->fieldExists('reply_to_message_id', 'player_match_messages')) $insertData['reply_to_message_id'] = $replyToMessageId ?: null;
        $inserted = (new PlayerMatchMessagesModel())->insert($insertData);
        if (! $inserted || ! $notify) return (bool) $inserted;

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
