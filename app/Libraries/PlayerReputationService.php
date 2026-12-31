<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

class PlayerReputationService
{
    public const ATTENDED = 'attended';
    public const ABSENT = 'absent';

    private function db(): BaseConnection
    {
        return \Config\Database::connect();
    }

    public function settings(): array
    {
        $defaults = [
            'enabled' => 0, 'initial_score' => 100, 'min_score' => 0, 'max_score' => 100, 'public_ranking_enabled' => 0,
            'cancel_24_hours_points' => 0, 'cancel_24_hours_min' => 1440, 'cancel_2_hours_points' => -5, 'cancel_2_hours_min' => 120,
            'cancel_30_minutes_points' => -15, 'cancel_30_minutes_min' => 30, 'cancel_under_30_points' => -25, 'no_show_points' => -40,
            'attendance_points' => 5, 'advance_payment_restriction_enabled' => 0, 'min_score_without_advance_payment' => 60,
            'open_match_restriction_enabled' => 0, 'min_score_open_match' => 30, 'suspension_enabled' => 0, 'suspension_days' => 7,
            'implementation_started_at' => date('Y-m-d H:i:s'),
        ];
        if (! $this->db()->tableExists('player_reputation_settings')) return $defaults;
        return array_merge($defaults, $this->db()->table('player_reputation_settings')->where('id', 1)->get()->getRowArray() ?: []);
    }

    public function levels(): array
    {
        if (! $this->db()->tableExists('player_reputation_levels')) return [];
        return $this->db()->table('player_reputation_levels')->orderBy('sort_order', 'ASC')->get()->getResultArray();
    }

    public function levelForScore(int $score): array
    {
        foreach ($this->levels() as $level) {
            if ($score >= (int) $level['min_score'] && $score <= (int) $level['max_score']) return $level;
        }
        return ['name' => 'Sin nivel', 'min_score' => 0, 'max_score' => 0, 'color' => 'secondary'];
    }

    public function ensureScore(int $playerId, ?BaseConnection $db = null): array
    {
        $db = $db ?: $this->db();
        $row = $db->table('player_reputation_scores')->where('player_id', $playerId)->get()->getRowArray();
        if ($row) return $row;
        $now = date('Y-m-d H:i:s');
        $db->table('player_reputation_scores')->ignore(true)->insert(['player_id' => $playerId, 'current_score' => (int) $this->settings()['initial_score'], 'created_at' => $now, 'updated_at' => $now]);
        return $db->table('player_reputation_scores')->where('player_id', $playerId)->get()->getRowArray() ?: ['player_id' => $playerId, 'current_score' => (int) $this->settings()['initial_score'], 'suspended_until' => null];
    }

    public function score(int $playerId): int
    {
        return (int) ($this->ensureScore($playerId)['current_score'] ?? $this->settings()['initial_score']);
    }

    public function profile(int $playerId): array
    {
        $db = $this->db();
        $settings = $this->settings();
        if (! $db->tableExists('player_reputation_scores') || ! $db->tableExists('player_reputation_movements')) return ['score' => (int) $settings['initial_score'], 'level' => $this->levelForScore((int) $settings['initial_score']), 'position' => null, 'attended' => 0, 'absent' => 0, 'matches_played' => 0, 'attendance_percentage' => null, 'suspended_until' => null, 'movements' => [], 'ranking_enabled' => (int) $settings['public_ranking_enabled'] === 1, 'restriction' => ['suspended' => false, 'suspended_until' => null, 'can_join_open_match' => true, 'requires_advance_payment' => false]];
        $scoreRow = $this->ensureScore($playerId);
        $score = (int) ($scoreRow['current_score'] ?? $settings['initial_score']);
        $stats = $db->table('player_match_participants')->select("SUM(CASE WHEN attendance_status = 'attended' THEN 1 ELSE 0 END) AS attended, SUM(CASE WHEN attendance_status = 'absent' THEN 1 ELSE 0 END) AS absent", false)->where('player_id', $playerId)->get()->getRowArray() ?: [];
        $attended = (int) ($stats['attended'] ?? 0);
        $absent = (int) ($stats['absent'] ?? 0);
        $decided = $attended + $absent;
        $ranking = $this->ranking();
        $position = null;
        foreach ($ranking as $index => $row) if ((int) $row['id'] === $playerId) { $position = $index + 1; break; }
        return [
            'score' => $score,
            'level' => $this->levelForScore($score),
            'position' => $position,
            'attended' => $attended,
            'absent' => $absent,
            'matches_played' => $attended,
            'attendance_percentage' => $decided > 0 ? round(($attended / $decided) * 100, 1) : null,
            'suspended_until' => $scoreRow['suspended_until'] ?? null,
            'movements' => $db->table('player_reputation_movements')->where('player_id', $playerId)->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->get(100)->getResultArray(),
            'ranking_enabled' => (int) $settings['public_ranking_enabled'] === 1,
            'restriction' => $this->restriction($playerId, $scoreRow),
        ];
    }

