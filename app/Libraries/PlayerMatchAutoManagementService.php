<?php

namespace App\Libraries;

use App\Models\PlayerAccountsModel;
use App\Models\PlayerMatchParticipantsModel;
use App\Models\PlayerMatchesModel;

/**
 * Reglas centrales para completar, avisar y cancelar partidos abiertos.
 * Todas las decisiones se basan en la hora local configurada para el complejo.
 */
class PlayerMatchAutoManagementService
{
    private $db;
    private $timezone;

    public function __construct()
    {
        $this->db = \Config\Database::connect();
        $this->timezone = new \DateTimeZone((string) (config('App')->appTimezone ?? 'America/Argentina/Buenos_Aires'));
    }

    public function available(): bool
    {
        return $this->db->tableExists('player_match_settings')
            && $this->db->tableExists('player_matches')
            && $this->db->tableExists('player_match_auto_events');
    }

    public function completionStatus(int $confirmedPlayers, int $minimumPlayers, int $missingTolerance = 0): string
    {
        $confirmedPlayers = max(0, $confirmedPlayers);
        $minimumPlayers = max(0, $minimumPlayers);
        $missingTolerance = max(0, $missingTolerance);
        if ($confirmedPlayers >= $minimumPlayers) return 'complete';
        return ($minimumPlayers - $confirmedPlayers) <= $missingTolerance ? 'tolerated' : 'incomplete';
    }

    public function generalSettings(): array
    {
        $defaults = $this->defaultSettings();
        if (! $this->db->tableExists('player_match_settings')) return $defaults;
        $row = $this->db->table('player_match_settings')->where('id', 1)->get()->getRowArray() ?: [];
        return $this->normalizeSettings(array_merge($defaults, $row));
    }

    public function settingsForMatch(int $matchId): array
    {
        $serviceId = 0;
        if ($this->db->tableExists('player_matches')) {
            $row = $this->db->table('player_matches m')
                ->select('s.id AS service_id')
                ->join('bookings b', 'b.id = m.booking_id', 'left')
                ->join('fields f', 'f.id = b.id_field', 'left')
                ->join('services s', 's.code = f.service_type', 'left')
                ->where('m.id', $matchId)->get()->getRowArray();
            $serviceId = (int) ($row['service_id'] ?? 0);
        }
        return $this->settingsForService($serviceId);
    }

    public function settingsForService(int $serviceId): array
    {
        $settings = $this->generalSettings();
        if ($serviceId <= 0 || ! $this->db->tableExists('player_service_match_settings')) return $settings;
        $override = $this->db->table('player_service_match_settings')->where('service_id', $serviceId)->get()->getRowArray() ?: [];
        foreach ($this->overrideKeys() as $key) {
            if (array_key_exists($key, $override) && $override[$key] !== null && $override[$key] !== '') $settings[$key] = (int) $override[$key];
        }
        return $this->normalizeSettings($settings);
    }

