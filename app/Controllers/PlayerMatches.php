<?php

namespace App\Controllers;

use App\Models\PlayerAccountsModel;
use App\Models\PlayerBookingLinksModel;
use App\Models\PlayerMatchParticipantsModel;
use App\Models\PlayerMatchRequestsModel;
use App\Models\PlayerMatchesModel;
use App\Libraries\PlayerEmailService;
use App\Libraries\PlayerNotificationService;
use CodeIgniter\HTTP\RedirectResponse;

class PlayerMatches extends BaseController
{
    private function player(): ?array
    {
        $id = (int) session()->get('player_id');
        return $id > 0 ? (new PlayerAccountsModel())->find($id) : null;
    }

    private function page(string $view, array $data = [])
    {
        return view('player/layout', array_merge(['contentView' => 'player/' . $view, 'player' => $this->player()], $data));
    }

    public function index()
    {
        $hasSportFilter = $this->request->getGet('deporte') !== null;
        $requestedSport = trim((string) $this->request->getGet('deporte'));
        $requestedDate = trim((string) $this->request->getGet('fecha'));
        $sport = $hasSportFilter ? $requestedSport : $this->favoriteSportCode();
        $date = $requestedDate !== '' ? $requestedDate : date('Y-m-d');
        return $this->page('matches', [
            'matches' => $this->publicMatches($sport, $date),
            'sports' => $this->sports(),
            'filters' => ['sport' => $sport, 'date' => $date, 'explicit' => $hasSportFilter || $requestedDate !== ''],
        ]);
    }

    public function create()
    {
        return $this->page('match_create', ['bookings' => $this->eligibleBookings(), 'settings' => $this->settings(), 'selectedBookingId' => (int) $this->request->getGet('booking_id')]);
    }

    public function detail(int $matchId)
    {
        $match = $this->match($matchId);
        if (! $match) return redirect()->to(base_url('app/partidos'))->with('player_msg', ['type' => 'error', 'body' => 'No encontramos ese partido.']);
        (new \App\Libraries\PlayerMatchPaymentService())->releaseExpiredHolds($matchId);
        $match = $this->match($matchId);
        $reputation = new \App\Libraries\PlayerReputationService();
        $chat = new \App\Libraries\PlayerMatchChatService();
        $playerId = (int) $this->player()['id'];
        $canChat = $chat->canPlayerAccess($matchId, $playerId);
        return $this->page('match_detail', ['match' => $match, 'participants' => $this->participants($matchId), 'request' => $this->requestFor($matchId), 'participant' => $this->participant($matchId, $playerId), 'pendingRequests' => $this->pendingForMatch($matchId), 'canChat' => $canChat, 'settings' => $this->settings(), 'reputation' => $reputation->profile($playerId), 'cancellationPreview' => $reputation->settings()['enabled'] ? $reputation->cancellationPoints($matchId) : null, 'autoManagement' => (new \App\Libraries\PlayerMatchAutoManagementService())->snapshot($matchId)]);
    }

    public function chat(int $matchId)
    {
        $playerId = (int) $this->player()['id'];
        $chat = new \App\Libraries\PlayerMatchChatService();
        if (! $chat->canPlayerAccess($matchId, $playerId)) return $this->response->setStatusCode(403)->setJSON(['error' => true, 'message' => 'No tenés acceso a este chat.']);
        $match = $this->match($matchId);
        $page = $chat->messagePage($matchId, (int) $this->request->getGet('antes'), (int) $this->request->getGet('despues'), (int) ($this->request->getGet('limite') ?: 50), trim((string) $this->request->getGet('cambios_desde')), (int) $this->request->getGet('alrededor'));
        $messages = $page['messages'];
        if ($match) foreach ($messages as &$chatMessage) $chatMessage['organizer_player_id'] = (int) ($match['organizer_player_id'] ?? 0);
        unset($chatMessage);
        $conversations = $chat->conversations($playerId);
        $unread = array_sum(array_map(static fn ($conversation) => (int) ($conversation['unread_count'] ?? 0), $conversations));
        return $this->response->setJSON(['messages' => $messages, 'has_more' => (bool) $page['has_more'], 'next_before_id' => (int) $page['next_before_id'], 'last_message_id' => (int) $page['last_message_id'], 'server_time' => date('Y-m-d H:i:s'), 'pinned' => $chat->pinnedMessage($matchId), 'canModerate' => $chat->canPlayerModerate($matchId, $playerId), 'unread' => $unread, 'match' => $match ? ['service_name' => $match['service_name'], 'field_name' => $match['field_name'], 'organizer_player_id' => (int) ($match['organizer_player_id'] ?? 0), 'date' => $match['date'], 'time_from' => $match['time_from'], 'time_until' => $match['time_until']] : null]);
    }

    public function chatConversations()
    {
        $playerId = (int) $this->player()['id'];
        $chat = new \App\Libraries\PlayerMatchChatService();
        $conversations = $chat->conversations($playerId);
        return $this->response->setJSON(['conversations' => $conversations, 'unread' => array_sum(array_map(static fn ($conversation) => (int) ($conversation['unread_count'] ?? 0), $conversations))]);
    }

    public function markChatRead(int $matchId)
    {
        $playerId = (int) $this->player()['id'];
        $lastReadMessageId = (int) $this->request->getPost('last_read_message_id');
        $result = (new \App\Libraries\PlayerMatchChatService())->markRead($matchId, $playerId, $lastReadMessageId);
        return $this->response->setStatusCode($result['ok'] ? 200 : 403)->setJSON(array_merge($result, ['csrfToken' => csrf_hash()]));
    }