    /** Devuelve únicamente datos seguros para el perfil público del jugador. */
    public function publicSummary(int $playerId): array
    {
        $settings = $this->settings();
        $profile = $this->profile($playerId);
        $db = $this->db();
        $stats = $db->table('player_match_participants p')
            ->select("SUM(CASE WHEN p.attendance_status = 'attended' THEN 1 ELSE 0 END) AS attended, SUM(CASE WHEN p.attendance_status IN ('attended', 'absent') THEN 1 ELSE 0 END) AS decided", false)
            ->where('p.player_id', $playerId)
            ->get()->getRowArray() ?: [];
        $attended = (int) ($stats['attended'] ?? 0);
        $decided = (int) ($stats['decided'] ?? 0);
        $organized = $db->table('player_matches m')
            ->join('bookings b', 'b.id = m.booking_id')
            ->where('m.organizer_player_id', $playerId)
            ->where('m.status !=', 'cancelled')
            ->where('b.annulled', 0)
            ->where('b.date <', date('Y-m-d'))
            ->countAllResults();
        $completed = $db->table('player_match_participants p')
            ->join('player_matches m', 'm.id = p.match_id')
            ->join('bookings b', 'b.id = m.booking_id')
            ->where('p.player_id', $playerId)
            ->whereIn('p.attendance_status', ['attended', 'absent'])
            ->where('m.status !=', 'cancelled')
            ->where('b.annulled', 0)
            ->countAllResults();

        return [
            'enabled' => (int) $settings['enabled'] === 1,
            'ranking_enabled' => (int) $settings['public_ranking_enabled'] === 1,
            'score' => (int) ($profile['score'] ?? $settings['initial_score']),
            'level' => $profile['level'] ?? ['name' => 'Sin nivel', 'color' => 'secondary'],
            'position' => $profile['position'] ?? null,
            'matches_played' => $attended,
            'organized_matches' => (int) $organized,
            'completed_matches' => (int) $completed,
            'attendance_percentage' => $decided > 0 ? round(($attended / $decided) * 100, 1) : null,
        ];
    }

    public function ranking(): array
    {
        $settings = $this->settings();
        if (! $this->db()->tableExists('player_reputation_scores')) return [];
        return $this->db()->table('player_accounts p')
            ->select("p.id, p.first_name, p.last_name, COALESCE(r.current_score, {$this->db()->escape((int) $settings['initial_score'])}) AS score, SUM(CASE WHEN mp.attendance_status = 'attended' THEN 1 ELSE 0 END) AS attended, SUM(CASE WHEN mp.attendance_status IN ('attended', 'absent') THEN 1 ELSE 0 END) AS decided", false)
            ->join('player_reputation_scores r', 'r.player_id = p.id', 'left')
            ->join('player_match_participants mp', 'mp.player_id = p.id', 'left')
            ->where('p.status', 'active')->groupBy('p.id, p.first_name, p.last_name, r.current_score')->orderBy('score', 'DESC')->orderBy('attended', 'DESC')->orderBy('p.first_name', 'ASC')->get()->getResultArray();
    }

    public function restriction(int $playerId, ?array $scoreRow = null): array
    {
        $settings = $this->settings();
        $scoreRow = $scoreRow ?: $this->ensureScore($playerId);
        $suspended = ! empty($scoreRow['suspended_until']) && strtotime($scoreRow['suspended_until']) > time();
        return [
            'suspended' => $suspended,
            'suspended_until' => $suspended ? $scoreRow['suspended_until'] : null,
            'can_join_open_match' => ! ((int) $settings['open_match_restriction_enabled'] === 1 && (int) $scoreRow['current_score'] < (int) $settings['min_score_open_match']) && ! $suspended,
            'requires_advance_payment' => (int) $settings['advance_payment_restriction_enabled'] === 1 && (int) $scoreRow['current_score'] < (int) $settings['min_score_without_advance_payment'],
        ];
    }

    public function joinRestriction(int $playerId, string $paymentMode): ?string
    {
        if ((int) $this->settings()['enabled'] !== 1) return null;
        $restriction = $this->restriction($playerId);
        if (! $restriction['can_join_open_match']) return 'Tu puntaje de reputación no permite participar temporalmente en partidos abiertos.';
        if ($restriction['requires_advance_payment'] && $paymentMode !== PlayerMatchPaymentService::SPLIT) return 'Por tu puntaje de reputación, necesitás participar con pago anticipado mediante Mercado Pago.';
        return null;
    }