    public function snapshot(int $matchId): ?array
    {
        if ($matchId <= 0 || ! $this->db->tableExists('player_matches')) return null;
        $match = $this->db->table('player_matches m')
            ->select('m.*, b.date, b.time_from, b.time_until, b.annulled, b.payment AS booking_payment, b.parcial AS booking_partial, f.name AS field_name, s.id AS service_id, s.name AS service_name, s.code AS service_code, o.first_name AS organizer_first_name, o.last_name AS organizer_last_name, o.email AS organizer_email')
            ->join('bookings b', 'b.id = m.booking_id', 'left')
            ->join('fields f', 'f.id = b.id_field', 'left')
            ->join('services s', 's.code = f.service_type', 'left')
            ->join('player_accounts o', 'o.id = m.organizer_player_id', 'left')
            ->where('m.id', $matchId)->get()->getRowArray();
        if (! $match) return null;

        $participantCount = 0;
        $participantRows = 0;
        if ($this->db->tableExists('player_match_participants')) {
            $count = $this->db->table('player_match_participants')
                ->select("COUNT(DISTINCT CASE WHEN status = 'confirmed' THEN player_id END) AS confirmed_count, COUNT(*) AS row_count", false)
                ->where('match_id', $matchId)->get()->getRowArray() ?: [];
            $participantCount = (int) ($count['confirmed_count'] ?? 0);
            $participantRows = (int) ($count['row_count'] ?? 0);
        }
        if ($participantRows === 0) $participantCount = (int) ($match['confirmed_players'] ?? 0);
        $minimum = max(2, (int) ($match['minimum_players'] ?? $match['max_starters'] ?? 2));
        $settings = $this->settingsForMatch($matchId);
        $start = $this->matchStart($match);
        $warningAt = $start ? $start->modify('-' . (int) $settings['auto_cancel_warning_minutes'] . ' minutes') : null;
        $cancelAt = $start ? $start->modify('-' . (int) $settings['auto_cancel_deadline_minutes'] . ' minutes') : null;
        $now = new \DateTimeImmutable('now', $this->timezone);
        $missing = max(0, $minimum - $participantCount);
        $match['minimum_players'] = $minimum;
        $match['confirmed_count'] = $participantCount;
        $match['missing_players'] = $missing;
        $completionStatus = $this->completionStatus($participantCount, $minimum, (int) $settings['auto_cancel_missing_tolerance']);
        $match['completion_status'] = $completionStatus;
        $match['is_complete'] = $completionStatus === 'complete';
        $match['is_tolerated'] = $completionStatus === 'tolerated';
        $match['settings'] = $settings;
        $match['start_at'] = $start;
        $match['warning_at'] = $warningAt;
        $match['cancel_at'] = $cancelAt;
        $match['seconds_to_cancel'] = $cancelAt ? $cancelAt->getTimestamp() - $now->getTimestamp() : null;
        return $match;
    }

    public function canPublish(int $organizerId, ?string &$message = null): bool
    {
        $settings = $this->generalSettings();
        if (empty($settings['auto_cancel_enabled']) || $organizerId <= 0 || (int) $settings['auto_cancel_max_incomplete_per_organizer'] <= 0) return true;
        $count = $this->db->table('player_matches')
            ->where('organizer_player_id', $organizerId)
            ->where('status', 'open')
            ->where('confirmed_players < minimum_players', null, false)
            ->countAllResults();
        if ((int) $count >= (int) $settings['auto_cancel_max_incomplete_per_organizer']) {
            $message = 'Ya tenés el máximo de partidos incompletos permitidos. Completá o cerrá uno antes de publicar otro.';
            return false;
        }
        return true;
    }

    public function confirmOrganizer(int $matchId, int $playerId): array
    {
        $snapshot = $this->snapshot($matchId);
        if (! $snapshot) return ['ok' => false, 'message' => 'No encontramos el partido.'];
        if ((int) ($snapshot['organizer_player_id'] ?? 0) !== $playerId) return ['ok' => false, 'message' => 'Solo el organizador puede confirmar este partido.'];
        if (empty($snapshot['settings']['auto_cancel_enabled']) || empty($snapshot['settings']['auto_cancel_allow_organizer_confirmation'])) return ['ok' => false, 'message' => 'La confirmación manual no está habilitada.'];
        if (($snapshot['status'] ?? '') !== 'open' || ! empty($snapshot['manual_completion_confirmed'])) return ['ok' => false, 'message' => 'El partido ya no admite una confirmación manual.'];
        if ($snapshot['cancel_at'] && $snapshot['cancel_at']->getTimestamp() <= time()) return ['ok' => false, 'message' => 'Ya pasó el plazo para confirmar manualmente el partido.'];
        if (! empty($snapshot['is_complete']) || ! empty($snapshot['is_tolerated'])) return ['ok' => false, 'message' => 'El partido ya cumple la cantidad permitida de jugadores.'];
        $now = date('Y-m-d H:i:s');
        $updated = $this->db->table('player_matches')->where('id', $matchId)->where('status', 'open')->where('manual_completion_confirmed', 0)->update([
            'manual_completion_confirmed' => 1,
            'manual_completion_confirmed_at' => $now,
            'manual_completion_confirmed_by' => null,
            'auto_cancel_state' => 'confirmed_manual',
            'auto_cancel_reason' => 'Confirmación manual del organizador: asume el compromiso de mantener la reserva y cubrir el importe pendiente.',
            'updated_at' => $now,
        ]);
        if (! $updated) return ['ok' => false, 'message' => 'El partido cambió mientras se confirmaba. Actualizá la página e intentá nuevamente.'];
        $this->announce($snapshot, 'manual', 'El organizador confirmó manualmente que mantiene la reserva y asume el compromiso de completar el grupo y cubrir el importe pendiente.', true);
        return ['ok' => true];
    }