    public function sendChatMessage(int $matchId)
    {
        $playerId = (int) $this->player()['id'];
        $message = trim((string) $this->request->getPost('message'));
        $replyTo = (int) $this->request->getPost('reply_to_message_id');
        $chat = new \App\Libraries\PlayerMatchChatService();
        if (! $chat->canPlayerAccess($matchId, $playerId)) {
            if (strtolower((string) $this->request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest') return $this->response->setStatusCode(403)->setJSON(['ok' => false, 'message' => 'No tenés acceso a este chat.', 'csrfToken' => csrf_hash()]);
            return redirect()->to(base_url('app/partidos'))->with('player_msg', ['type' => 'error', 'body' => 'No tenés acceso a este chat.']);
        }
        $sent = $chat->sendPlayerMessage($matchId, $playerId, $message, $replyTo > 0 ? $replyTo : null);
        if (strtolower((string) $this->request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest') return $this->response->setJSON(['ok' => $sent, 'message' => $sent ? 'Mensaje enviado.' : 'No pudimos enviar el mensaje.', 'csrfToken' => csrf_hash()]);
        return redirect()->to(base_url('app/partidos/detalle/' . $matchId))->with('player_msg', ['type' => $sent ? 'success' : 'error', 'body' => $sent ? 'Mensaje enviado.' : 'No pudimos enviar el mensaje. Revisá que pertenezcas al partido y que el texto no supere los 1.000 caracteres.']);
    }

    public function pinChatMessage(int $matchId, int $messageId)
    {
        $playerId = (int) $this->player()['id'];
        $chat = new \App\Libraries\PlayerMatchChatService();
        if (! $chat->canPlayerAccess($matchId, $playerId)) return $this->response->setStatusCode(403)->setJSON(['ok' => false, 'message' => 'No tenés acceso a este chat.', 'csrfToken' => csrf_hash()]);
        $result = $chat->pinMessage($matchId, $messageId, 'player', $playerId);
        if (strtolower((string) $this->request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest') return $this->response->setStatusCode($result['ok'] ? 200 : 403)->setJSON(array_merge($result, ['csrfToken' => csrf_hash()]));

        return redirect()->to(base_url('app/partidos/detalle/' . $matchId))->with('player_msg', ['type' => $result['ok'] ? 'success' : 'error', 'body' => $result['message']]);
    }

    public function unpinChatMessage(int $matchId, int $messageId)
    {
        $playerId = (int) $this->player()['id'];
        $chat = new \App\Libraries\PlayerMatchChatService();
        if (! $chat->canPlayerAccess($matchId, $playerId)) return $this->response->setStatusCode(403)->setJSON(['ok' => false, 'message' => 'No tenés acceso a este chat.', 'csrfToken' => csrf_hash()]);
        $result = $chat->unpinMessage($matchId, $messageId, 'player', $playerId);
        if (strtolower((string) $this->request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest') return $this->response->setStatusCode($result['ok'] ? 200 : 403)->setJSON(array_merge($result, ['csrfToken' => csrf_hash()]));

        return redirect()->to(base_url('app/partidos/detalle/' . $matchId))->with('player_msg', ['type' => $result['ok'] ? 'success' : 'error', 'body' => $result['message']]);
    }

    public function publicProfile(int $playerId)
    {
        $viewerId = (int) $this->player()['id'];
        $matchId = (int) $this->request->getGet('partido');
        if ($matchId <= 0 || ! $this->canViewProfileInMatch($viewerId, $playerId, $matchId)) {
            return $this->backWithError('app/partidos', 'No podemos mostrar ese perfil desde este partido.');
        }

        $profile = (new PlayerAccountsModel())->find($playerId);
        if (! $profile) {
            return $this->backWithError('app/partidos', 'No encontramos ese jugador.');
        }

        return $this->renderPublicProfile($profile, $matchId, false);
    }

    public function publicProfilePreview()
    {
        $profile = $this->player();
        if (! $profile) return redirect()->to(base_url('app/login'));

        return $this->renderPublicProfile($profile, 0, true);
    }

    private function renderPublicProfile(array $profile, int $matchId, bool $isOwnPreview)
    {
        $favoriteCodes = json_decode((string) ($profile['favorite_sports'] ?? '[]'), true);
        $favoriteCodes = is_array($favoriteCodes) ? $favoriteCodes : [];
        $showAge = (int) ($profile['show_age'] ?? 0) === 1;
        $showLocality = (int) ($profile['show_locality'] ?? 0) === 1;
        $showSportProfile = (int) ($profile['show_sport_profile'] ?? 0) === 1;
        $sportData = $showSportProfile ? $this->publicSportProfiles($favoriteCodes, $profile['sport_profiles'] ?? '{}') : ['favorites' => [], 'profiles' => []];
        $reputation = (new \App\Libraries\PlayerReputationService())->publicSummary((int) $profile['id']);
        $age = $showAge && ! empty($profile['date_of_birth']) ? $this->ageFromBirthDate((string) $profile['date_of_birth']) : null;
        $safePlayer = [
            'first_name' => (string) ($profile['first_name'] ?? ''),
            'last_name' => (string) ($profile['last_name'] ?? ''),
            'created_at' => (string) ($profile['created_at'] ?? ''),
            'member_since' => $this->memberSinceLabel((string) ($profile['created_at'] ?? '')),
            'age' => $age,
            'locality' => $showLocality ? trim((string) ($profile['locality'] ?? '')) : '',
        ];

        return $this->page('player_public_profile', [
            'publicPlayer' => $safePlayer,
            'favoriteSports' => $sportData['favorites'],
            'sportProfiles' => $sportData['profiles'],
            'reputationSummary' => $reputation,
            'matchId' => $matchId,
            'isOwnPreview' => $isOwnPreview,
        ]);
    }

    private function publicSportProfiles(array $favoriteCodes, string $encodedProfiles): array
    {
        $profiles = json_decode($encodedProfiles, true);
        $profiles = is_array($profiles) ? $profiles : [];
        $favoriteSports = [];
        $sportProfiles = [];
        $labels = [
            'football' => [
                'name' => 'Fútbol',
                'position' => ['arquero' => 'Arquero', 'defensor' => 'Defensor', 'mediocampista' => 'Mediocampista', 'delantero' => 'Delantero', 'cualquier' => 'Cualquier posición'],
                'level' => ['principiante' => 'Principiante', 'intermedio' => 'Intermedio', 'avanzado' => 'Avanzado'],
            ],
            'padel' => [
                'name' => 'Pádel',
                'position' => ['drive' => 'Drive', 'reves' => 'Revés', 'ambos' => 'Ambos lados'],
                'category' => ['principiante' => 'Principiante', 'sin_categoria' => 'Sin categoría / No sé'],
            ],
        ];
        foreach ($favoriteCodes as $code) {
            $code = (string) $code;
            $normalizedCode = strtolower(strtr($code, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']));
            if (strpos($normalizedCode, 'futbol') !== false) $code = 'football';
            if (strpos($normalizedCode, 'padel') !== false) $code = 'padel';
            if (! isset($labels[$code])) continue;
            $favoriteSports[] = $labels[$code]['name'];
            $details = [];
            $values = is_array($profiles[$code] ?? null) ? $profiles[$code] : [];
            if ($code === 'football') {
                if (! empty($values['position']) && isset($labels[$code]['position'][$values['position']])) $details[] = $labels[$code]['position'][$values['position']];
                if (! empty($values['level']) && isset($labels[$code]['level'][$values['level']])) $details[] = 'Nivel ' . strtolower($labels[$code]['level'][$values['level']]);
            }
            if ($code === 'padel') {
                if (! empty($values['category'])) $details[] = isset($labels[$code]['category'][$values['category']]) ? $labels[$code]['category'][$values['category']] : $values['category'] . '.ª categoría';
                if (! empty($values['position']) && isset($labels[$code]['position'][$values['position']])) $details[] = $labels[$code]['position'][$values['position']];
            }
            $sportProfiles[] = ['code' => $code, 'name' => $labels[$code]['name'], 'details' => $details];
        }

        return ['favorites' => $favoriteSports, 'profiles' => $sportProfiles];
    }

    private function ageFromBirthDate(string $birthDate): ?int
    {
        try {
            $date = new \DateTime($birthDate);
            return $date > new \DateTime('today') ? null : $date->diff(new \DateTime('today'))->y;
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private function memberSinceLabel(string $createdAt): string
    {
        $timestamp = strtotime($createdAt);
        if ($timestamp === false) return 'fecha no disponible';
        $months = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
        return ($months[(int) date('n', $timestamp)] ?? '') . ' de ' . date('Y', $timestamp);
    }

    public function mine()
    {
        $playerId = (int) $this->player()['id'];
        return $this->page('my_matches', ['organized' => $this->organized($playerId), 'joined' => $this->joined($playerId), 'requests' => $this->pendingRequests($playerId)]);
    }

    public function publish()
    {
        $playerId = (int) $this->player()['id'];
        $data = $this->request->getPost();
        $bookingId = (int) ($data['booking_id'] ?? 0);
        $booking = $this->eligibleBooking($bookingId, $playerId);
        if (! $booking) return $this->backWithError('app/partidos/crear', 'La reserva no se puede publicar como partido.');
        $requestedMax = (int) ($data['max_players'] ?? 0);
        $confirmed = (int) ($data['confirmed_players'] ?? 1);
        $mode = in_array(($data['join_mode'] ?? ''), ['auto', 'approval'], true) ? $data['join_mode'] : '';
        $settings = array_merge($this->settings(), $this->serviceSettings((int) ($booking['service_id'] ?? 0)));
        if (empty($settings['portal_enabled']) || empty($settings['search_players'])) return $this->backWithError('app/partidos/crear', 'Este servicio no permite buscar jugadores desde el portal.');
        $paymentMode = (string) ($data['payment_mode'] ?? \App\Libraries\PlayerMatchPaymentService::ORGANIZER_DEPOSIT);
        $paymentService = new \App\Libraries\PlayerMatchPaymentService();
        if (! $paymentService->isEnabled($paymentMode, $settings)) return $this->backWithError('app/partidos/crear', 'La modalidad de pago seleccionada no está disponible.');
        if ($reputationError = (new \App\Libraries\PlayerReputationService())->joinRestriction($playerId, $paymentMode)) return $this->backWithError('app/partidos/crear', $reputationError);
        $minPlayers = max(2, (int) ($settings['min_players'] ?? 2));
        $maxStarters = max($minPlayers, (int) ($settings['max_starters'] ?? $settings['max_players'] ?? 30));
        $allowSubstitutes = (int) ($settings['allow_substitutes'] ?? 0) === 1;
        $maxSubstitutes = $allowSubstitutes ? max(0, (int) ($settings['max_substitutes'] ?? 0)) : 0;
        $requestedSubstitutes = (int) ($data['requested_substitutes'] ?? $data['max_substitutes'] ?? 0);
        if (! $allowSubstitutes) $requestedSubstitutes = 0;
        if ($requestedSubstitutes < 0 || $requestedSubstitutes > $maxSubstitutes) return $this->backWithError('app/partidos/crear', 'La cantidad de suplentes no es válida.');
        $requestedSubstitutes = min($maxSubstitutes, max(0, $requestedSubstitutes));
        $max = $maxStarters + $requestedSubstitutes;
        $confirmedStarters = (int) ($data['confirmed_starters'] ?? $confirmed);
        $splitCapacityRequest = array_key_exists('max_starters', $data) || array_key_exists('requested_substitutes', $data);
        if (($splitCapacityRequest && $requestedMax !== $max) || (! $splitCapacityRequest && ($requestedMax < $minPlayers || $requestedMax > $maxStarters)) || $confirmed < 1 || $confirmed !== $confirmedStarters || $confirmed > $maxStarters) return $this->backWithError('app/partidos/crear', 'Revisá titulares y suplentes: las cantidades no son válidas.');
        if (! $splitCapacityRequest) $max = $requestedMax;
        if (($mode === 'auto' && ! $settings['allow_auto_join']) || ($mode === 'approval' && ! $settings['allow_approval'])) return $this->backWithError('app/partidos/crear', 'Esta modalidad de ingreso no está habilitada.');
        $autoManagement = new \App\Libraries\PlayerMatchAutoManagementService();
        $autoPublishMessage = null;
        if (! $autoManagement->canPublish($playerId, $autoPublishMessage)) return $this->backWithError('app/partidos/crear', $autoPublishMessage ?: 'No podÃ©s publicar otro partido incompleto en este momento.');
        if ((new PlayerMatchesModel())->where('booking_id', $bookingId)->whereIn('status', ['open', 'closed'])->first()) return $this->backWithError('app/partidos/crear', 'Esta reserva ya tiene un partido publicado.');
        $now = date('Y-m-d H:i:s');
        $db = \Config\Database::connect();
        $db->transStart();
        $matches = new PlayerMatchesModel();
        $amounts = $paymentService->bookingAmounts($bookingId);
        $minimumPlayers = max(2, min($maxStarters, (int) ($settings['default_starters'] ?? $minPlayers)));
        $matches->insert(['booking_id' => $bookingId, 'organizer_player_id' => $playerId, 'max_players' => $max, 'confirmed_players' => $confirmed, 'max_starters' => $maxStarters, 'confirmed_starters' => $confirmedStarters, 'max_substitutes' => $requestedSubstitutes, 'confirmed_substitutes' => 0, 'minimum_players' => $minimumPlayers, 'auto_cancel_state' => 'pending', 'description' => trim((string) ($data['description'] ?? '')) ?: null, 'level' => trim((string) ($data['level'] ?? '')) ?: null, 'join_mode' => $mode, 'payment_mode' => $paymentMode, 'payment_total' => $amounts['total'], 'participant_share' => round($amounts['total'] / max(1, $max), 2), 'reserved_players' => 0, 'payment_policy' => $paymentService->paymentPolicy($paymentMode), 'status' => 'open', 'created_at' => $now, 'updated_at' => $now]);
        $matchId = (int) $matches->getInsertID();
        (new PlayerMatchParticipantsModel())->insert(['match_id' => $matchId, 'player_id' => $playerId, 'role' => 'organizer', 'status' => 'confirmed', 'created_at' => $now, 'updated_at' => $now]);
        $db->transComplete();
        if ($db->transStatus() === false || $matchId <= 0) return $this->backWithError('app/partidos/crear', 'No pudimos publicar el partido. Intentá nuevamente.');
        $paymentService->syncParticipants($matchId);
        (new \App\Libraries\PlayerMatchNotificationService())->enqueueForMatch($matchId);
        return redirect()->to(base_url('app/mis-partidos'))->with('player_msg', ['type' => 'success', 'body' => 'El partido fue publicado correctamente.']);
    }

    public function join(int $matchId)
    {
        $playerId = (int) $this->player()['id'];
        $match = $this->match($matchId);
        if ($match) (new \App\Libraries\PlayerMatchPaymentService())->releaseExpiredHolds($matchId);
        $match = $this->match($matchId);
        if (! $match || ! $this->isOpen($match)) return $this->backWithError('app/partidos', 'Este partido ya no está disponible.');
        if ((int) $match['organizer_player_id'] === $playerId) return $this->backWithError('app/partidos/detalle/' . $matchId, 'Ya sos el organizador de este partido.');
        if ($this->participant($matchId, $playerId)) return $this->backWithError('app/partidos/detalle/' . $matchId, 'Ya estás incorporado a este partido.');
        if ($reputationError = (new \App\Libraries\PlayerReputationService())->joinRestriction($playerId, (string) ($match['payment_mode'] ?? ''))) return $this->backWithError('app/partidos/detalle/' . $matchId, $reputationError);
        $serviceSettings = $this->serviceSettings((int) ($match['service_id'] ?? 0));
        if (($match['join_mode'] === 'auto' && empty($serviceSettings['allow_auto_join'])) || ($match['join_mode'] === 'approval' && empty($serviceSettings['allow_approval']))) return $this->backWithError('app/partidos/detalle/' . $matchId, 'Esta modalidad de ingreso no está habilitada para este servicio.');
        $now = date('Y-m-d H:i:s');
        $db = \Config\Database::connect();
        $db->transStart();
        $requiresPayment = ($match['payment_mode'] ?? '') === \App\Libraries\PlayerMatchPaymentService::SPLIT;
        $mode = (!$requiresPayment && $match['join_mode'] === 'auto') ? 'confirmed' : 'pending';
        if ($mode === 'confirmed') {
            $updated = $db->table('player_matches')->where('id', $matchId)->where('status', 'open')->where('confirmed_players + reserved_players < ' . (int) $match['max_players'], null, false)->set('confirmed_players', 'confirmed_players + 1', false)->set('updated_at', $now)->update();
            if (! $updated) { $db->transRollback(); return $this->backWithError('app/partidos/detalle/' . $matchId, 'El partido se completó. Elegí otro.'); }
            (new PlayerMatchParticipantsModel())->insert(['match_id' => $matchId, 'player_id' => $playerId, 'role' => 'participant', 'status' => 'confirmed', 'created_at' => $now, 'updated_at' => $now]);
        } else {
            $requests = new PlayerMatchRequestsModel();
            $existing = $requests->where('match_id', $matchId)->where('player_id', $playerId)->first();
            if ($existing && in_array($existing['status'], ['pending', 'accepted'], true)) { $db->transRollback(); return $this->backWithError('app/partidos/detalle/' . $matchId, 'Ya enviaste una solicitud para este partido.'); }
            if ($existing) $requests->update($existing['id'], ['status' => 'pending', 'updated_at' => $now]); else $requests->insert(['match_id' => $matchId, 'player_id' => $playerId, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
        }
        $db->transComplete();
        if ($db->transStatus() === false) return $this->backWithError('app/partidos/detalle/' . $matchId, 'No pudimos registrar tu solicitud. Intentá nuevamente.');
        $currentPlayer = $this->player();
        $organizer = (new PlayerAccountsModel())->find((int) $match['organizer_player_id']);
        if (! $organizer && ($adminEmail = trim((string) env('player.email.fromEmail', ''))) !== '') $organizer = ['email' => $adminEmail, 'first_name' => 'Equipo', 'last_name' => 'La Barca'];
        $matchUrl = 'app/partidos/detalle/' . $matchId;
        if ($mode === 'confirmed') {
            $this->notifyMatchEvent($currentPlayer, 'partido_unido', 'Te sumaste a un partido', 'Tu lugar quedó confirmado en el partido de ' . $this->matchLabel($match) . '.', $matchUrl, 'Ver mi partido');
            $this->notifyMatchEvent($organizer, 'nuevo_participante', 'Nuevo jugador en tu partido', $this->playerName($currentPlayer) . ' se sumó a tu partido de ' . $this->matchLabel($match) . '.', $matchUrl, 'Ver participantes');
        } else {
            $this->notifyMatchEvent($currentPlayer, 'solicitud_enviada', 'Solicitud enviada', 'Tu solicitud para sumarte al partido de ' . $this->matchLabel($match) . ' quedó pendiente de aprobación.', $matchUrl, 'Ver solicitud');
            $this->notifyMatchEvent($organizer, 'nueva_solicitud', 'Nueva solicitud para tu partido', $this->playerName($currentPlayer) . ' quiere sumarse a tu partido de ' . $this->matchLabel($match) . '.', $matchUrl, 'Revisar solicitud');
        }
        $text = $mode === 'confirmed' ? 'Te sumaste al partido.' : 'Solicitud enviada. El organizador debe aprobarla.';
        return redirect()->to(base_url('app/partidos/detalle/' . $matchId))->with('player_msg', ['type' => 'success', 'body' => $text]);
    }

    public function cancelRequest(int $matchId)
    {
        $request = $this->requestFor($matchId);
        if ($request && $request['status'] === 'pending') (new PlayerMatchRequestsModel())->update($request['id'], ['status' => 'cancelled', 'updated_at' => date('Y-m-d H:i:s')]);
        return redirect()->to(base_url('app/partidos/detalle/' . $matchId))->with('player_msg', ['type' => 'success', 'body' => 'Solicitud cancelada.']);
    }

    public function createParticipantPayment(int $matchId)
    {
        $playerId = (int) $this->player()['id'];
        $participant = $this->participant($matchId, $playerId);
        $row = $participant ? (new \App\Libraries\PlayerMatchPaymentService())->createPayment($matchId, (int) $participant['id'], $playerId) : null;
        if (!$row) return $this->backWithError('app/partidos/detalle/' . $matchId, 'No hay un importe pendiente para iniciar.');
        try {
            $mp = new \App\Libraries\MercadoPagoLibrary();
            $mp->setPreference('Aporte para partido abierto', (float) $row['amount'], 1, ['external_reference' => $row['external_reference']]);
            (new \App\Models\PlayerMatchParticipantPaymentsModel())->update($row['id'], ['preference_id' => $mp->preferenceId, 'updated_at' => date('Y-m-d H:i:s')]);
            return redirect()->to('https://www.mercadopago.com.ar/checkout/v1/redirect?pref_id=' . rawurlencode($mp->preferenceId));
        } catch (\Throwable $e) {
            log_message('error', 'No se pudo crear preferencia de aporte de partido: ' . $e->getMessage());
            return $this->backWithError('app/partidos/detalle/' . $matchId, 'No pudimos iniciar el pago. Intentá nuevamente.');
        }
    }

    public function decide(int $requestId, string $decision)
    {
        $playerId = (int) $this->player()['id']; $requests = new PlayerMatchRequestsModel(); $request = $requests->find($requestId); $match = $request ? $this->match((int) $request['match_id']) : null;
        if (! $request || ! $match || (int) $match['organizer_player_id'] !== $playerId || $request['status'] !== 'pending') return $this->backWithError('app/mis-partidos', 'No tenés permiso para gestionar esa solicitud.');
        if ($decision === 'accept') {
            if ($reputationError = (new \App\Libraries\PlayerReputationService())->joinRestriction((int) $request['player_id'], (string) ($match['payment_mode'] ?? ''))) return $this->backWithError('app/mis-partidos', $reputationError);
        }
        if ($decision === 'reject') {
            $requests->update($requestId, ['status' => 'rejected', 'updated_at' => date('Y-m-d H:i:s')]);
            $requester = (new PlayerAccountsModel())->find((int) $request['player_id']);
            $this->notifyMatchEvent($requester, 'solicitud_rechazada', 'Solicitud no aprobada', 'El organizador no pudo aceptar tu solicitud para el partido de ' . $this->matchLabel($match) . '.', 'app/partidos/detalle/' . (int) $match['id'], 'Ver partido');
            return $this->backWithSuccess('app/mis-partidos', 'Solicitud rechazada.');
        }
        if ($decision !== 'accept' || ! $this->isOpen($match)) return $this->backWithError('app/mis-partidos', 'El partido ya no está disponible.');
        $db = \Config\Database::connect(); $db->transStart();
        $requiresPayment = ($match['payment_mode'] ?? '') === \App\Libraries\PlayerMatchPaymentService::SPLIT;
        $counter = $requiresPayment ? 'reserved_players' : 'confirmed_players';
        $updated = $db->table('player_matches')->where('id', $match['id'])->where('confirmed_players + reserved_players < ' . (int) $match['max_players'], null, false)->set($counter, $counter . ' + 1', false)->set('updated_at', date('Y-m-d H:i:s'))->update();
        if (! $updated) { $db->transRollback(); return $this->backWithError('app/mis-partidos', 'No quedan lugares disponibles.'); }
        $participants = new PlayerMatchParticipantsModel();
        $existingParticipant = $participants->where('match_id', $match['id'])->where('player_id', $request['player_id'])->first();
        if ($existingParticipant) {
            $participants->update($existingParticipant['id'], ['status' => $requiresPayment ? 'payment_pending' : 'confirmed', 'updated_at' => date('Y-m-d H:i:s')]);
        } else {
            $participants->insert(['match_id' => $match['id'], 'player_id' => $request['player_id'], 'role' => 'participant', 'status' => $requiresPayment ? 'payment_pending' : 'confirmed', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        }
        $requests->update($requestId, ['status' => 'accepted', 'updated_at' => date('Y-m-d H:i:s')]); $db->transComplete();
        if ($db->transStatus() === false) {
            return $this->backWithError('app/mis-partidos', 'No pudimos aceptar la solicitud.');
        }
        (new \App\Libraries\PlayerMatchPaymentService())->syncParticipants((int) $match['id']);
        $requester = (new PlayerAccountsModel())->find((int) $request['player_id']);
        $this->notifyMatchEvent($requester, 'solicitud_aceptada', 'Solicitud aceptada', 'El organizador te aceptó en el partido de ' . $this->matchLabel($match) . '.', 'app/partidos/detalle/' . (int) $match['id'], 'Ver partido');
        return $this->backWithSuccess('app/mis-partidos', 'Jugador aceptado en el partido.');
    }

    public function close(int $matchId, string $action = 'close')
    {
        $match = $this->match($matchId); if (! $match || (int) $match['organizer_player_id'] !== (int) $this->player()['id']) return $this->backWithError('app/mis-partidos', 'No tenés permiso para modificar ese partido.');
        (new PlayerMatchesModel())->update($matchId, ['status' => $action === 'reopen' ? 'open' : 'closed', 'updated_at' => date('Y-m-d H:i:s')]);
        return $this->backWithSuccess('app/mis-partidos', $action === 'reopen' ? 'Búsqueda reabierta.' : 'Búsqueda cerrada.');
    }

    public function leave(int $matchId)
    {
        $playerId = (int) $this->player()['id']; $match = $this->match($matchId); $participant = $this->participant($matchId, $playerId);
        if (! $match || ! $participant || $participant['role'] === 'organizer' || $participant['status'] !== 'confirmed') return $this->backWithError('app/mis-partidos', 'No podés retirarte de este partido.');
        $settings = array_merge($this->settings(), $this->serviceSettings((int) ($match['service_id'] ?? 0)));
        if (empty($settings['allow_leave'])) return $this->backWithError('app/partidos/detalle/' . $matchId, 'El administrador no habilitó la salida de participantes.');
        $matchStart = strtotime((string) $match['date'] . ' ' . (string) $match['time_from']);
        $hoursLimit = $settings['leave_hours_limit'] === null || $settings['leave_hours_limit'] === '' ? null : max(0, (int) $settings['leave_hours_limit']);
        if ($hoursLimit !== null && $matchStart !== false && $matchStart - time() < ($hoursLimit * 3600)) return $this->backWithError('app/partidos/detalle/' . $matchId, 'Ya no podés salir del partido porque se encuentra dentro del límite configurado.');
        $reason = trim((string) $this->request->getPost('reason'));
        $now = date('Y-m-d H:i:s'); $db = \Config\Database::connect(); $db->transStart();
        (new PlayerMatchParticipantsModel())->update($participant['id'], ['status' => 'withdrawn', 'withdrawn_at' => $now, 'withdrawal_reason' => $reason !== '' ? $reason : null, 'updated_at' => $now]);
        $db->table('player_matches')->where('id', $matchId)->where('confirmed_players >', 1)->set('confirmed_players', 'confirmed_players - 1', false)->set('updated_at', $now)->update(); $db->transComplete();
        if ($db->transStatus() === false) return $this->backWithError('app/mis-partidos', 'No pudimos registrar tu salida.');
        (new \App\Libraries\PlayerReputationService())->applyCancellation($playerId, $matchId);
        $organizer = (new PlayerAccountsModel())->find((int) $match['organizer_player_id']);
        $this->notifyMatchEvent($organizer, 'jugador_se retiro', 'Un jugador salió del partido', $this->playerName($this->player()) . ' salió del partido de ' . $this->matchLabel($match) . '.', 'app/partidos/detalle/' . $matchId, 'Ver partido');
        return $this->backWithSuccess('app/partidos/detalle/' . $matchId, 'Saliste del partido y el cupo quedó liberado.');
    }

    public function confirmCompletion(int $matchId)
    {
        $player = $this->player();
        $result = (new \App\Libraries\PlayerMatchAutoManagementService())->confirmOrganizer($matchId, (int) ($player['id'] ?? 0));
        return $result['ok']
            ? $this->backWithSuccess('app/partidos/detalle/' . $matchId, 'Confirmaste que vas a mantener la reserva y cubrir el importe pendiente.')
            : $this->backWithError('app/partidos/detalle/' . $matchId, $result['message']);
    }

    private function publicMatches(string $sport, string $date): array
    {
        $today = date('Y-m-d'); $builder = \Config\Database::connect()->table('player_matches m')->select('m.*, b.date, b.time_from, b.time_until, b.annulled, f.name AS field_name, s.name AS service_name, s.code AS service_code, o.first_name AS organizer_first_name, o.last_name AS organizer_last_name')->join('bookings b', 'b.id = m.booking_id')->join('fields f', 'f.id = b.id_field')->join('services s', 's.code = f.service_type')->join('player_accounts o', 'o.id = m.organizer_player_id', 'left')->where('m.status', 'open')->where('s.is_sport', 1)->where('b.annulled', 0)->where('b.date >=', $today)->where('m.confirmed_players + m.reserved_players < m.max_players', null, false)->orderBy('b.date', 'ASC')->orderBy('b.time_from', 'ASC');
        if ($sport !== '') $builder->where('s.code', $sport); if ($date !== '') $builder->where('b.date', $date); return $builder->get()->getResultArray();
    }

    private function eligibleBookings(): array
    {
        $playerId = (int) $this->player()['id']; $db = \Config\Database::connect(); $used = (new PlayerMatchesModel())->select('booking_id')->whereIn('status', ['open', 'closed'])->findColumn('booking_id'); $builder = $db->table('player_booking_links l')->select('b.id, b.date, b.time_from, b.time_until, f.name AS field_name, s.id AS service_id, s.name AS service_name')->join('bookings b', 'b.id = l.booking_id')->join('fields f', 'f.id = b.id_field')->join('services s', 's.code = f.service_type')->where('l.player_id', $playerId)->where('s.is_sport', 1)->where('b.annulled', 0)->where('b.date >=', date('Y-m-d')); if (! empty($used)) $builder->whereNotIn('b.id', $used); return $builder->orderBy('b.date', 'ASC')->get()->getResultArray();
    }

    private function eligibleBooking(int $bookingId, int $playerId): ?array { foreach ($this->eligibleBookings() as $booking) if ((int) $booking['id'] === $bookingId) return $booking; return null; }
    private function match(int $id): ?array { return \Config\Database::connect()->table('player_matches m')->select('m.*, b.date, b.time_from, b.time_until, b.annulled, f.name AS field_name, s.id AS service_id, s.name AS service_name, s.code AS service_code, s.is_sport, o.first_name AS organizer_first_name, o.last_name AS organizer_last_name')->join('bookings b', 'b.id = m.booking_id')->join('fields f', 'f.id = b.id_field')->join('services s', 's.code = f.service_type')->join('player_accounts o', 'o.id = m.organizer_player_id', 'left')->where('m.id', $id)->get()->getRowArray() ?: null; }
    private function participants(int $id): array { return \Config\Database::connect()->table('player_match_participants p')->select('p.*, a.first_name, a.last_name, a.last_seen_at')->join('player_accounts a', 'a.id = p.player_id')->where('p.match_id', $id)->whereIn('p.status', ['confirmed', 'payment_pending'])->get()->getResultArray(); }
    private function participant(int $matchId, int $playerId): ?array { return (new PlayerMatchParticipantsModel())->where('match_id', $matchId)->where('player_id', $playerId)->first(); }
    private function canViewProfileInMatch(int $viewerId, int $playerId, int $matchId): bool
    {
        $match = $this->match($matchId);
        if (! $match || (int) $match['annulled'] === 1 || ($match['status'] ?? '') === 'cancelled') {
            return false;
        }
        $activeParticipant = static function (int $matchId, int $playerId): ?array {
            return (new PlayerMatchParticipantsModel())
                ->where('match_id', $matchId)
                ->where('player_id', $playerId)
                ->whereIn('status', ['confirmed', 'payment_pending'])
                ->first();
        };
        if ((int) $match['organizer_player_id'] === $viewerId) {
            return $activeParticipant($matchId, $playerId) !== null || (new PlayerMatchRequestsModel())->where('match_id', $matchId)->where('player_id', $playerId)->where('status', 'pending')->first() !== null;
        }
        return $activeParticipant($matchId, $viewerId) !== null && $activeParticipant($matchId, $playerId) !== null;
    }
    private function requestFor(int $matchId): ?array { return (new PlayerMatchRequestsModel())->where('match_id', $matchId)->where('player_id', (int) $this->player()['id'])->first(); }
    private function pendingForMatch(int $matchId): array { return \Config\Database::connect()->table('player_match_requests r')->select('r.*, a.first_name, a.last_name')->join('player_accounts a', 'a.id = r.player_id')->where('r.match_id', $matchId)->where('r.status', 'pending')->orderBy('r.created_at', 'ASC')->get()->getResultArray(); }
    private function organized(int $playerId): array { return (new PlayerMatchesModel())->where('organizer_player_id', $playerId)->orderBy('created_at', 'DESC')->findAll(); }
    private function joined(int $playerId): array { return \Config\Database::connect()->table('player_match_participants p')->select('m.*, b.date, b.time_from, b.time_until, f.name AS field_name, s.name AS service_name')->join('player_matches m', 'm.id = p.match_id')->join('bookings b', 'b.id = m.booking_id')->join('fields f', 'f.id = b.id_field')->join('services s', 's.code = f.service_type')->where('p.player_id', $playerId)->where('p.role', 'participant')->orderBy('b.date', 'DESC')->get()->getResultArray(); }
    private function pendingRequests(int $playerId): array { return \Config\Database::connect()->table('player_match_requests r')->select('r.*, m.max_players, m.confirmed_players, b.date, b.time_from, s.name AS service_name, f.name AS field_name, o.first_name AS organizer_first_name, o.last_name AS organizer_last_name')->join('player_matches m', 'm.id = r.match_id')->join('bookings b', 'b.id = m.booking_id')->join('fields f', 'f.id = b.id_field')->join('services s', 's.code = f.service_type')->join('player_accounts o', 'o.id = m.organizer_player_id', 'left')->where('r.player_id', $playerId)->where('r.status', 'pending')->get()->getResultArray(); }
    private function sports(): array { return \Config\Database::connect()->table('services')->select('code, name')->where('is_sport', 1)->where('active', 1)->orderBy('display_order', 'ASC')->get()->getResultArray(); }
    private function favoriteSportCode(): string { $player = $this->player(); if (! $player) return ''; $favorites = json_decode((string) ($player['favorite_sports'] ?? '[]'), true); if (! is_array($favorites)) return ''; $matched = []; foreach ($this->sports() as $sport) if (in_array($sport['code'], $favorites, true) || in_array($sport['name'], $favorites, true)) $matched[(string) $sport['code']] = true; return count($matched) === 1 ? (string) array_key_first($matched) : ''; }
    private function settings(): array { return \Config\Database::connect()->table('player_match_settings')->where('id', 1)->get()->getRowArray() ?: ['allow_auto_join' => 1, 'allow_approval' => 1, 'min_players' => 2, 'max_players' => 30, 'allow_leave' => 1, 'leave_hours_limit' => null, 'allow_free_join' => 1, 'allow_paid_join' => 0, 'organizer_choose_payment' => 0, 'payment_mode_organizer_deposit' => 1, 'payment_mode_split' => 0, 'payment_mode_venue' => 0, 'favorite_notifications_enabled' => 1, 'search_players_in_reservation' => 1]; }
    private function isOpen(array $match): bool { return (int) ($match['annulled'] ?? 0) === 0 && $match['status'] === 'open' && $match['date'] >= date('Y-m-d') && ((int) $match['confirmed_players'] + (int) ($match['reserved_players'] ?? 0)) < (int) $match['max_players']; }
    private function serviceSettings(int $serviceId): array
    {
        $global = $this->settings();
        if ($serviceId <= 0 || ! \Config\Database::connect()->tableExists('player_service_match_settings')) {
            return array_merge($global, ['portal_enabled' => 1, 'search_players' => (int) ($global['search_players_in_reservation'] ?? 1)]);
        }
        $local = \Config\Database::connect()->table('player_service_match_settings')->where('service_id', $serviceId)->get()->getRowArray() ?: [];
        $merged = array_merge($global, ['portal_enabled' => 1, 'search_players' => (int) ($global['search_players_in_reservation'] ?? 1)], $local);
        $merged['search_players'] = (int) ($global['search_players_in_reservation'] ?? 0);
        $merged['allow_auto_join'] = (int) ($global['allow_auto_join'] ?? 0);
        $merged['allow_approval'] = (int) ($global['allow_approval'] ?? 0);
        $merged['allow_leave'] = (int) ($global['allow_leave'] ?? 0);
        return $merged;
    }
    private function notifyMatchEvent(?array $player, string $type, string $title, string $message, string $url, string $button): void
    {
        if (! $player || empty($player['id'])) {
            return;
        }

        (new \App\Libraries\PlayerNotificationService())->create((int) $player['id'], $type, $title, $message, $url);
        $email = new \App\Libraries\PlayerEmailService();
        if (! $email->sendMatchNotification($player, $title . ' · La Barca', $title, $message, $url, $button)) {
            log_message('error', 'Portal de jugadores: no se pudo enviar la notificación por email al jugador ID ' . (int) $player['id'] . '.');
        }
    }
    private function playerName(?array $player): string { return trim((string) ($player['first_name'] ?? '') . ' ' . (string) ($player['last_name'] ?? '')) ?: 'Un jugador'; }
    private function matchLabel(array $match): string { return trim((string) ($match['service_name'] ?? 'partido') . ' · ' . (string) ($match['field_name'] ?? 'cancha')); }
    private function backWithError(string $url, string $body): RedirectResponse { return redirect()->to(base_url($url))->with('player_msg', ['type' => 'error', 'body' => $body]); }
    private function backWithSuccess(string $url, string $body): RedirectResponse { return redirect()->to(base_url($url))->with('player_msg', ['type' => 'success', 'body' => $body]); }
}