    public function cancellationPoints(int $matchId, ?int $now = null): array
    {
        $settings = $this->settings();
        $match = $this->db()->table('player_matches m')->select('m.status, b.annulled, b.date, b.time_from')->join('bookings b', 'b.id = m.booking_id')->where('m.id', $matchId)->get()->getRowArray();
        if (! $this->isScorableMatch($match)) return ['points' => 0, 'type' => 'cancelled', 'label' => 'Sin penalización'];
        $seconds = strtotime($match['date'] . ' ' . $match['time_from']) - ($now ?: time());
        $minutes = max(0, (int) floor($seconds / 60));
        return $this->cancellationRule($minutes, $settings);
    }

    public function cancellationRule(int $minutes, ?array $settings = null): array
    {
        $settings = $settings ?: $this->settings();
        $minutes = max(0, $minutes);
        if ($minutes >= (int) $settings['cancel_24_hours_min']) return ['points' => (int) $settings['cancel_24_hours_points'], 'type' => 'cancel_24_hours', 'label' => 'Cancelación con 24 horas o más de anticipación'];
        if ($minutes >= (int) $settings['cancel_2_hours_min']) return ['points' => (int) $settings['cancel_2_hours_points'], 'type' => 'cancel_2_hours', 'label' => 'Cancelación entre 2 y 24 horas antes'];
        if ($minutes >= (int) $settings['cancel_30_minutes_min']) return ['points' => (int) $settings['cancel_30_minutes_points'], 'type' => 'cancel_30_minutes', 'label' => 'Cancelación entre 30 minutos y 2 horas antes'];
        return ['points' => (int) $settings['cancel_under_30_points'], 'type' => 'cancel_under_30', 'label' => 'Cancelación con menos de 30 minutos'];
    }

    public function applyCancellation(int $playerId, int $matchId): bool
    {
        if ((int) $this->settings()['enabled'] !== 1) return false;
        $match = $this->db()->table('player_matches m')->select('m.status, b.annulled, b.date, b.time_from')->join('bookings b', 'b.id = m.booking_id')->where('m.id', $matchId)->get()->getRowArray();
        if (! $this->isScorableMatch($match)) return false;
        $movement = $this->cancellationPoints($matchId);
        return $this->applyMovement($playerId, $matchId, $movement['type'], (int) $movement['points'], $movement['label'], 'automatic', null, 'cancel:' . $matchId . ':' . $playerId);
    }

    public function recordAttendance(int $matchId, array $statuses, int $adminId): array
    {
        $db = $this->db();
        $rows = $db->table('player_match_participants')->where('match_id', $matchId)->whereIn('status', ['confirmed', 'payment_pending'])->get()->getResultArray();
        $settings = $this->settings();
        $match = $db->table('player_matches m')->select('m.status, b.annulled, b.date, b.time_from')->join('bookings b', 'b.id = m.booking_id')->where('m.id', $matchId)->get()->getRowArray();
        $canScore = $this->isScorableMatch($match);
        $now = date('Y-m-d H:i:s');
        $attended = 0; $absent = 0;
        $db->transStart();
        foreach ($rows as $row) {
            $status = ($statuses[(int) $row['id']] ?? $statuses[(int) $row['player_id']] ?? '') === self::ATTENDED ? self::ATTENDED : self::ABSENT;
            if ($status === self::ATTENDED) $attended++; else $absent++;
            $old = (string) ($row['attendance_status'] ?? 'pending');
            $db->table('player_match_participants')->where('id', (int) $row['id'])->update(['attendance_status' => $status, 'attendance_confirmed_at' => $now, 'attendance_confirmed_by' => $adminId, 'updated_at' => $now]);
            if ((int) $settings['enabled'] !== 1 || ! $canScore) continue;
            $newPoints = $status === self::ATTENDED ? (int) $settings['attendance_points'] : (int) $settings['no_show_points'];
            if ($old === $status) continue;
            $key = $old === 'pending' ? 'attendance:' . $matchId . ':' . (int) $row['player_id'] : 'attendance-correction:' . $matchId . ':' . (int) $row['player_id'] . ':' . time();
            $reason = $status === self::ATTENDED ? 'Asistencia confirmada por el administrador.' : 'Inasistencia confirmada por el administrador.';
            if ($old !== 'pending') {
                $originalKey = 'attendance:' . $matchId . ':' . (int) $row['player_id'];
                $originalMovement = $db->table('player_reputation_movements')->where('idempotency_key', $originalKey)->get()->getRowArray();
                $oldPoints = $originalMovement ? (int) $originalMovement['points'] : ($old === self::ATTENDED ? (int) $settings['attendance_points'] : (int) $settings['no_show_points']);
                $newPoints -= $oldPoints;
                $reason = 'Corrección administrativa de asistencia: ' . strtolower($status) . '.';
            }
            $this->applyMovementInTransaction($db, (int) $row['player_id'], $matchId, $status === self::ATTENDED ? 'attendance' : 'no_show', $newPoints, $reason, $old === 'pending' ? 'automatic' : 'manual', $old === 'pending' ? null : $adminId, $key);
        }
        $db->transComplete();
        return ['ok' => $db->transStatus() !== false, 'attended' => $attended, 'absent' => $absent];
    }