    public function keepManually(int $matchId, int $adminId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') return ['ok' => false, 'message' => 'Indicá el motivo por el que se mantiene el partido.'];
        $snapshot = $this->snapshot($matchId);
        if (! $snapshot) return ['ok' => false, 'message' => 'No encontramos el partido.'];
        $now = date('Y-m-d H:i:s');
        $updated = $this->db->table('player_matches')->where('id', $matchId)->whereIn('status', ['open', 'closed'])->update([
            'manual_completion_confirmed' => 1,
            'manual_completion_confirmed_at' => $now,
            'manual_completion_confirmed_by' => $adminId > 0 ? $adminId : null,
            'auto_cancel_state' => 'confirmed_manual',
            'auto_cancel_reason' => 'Confirmación manual de administración: ' . $reason,
            'updated_at' => $now,
        ]);
        if (! $updated) return ['ok' => false, 'message' => 'No pudimos mantener el partido.'];
        $this->announce($snapshot, 'manual', 'Administración confirmó que mantiene el partido. Motivo: ' . $reason, true);
        return ['ok' => true];
    }

    public function cancelManually(int $matchId, int $adminId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') return ['ok' => false, 'message' => 'Indicá el motivo de la cancelación.'];
        $cancelled = $this->cancelMatch($matchId, 'Cancelación manual de administración: ' . $reason, false);
        if (! $cancelled) return ['ok' => false, 'message' => 'El partido ya fue cancelado o no se puede cancelar.'];
        return ['ok' => true];
    }

    public function processPending(int $limit = 100): array
    {
        $result = ['checked' => 0, 'warned' => 0, 'completed' => 0, 'cancelled' => 0, 'attention' => 0, 'refunds' => 0];
        if (! $this->available()) return $result;
        $ids = $this->db->table('player_matches m')->select('m.id')
            ->join('bookings b', 'b.id = m.booking_id', 'left')
            ->where('m.status', 'open')->where('b.annulled', 0)->where('b.date >=', date('Y-m-d', strtotime('-1 day')))
            ->orderBy('b.date', 'ASC')->orderBy('b.time_from', 'ASC')->get(max(1, min(250, $limit)))->getResultArray();
        foreach ($ids as $row) {
            $result['checked']++;
            try {
                $outcome = $this->processOne((int) $row['id']);
            } catch (\Throwable $exception) {
                $outcome = [];
                $this->db->table('player_matches')->where('id', (int) $row['id'])->update(['auto_cancel_last_error' => 'No se pudo procesar el estado automático.', 'updated_at' => date('Y-m-d H:i:s')]);
                log_message('error', 'Proceso automático de partido #' . (int) $row['id'] . ': ' . $exception->getMessage());
            }
            if (! empty($outcome['warned'])) $result['warned']++;
            if (! empty($outcome['completed'])) $result['completed']++;
            if (! empty($outcome['cancelled'])) $result['cancelled']++;
            if (! empty($outcome['attention'])) $result['attention']++;
        }
        if ($this->db->tableExists('player_match_auto_refunds')) $result['refunds'] = (new PlayerMatchRefundService())->processPending()['refunded'];
        return $result;
    }