    public function adjust(int $playerId, int $points, string $reason, int $adminId): bool
    {
        $reason = trim($reason);
        if ($reason === '' || $points === 0) return false;
        return $this->applyMovement($playerId, null, 'manual_adjustment', $points, $reason, 'manual', $adminId, 'manual:' . bin2hex(random_bytes(12)));
    }

    public function saveConfiguration(array $input): array
    {
        $settings = $this->settings();
        $data = [];
        foreach (['enabled', 'public_ranking_enabled', 'advance_payment_restriction_enabled', 'open_match_restriction_enabled', 'suspension_enabled'] as $key) $data[$key] = ! empty($input[$key]) ? 1 : 0;
        foreach (['initial_score', 'min_score', 'max_score', 'cancel_24_hours_points', 'cancel_24_hours_min', 'cancel_2_hours_points', 'cancel_2_hours_min', 'cancel_30_minutes_points', 'cancel_30_minutes_min', 'cancel_under_30_points', 'no_show_points', 'attendance_points', 'min_score_without_advance_payment', 'min_score_open_match', 'suspension_days'] as $key) $data[$key] = (int) ($input[$key] ?? $settings[$key]);
        if ($data['min_score'] < 0 || $data['max_score'] <= $data['min_score'] || $data['initial_score'] < $data['min_score'] || $data['initial_score'] > $data['max_score']) return ['ok' => false, 'message' => 'Los puntajes mínimo, máximo e inicial no son consistentes.'];
        if ($data['min_score_without_advance_payment'] < $data['min_score'] || $data['min_score_without_advance_payment'] > $data['max_score'] || $data['min_score_open_match'] < $data['min_score'] || $data['min_score_open_match'] > $data['max_score'] || $data['suspension_days'] < 1) return ['ok' => false, 'message' => 'Las restricciones deben usar puntajes dentro del rango y una suspensión mayor a cero días.'];
        if ($data['cancel_24_hours_min'] <= $data['cancel_2_hours_min'] || $data['cancel_2_hours_min'] <= $data['cancel_30_minutes_min'] || $data['cancel_30_minutes_min'] < 1) return ['ok' => false, 'message' => 'Los plazos de cancelación deben estar ordenados y ser mayores que cero.'];
        if ($data['cancel_24_hours_points'] > 0 || $data['cancel_2_hours_points'] > 0 || $data['cancel_30_minutes_points'] > 0 || $data['cancel_under_30_points'] > 0 || $data['no_show_points'] > 0 || $data['attendance_points'] < 0) return ['ok' => false, 'message' => 'Las penalizaciones no pueden sumar puntos y la asistencia no puede restarlos.'];
        $this->db()->table('player_reputation_settings')->where('id', 1)->update(array_merge($data, ['updated_at' => date('Y-m-d H:i:s')]));
        return ['ok' => true, 'message' => 'Configuración de reputación guardada.'];
    }

    public function saveLevels(array $names, array $mins, array $maxes, array $colors): array
    {
        $rows = [];
        foreach ($names as $index => $name) {
            $label = trim((string) $name);
            $min = (int) ($mins[$index] ?? 0);
            $max = (int) ($maxes[$index] ?? 0);
            $color = trim((string) ($colors[$index] ?? 'secondary'));
            if ($label === '' || $min < 0 || $max < $min || ! in_array($color, ['success', 'info', 'warning', 'orange', 'danger', 'secondary'], true)) return ['ok' => false, 'message' => 'Revisá los niveles: nombre, rango y color deben ser válidos.'];
            $rows[] = ['name' => $label, 'min_score' => $min, 'max_score' => $max, 'color' => $color, 'sort_order' => count($rows) + 1, 'updated_at' => date('Y-m-d H:i:s')];
        }
        usort($rows, static fn (array $a, array $b): int => $a['min_score'] <=> $b['min_score']);
        for ($index = 1; $index < count($rows); $index++) {
            if ($rows[$index]['min_score'] <= $rows[$index - 1]['max_score']) return ['ok' => false, 'message' => 'Los rangos de reputación no pueden superponerse.'];
            if ($rows[$index]['min_score'] !== $rows[$index - 1]['max_score'] + 1) return ['ok' => false, 'message' => 'Los niveles deben cubrir todos los puntajes sin dejar intervalos vacíos.'];
        }
        $settings = $this->settings();
        if ($rows === [] || $rows[0]['min_score'] > (int) $settings['min_score'] || $rows[count($rows) - 1]['max_score'] < (int) $settings['max_score']) return ['ok' => false, 'message' => 'Los niveles deben cubrir todo el rango de puntaje configurado.'];
        foreach ($rows as $index => &$row) $row['sort_order'] = $index + 1;
        unset($row);
        $db = $this->db();
        $db->transStart();
        $db->table('player_reputation_levels')->truncate();
        $db->table('player_reputation_levels')->insertBatch($rows);
        $db->transComplete();
        return ['ok' => $db->transStatus() !== false, 'message' => $db->transStatus() !== false ? 'Niveles de reputación guardados.' : 'No se pudieron guardar los niveles.'];
    }

    private function applyMovement(int $playerId, ?int $matchId, string $type, int $points, string $reason, string $source, ?int $adminId, string $key): bool
    {
        $db = $this->db();
        $db->transStart();
        $result = $this->applyMovementInTransaction($db, $playerId, $matchId, $type, $points, $reason, $source, $adminId, $key);
        $db->transComplete();
        return $result && $db->transStatus() !== false;
    }

    public function scoreAfter(int $current, int $points, ?array $settings = null): int
    {
        $settings = $settings ?: $this->settings();
        return max((int) $settings['min_score'], min((int) $settings['max_score'], $current + $points));
    }

    private function isScorableMatch(?array $match): bool
    {
        if (! $match || (int) ($match['annulled'] ?? 0) === 1 || ($match['status'] ?? '') === 'cancelled') return false;
        $matchStart = strtotime(($match['date'] ?? '') . ' ' . ($match['time_from'] ?? ''));
        $implementedAt = strtotime((string) ($this->settings()['implementation_started_at'] ?? ''));
        return $matchStart !== false && ($implementedAt === false || $matchStart >= $implementedAt);
    }

    private function applyMovementInTransaction(BaseConnection $db, int $playerId, ?int $matchId, string $type, int $points, string $reason, string $source, ?int $adminId, string $key): bool
    {
        if ($key !== '' && $db->table('player_reputation_movements')->where('idempotency_key', $key)->get()->getRowArray()) return false;
        $settings = $this->settings();
        $this->ensureScore($playerId, $db);
        $scoreTable = $db->protectIdentifiers('player_reputation_scores', true);
        $scoreRow = $db->query('SELECT * FROM ' . $scoreTable . ' WHERE player_id = ? FOR UPDATE', [$playerId])->getRowArray() ?: $this->ensureScore($playerId, $db);
        $previous = (int) ($scoreRow['current_score'] ?? $settings['initial_score']);
        $resulting = $this->scoreAfter($previous, $points, $settings);
        $now = date('Y-m-d H:i:s');
        $movement = ['player_id' => $playerId, 'match_id' => $matchId, 'movement_type' => $type, 'reason' => $reason, 'previous_score' => $previous, 'points' => $resulting - $previous, 'resulting_score' => $resulting, 'source' => $source, 'admin_id' => $adminId, 'idempotency_key' => $key, 'created_at' => $now];
        $movementBuilder = $db->table('player_reputation_movements');
        $inserted = $movementBuilder->ignore(true)->insert($movement);
        if (! $inserted || $db->affectedRows() < 1) return false;
        $db->table('player_reputation_scores')->where('player_id', $playerId)->update(['current_score' => $resulting, 'updated_at' => $now]);
        if ((int) $settings['suspension_enabled'] === 1 && $resulting < (int) $settings['min_score_open_match']) {
            $db->table('player_reputation_scores')->where('player_id', $playerId)->update(['suspended_until' => date('Y-m-d H:i:s', time() + max(1, (int) $settings['suspension_days']) * 86400)]);
        } elseif ($resulting >= (int) $settings['min_score_open_match']) {
            $db->table('player_reputation_scores')->where('player_id', $playerId)->update(['suspended_until' => null]);
        }
        return true;
    }
}