    public function processOne(int $matchId): array
    {
        $snapshot = $this->snapshot($matchId);
        if (! $snapshot || ($snapshot['status'] ?? '') !== 'open' || empty($snapshot['settings']['auto_cancel_enabled'])) return [];
        $state = (string) ($snapshot['auto_cancel_state'] ?? 'pending');
        if (! empty($snapshot['manual_completion_confirmed']) || $state === 'confirmed_manual') return [];

        if (! empty($snapshot['is_complete']) || ! empty($snapshot['is_tolerated'])) {
            $changed = $this->setState($matchId, 'complete');
            if ($changed && ! empty($snapshot['settings']['auto_cancel_send_completion_email'])) {
                $this->announceOnce($snapshot, 'completed', 'El partido alcanzó la cantidad necesaria de jugadores.', 'completed');
            }
            return $changed ? ['completed' => true] : [];
        }

        if ($state === 'complete') {
            $changed = $this->setState($matchId, 'attention');
            if ($changed) {
                $this->announce($snapshot, 'attention', 'El partido volvió a quedar incompleto después de haberse completado. Revisá la situación antes de mantenerlo o cancelarlo.', true);
                return ['attention' => true];
            }
            return [];
        }

        $now = new \DateTimeImmutable('now', $this->timezone);
        if ($snapshot['cancel_at'] && $now >= $snapshot['cancel_at']) {
            if ($this->cancelMatch($matchId, 'Cancelación automática: no alcanzó la cantidad mínima de jugadores dentro del plazo configurado.')) return ['cancelled' => true];
            return [];
        }
        if ($snapshot['warning_at'] && $now >= $snapshot['warning_at'] && (! $snapshot['cancel_at'] || $now < $snapshot['cancel_at'])) {
            $claimed = $this->claimEvent($matchId, 'warning');
            if ($claimed) {
                $this->setState($matchId, 'warning_sent');
                $this->db->table('player_matches')->where('id', $matchId)->update(['auto_cancel_warning_sent_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
                $this->announce($snapshot, 'warning', 'Todavía faltan ' . $snapshot['missing_players'] . ' jugador' . ((int) $snapshot['missing_players'] === 1 ? '' : 'es') . '. Tenés hasta el plazo configurado para completar el grupo.', true);
                $this->finishEvent($matchId, 'warning');
                return ['warned' => true];
            }
        }
        return [];
    }

    public function cancelMatch(int $matchId, string $reason, bool $automatic = true): bool
    {
        $snapshot = $this->snapshot($matchId);
        if (! $snapshot) return false;
        $db = $this->db;
        $now = date('Y-m-d H:i:s');
        $db->transStart();
        $locked = $db->query('SELECT * FROM player_matches WHERE id = ? FOR UPDATE', [$matchId])->getRowArray();
        if (! $locked || ! in_array((string) ($locked['status'] ?? ''), $automatic ? ['open'] : ['open', 'closed'], true) || (string) ($locked['auto_cancel_state'] ?? '') === 'cancelled') {
            $db->transRollback();
            return false;
        }
        if ($automatic) {
            if ((int) ($locked['manual_completion_confirmed'] ?? 0) === 1 || empty($this->settingsForMatch($matchId)['auto_cancel_enabled'])) {
                $db->transRollback();
                return false;
            }
            $countRow = $db->table('player_match_participants')->select("COUNT(DISTINCT CASE WHEN status = 'confirmed' THEN player_id END) AS confirmed_count", false)->where('match_id', $matchId)->get()->getRowArray() ?: [];
            $confirmedNow = (int) ($countRow['confirmed_count'] ?? 0);
            if ($confirmedNow === 0) $confirmedNow = (int) ($locked['confirmed_players'] ?? 0);
            $minimumNow = max(2, (int) ($locked['minimum_players'] ?? $locked['max_starters'] ?? 2));
            $toleranceNow = (int) ($this->settingsForMatch($matchId)['auto_cancel_missing_tolerance'] ?? 0);
            if ($confirmedNow >= $minimumNow || ($minimumNow - $confirmedNow) <= $toleranceNow) {
                $db->transRollback();
                return false;
            }
        }
        $db->table('player_matches')->where('id', $matchId)->update([
            'status' => 'cancelled', 'auto_cancel_state' => 'cancelled', 'auto_cancel_cancelled_at' => $now,
            'auto_cancel_reason' => trim($reason), 'updated_at' => $now,
        ]);

        $booking = $db->table('bookings')->where('id', (int) $locked['booking_id'])->get()->getRowArray() ?: [];
        $hasDeposit = (float) ($booking['payment'] ?? 0) > 0 || (float) ($booking['parcial'] ?? 0) > 0;
        $protectedReservation = (string) ($locked['payment_mode'] ?? '') === PlayerMatchPaymentService::ORGANIZER_DEPOSIT || $hasDeposit;
        if (! $protectedReservation && ! empty($booking)) {
            $db->table('bookings')->where('id', (int) $locked['booking_id'])->update(['annulled' => 1]);
            if ($db->tableExists('booking_slots')) $db->table('booking_slots')->where('booking_id', (int) $locked['booking_id'])->where('active', 1)->update(['active' => 0, 'status' => 'cancelled']);
        }
        $db->transComplete();
        if ($db->transStatus() === false) return false;

        (new PlayerMatchRefundService())->queueForCancelledMatch($matchId);
        $this->announceOnce($snapshot, 'cancelled', trim($reason), 'cancelled');
        return true;
    }

    private function announceOnce(array $snapshot, string $event, string $message, string $emailType): void
    {
        if (! $this->claimEvent((int) $snapshot['id'], $event)) return;
        $this->announce($snapshot, $emailType, $message, true);
        $this->finishEvent((int) $snapshot['id'], $event);
    }

    private function announce(array $snapshot, string $type, string $message, bool $sendEmail): void
    {
        $matchId = (int) $snapshot['id'];
        (new PlayerMatchChatService())->sendAdminMessage($matchId, 0, '[Aviso automático] ' . $message, false);
        $notification = new PlayerNotificationService();
        $email = new PlayerEmailService();
        $recipients = $this->recipients($matchId);
        foreach ($recipients as $recipient) {
            $notification->create((int) $recipient['id'], 'match_auto_management', 'Actualización del partido', $message, 'app/partidos/detalle/' . $matchId);
            if ($sendEmail && $this->emailEnabledFor($snapshot, $type)) $email->sendMatchAutoNotice($recipient, $snapshot, $type === 'attention' || $type === 'manual' ? 'warning' : $type, (int) ($snapshot['missing_players'] ?? 0), $snapshot['cancel_at'] ? $snapshot['cancel_at']->format('Y-m-d H:i:s') : '');
        }
        if ($sendEmail && $this->emailEnabledFor($snapshot, $type)) $email->sendAdminMatchAutoNotice($snapshot, $type === 'attention' || $type === 'manual' ? 'warning' : $type, (int) ($snapshot['missing_players'] ?? 0), $snapshot['cancel_at'] ? $snapshot['cancel_at']->format('Y-m-d H:i:s') : '');
    }

    private function recipients(int $matchId): array
    {
        $rows = [];
        if ($this->db->tableExists('player_match_participants')) {
            $rows = $this->db->table('player_match_participants mp')->select('a.id, a.first_name, a.last_name, a.email')->join('player_accounts a', 'a.id = mp.player_id')->where('mp.match_id', $matchId)->whereIn('mp.status', ['confirmed', 'payment_pending'])->get()->getResultArray();
        }
        $match = (new PlayerMatchesModel())->find($matchId);
        if ($match && (int) ($match['organizer_player_id'] ?? 0) > 0) {
            $organizer = (new PlayerAccountsModel())->find((int) $match['organizer_player_id']);
            if ($organizer) $rows[] = $organizer;
        }
        $unique = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            $key = $email !== '' ? 'email:' . $email : 'id:' . $id;
            if ($id > 0) $unique[$key] = $row;
        }
        return array_values($unique);
    }

    private function emailEnabledFor(array $snapshot, string $type): bool
    {
        $settings = $snapshot['settings'] ?? [];
        if ($type === 'warning' || $type === 'attention' || $type === 'manual') return ! empty($settings['auto_cancel_send_warning_email']);
        if ($type === 'completed') return ! empty($settings['auto_cancel_send_completion_email']);
        return ! empty($settings['auto_cancel_send_cancellation_email']);
    }

    private function claimEvent(int $matchId, string $event): bool
    {
        if (! $this->db->tableExists('player_match_auto_events')) return false;
        $now = date('Y-m-d H:i:s');
        $this->db->transStart();
        $this->db->table('player_match_auto_events')->ignore(true)->insert(['match_id' => $matchId, 'event_type' => $event, 'status' => 'pending', 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $row = $this->db->query('SELECT * FROM player_match_auto_events WHERE match_id = ? AND event_type = ? FOR UPDATE', [$matchId, $event])->getRowArray();
        $claimed = false;
        if ($row && ($row['status'] ?? '') !== 'sent' && (!(($row['status'] ?? '') === 'processing') || strtotime((string) ($row['updated_at'] ?? 'now')) <= strtotime('-10 minutes'))) {
            $claimed = (bool) $this->db->table('player_match_auto_events')->where('id', (int) $row['id'])->whereIn('status', ['pending', 'failed', 'processing'])->update(['status' => 'processing', 'attempts' => (int) ($row['attempts'] ?? 0) + 1, 'updated_at' => $now]);
        }
        $this->db->transComplete();
        return $claimed && $this->db->transStatus() !== false;
    }

    private function finishEvent(int $matchId, string $event, ?string $error = null): void
    {
        $this->db->table('player_match_auto_events')->where('match_id', $matchId)->where('event_type', $event)->update(['status' => 'sent', 'last_error' => $error, 'processed_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    }

    private function setState(int $matchId, string $state): bool
    {
        return (bool) $this->db->table('player_matches')->where('id', $matchId)->where('auto_cancel_state !=', 'cancelled')->update(['auto_cancel_state' => $state, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    private function matchStart(array $match): ?\DateTimeImmutable
    {
        $date = trim((string) ($match['date'] ?? ''));
        $time = substr(trim((string) ($match['time_from'] ?? '')), 0, 5);
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time, $this->timezone);
        return $start ?: null;
    }

    private function defaultSettings(): array
    {
        return ['auto_cancel_enabled' => 0, 'auto_cancel_warning_minutes' => 120, 'auto_cancel_deadline_minutes' => 60, 'auto_cancel_missing_tolerance' => 0, 'auto_cancel_max_incomplete_per_organizer' => 1, 'auto_cancel_allow_organizer_confirmation' => 1, 'auto_cancel_send_warning_email' => 1, 'auto_cancel_send_cancellation_email' => 1, 'auto_cancel_send_completion_email' => 1];
    }

    private function overrideKeys(): array
    {
        return array_keys($this->defaultSettings());
    }

    private function normalizeSettings(array $settings): array
    {
        foreach ($this->defaultSettings() as $key => $default) $settings[$key] = (int) ($settings[$key] ?? $default);
        $settings['auto_cancel_warning_minutes'] = max(1, $settings['auto_cancel_warning_minutes']);
        $settings['auto_cancel_deadline_minutes'] = max(1, min($settings['auto_cancel_warning_minutes'] - 1, $settings['auto_cancel_deadline_minutes']));
        $settings['auto_cancel_missing_tolerance'] = max(0, $settings['auto_cancel_missing_tolerance']);
        $settings['auto_cancel_max_incomplete_per_organizer'] = max(1, $settings['auto_cancel_max_incomplete_per_organizer']);
        return $settings;
    }
}
