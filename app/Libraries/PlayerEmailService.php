<?php

namespace App\Libraries;

use App\Models\ConfigModel;

use Config\PlayerPortal;

class PlayerEmailService
{
    private $config;
    private PlayerPortal $portalConfig;

    public function __construct()
    {
        $this->config = config('Email');
        $this->portalConfig = config('PlayerPortal');
    }

    public function isConfigured(): bool
    {
        if (trim((string) env('player.email.enabled', 'true')) === 'false') {
            return false;
        }

        foreach ($this->accounts() as $account) {
            if ($this->accountIsConfigured($account)) {
                return true;
            }
        }

        return false;
    }

    public function sendVerification(array $player, string $token): bool
    {
        $url = base_url('app/verificar-email?token=' . urlencode($token));
        return $this->send((string) $player['email'], 'Confirmá tu email en La Barca', $this->layout(
            'Confirmá tu email',
            'Hola ' . esc((string) $player['first_name']) . ', confirmá tu dirección para activar tu cuenta de jugador.',
            $url,
            'Verificar mi email'
        ));
    }

    public function sendWelcome(array $player): bool
    {
        return $this->send((string) $player['email'], 'Bienvenido a La Barca', $this->layout(
            '¡Bienvenido a La Barca!',
            'Tu cuenta ya está activa. Prepará los botines y encontrá tu próximo partido.',
            base_url('app'),
            'Ir al portal'
        ));
    }

    public function sendPasswordReset(array $player, string $token): bool
    {
        $url = base_url('app/recuperar-clave?token=' . urlencode($token));
        return $this->send((string) $player['email'], 'Recuperá tu acceso a La Barca', $this->layout(
            'Recuperá tu acceso',
            'Recibimos una solicitud para cambiar tu contraseña. El enlace es válido por una hora y solo puede usarse una vez.',
            $url,
            'Cambiar contraseña'
        ));
    }

    public function sendMatchNotification(array $player, string $subject, string $title, string $copy, string $url, string $button = 'Ver partido'): bool
    {
        return $this->send((string) ($player['email'] ?? ''), $subject, $this->layout(
            $title,
            $copy,
            base_url(ltrim($url, '/')),
            $button
        ));
    }

    public function sendFavoriteMatchNotification(array $player, array $match): bool
    {
        $available = max(0, (int) ($match['max_players'] ?? 0) - (int) ($match['confirmed_players'] ?? 0) - (int) ($match['reserved_players'] ?? 0));
        $date = date('d/m/Y', strtotime((string) ($match['date'] ?? 'now')));
        $time = substr((string) ($match['time_from'] ?? ''), 0, 5) . ' a ' . substr((string) ($match['time_until'] ?? ''), 0, 5);
        $conditions = ($match['join_mode'] ?? '') === 'auto' ? 'Ingreso automático.' : 'Ingreso sujeto a aprobación del organizador.';
        $paymentMode = (string) ($match['payment_mode'] ?? 'organizer_deposit');
        if ($paymentMode === 'organizer_deposit' || $paymentMode === 'free') $conditions .= ' La seña la abona el organizador.';
        elseif ($paymentMode === 'split') $conditions .= ' Cada jugador abona su parte mediante Mercado Pago.';
        elseif ($paymentMode === 'venue') $conditions .= ' El pago se realiza en la cancha.';
        $matchUrl = base_url('app/partidos/detalle/' . (int) $match['id']);
        $replacements = ['{jugador}' => trim((string) ($player['first_name'] ?? '') . ' ' . (string) ($player['last_name'] ?? '')), '{deporte}' => (string) ($match['service_name'] ?? 'deporte'), '{fecha}' => $date, '{horario}' => $time, '{cancha}' => (string) ($match['field_name'] ?? 'la instalación'), '{cupos}' => (string) $available, '{pago}' => $conditions];
        $subject = strtr($this->emailSetting('email_jugadores_reserva_asunto', 'Nuevo partido de tu deporte favorito · La Barca'), $replacements);
        $copy = strtr($this->emailSetting('email_jugadores_reserva_mensaje', 'Se publicó un partido de {deporte} el {fecha}, de {horario}, en {cancha}. Quedan {cupos} cupos. {pago}'), $replacements);
        $replacements['{enlace}'] = $matchUrl;
        $copyTemplate = $this->emailSetting('email_jugadores_reserva_mensaje', 'Se publicó un partido de {deporte} el {fecha}, de {horario}, en {cancha}. Quedan {cupos} cupos. {pago}\n\nSumate desde este enlace: {enlace}');
        if (strpos($copyTemplate, '{enlace}') === false) $copyTemplate .= "\n\nSumate desde este enlace: {enlace}";
        $copyTemplate = str_replace(['\\r\\n', '\\n'], ["\n", "\n"], $copyTemplate);
        $copy = strtr($copyTemplate, $replacements);
        return $this->sendMatchNotification($player, $subject, 'Hay un nuevo partido para vos', nl2br(esc($copy)), $matchUrl, 'Sumarme al partido');
    }

    public function sendMatchInvitation(array $player, array $match): bool
    {
        $date = date('d/m/Y', strtotime((string) ($match['date'] ?? 'now')));
        $time = substr((string) ($match['time_from'] ?? ''), 0, 5) . ' a ' . substr((string) ($match['time_until'] ?? ''), 0, 5);
        $organizer = trim((string) ($match['organizer_first_name'] ?? '') . ' ' . (string) ($match['organizer_last_name'] ?? ''));
        $organizerText = $organizer !== '' ? $organizer . ' te invitó' : 'Te invitaron';

        return $this->sendMatchNotification(
            $player,
            'Invitación a un partido · La Barca',
            'Tenés una invitación a un partido',
            $organizerText . ' a sumarte a un partido de ' . ($match['service_name'] ?? 'deporte') . ' el ' . $date . ', de ' . $time . ', en ' . ($match['field_name'] ?? 'la instalación') . '. Ingresá al portal para ver los detalles y confirmar tu participación.',
            'app/partidos/detalle/' . (int) $match['id'],
            'Sumarme al partido'
        );
    }

    /**
     * Envía los avisos del ciclo de vida de un partido abierto. Se mantiene
     * en este servicio para reutilizar el layout, el logo y la configuración
     * SMTP existente del portal.
     */
    public function sendMatchAutoNotice(array $player, array $match, string $type, int $missing = 0, string $deadline = ''): bool
    {
        $date = date('d/m/Y', strtotime((string) ($match['date'] ?? 'now')));
        $time = substr((string) ($match['time_from'] ?? ''), 0, 5) . ' a ' . substr((string) ($match['time_until'] ?? ''), 0, 5);
        $sport = (string) ($match['service_name'] ?? 'deporte');
        $matchUrl = base_url('app/partidos/detalle/' . (int) ($match['id'] ?? 0));
        $name = trim((string) ($player['first_name'] ?? '') . ' ' . (string) ($player['last_name'] ?? '')) ?: 'jugador';
        $deadlineText = $deadline !== '' ? date('d/m/Y H:i', strtotime($deadline)) . ' hs' : 'el horario indicado';

        if ($type === 'warning') {
            $subject = 'Todavía faltan jugadores para tu partido · La Barca';
            $title = 'Todavía faltan jugadores';
            $copy = 'Hola ' . esc($name) . ',<br><br>tu partido de <strong>' . esc($sport) . '</strong>, programado para el <strong>' . esc($date) . '</strong> de <strong>' . esc($time) . '</strong>, todavía necesita <strong>' . $missing . '</strong> jugador' . ($missing === 1 ? '' : 'es') . '.<br><br>Tenés hasta las <strong>' . esc($deadlineText) . '</strong> para completar el grupo. Si no se alcanza la cantidad mínima, el partido podrá cancelarse automáticamente.';
            $button = 'Ver y compartir partido';
        } elseif ($type === 'completed') {
            $subject = 'Tu partido ya está completo · La Barca';
            $title = 'Partido completo';
            $copy = 'Hola ' . esc($name) . ',<br><br>el partido de <strong>' . esc($sport) . '</strong> del <strong>' . esc($date) . '</strong>, de <strong>' . esc($time) . '</strong>, alcanzó la cantidad necesaria de jugadores.';
            $button = 'Ver partido';
        } else {
            $subject = 'Partido cancelado por falta de jugadores · La Barca';
            $title = 'Partido cancelado';
            $copy = 'Hola ' . esc($name) . ',<br><br>el partido de <strong>' . esc($sport) . '</strong> del <strong>' . esc($date) . '</strong>, de <strong>' . esc($time) . '</strong>, fue cancelado porque no alcanzó la cantidad mínima de jugadores. No se aplicará una penalización de reputación por esta cancelación automática.';
            $button = 'Ir a mis partidos';
        }

        return $this->send((string) ($player['email'] ?? ''), $subject, $this->layout($title, $copy, $matchUrl, $button));
    }

    public function sendAdminMatchAutoNotice(array $match, string $type, int $missing = 0, string $deadline = ''): bool
    {
        $recipients = preg_split('/[,;\s]+/', $this->emailSetting('email_reservas', '')) ?: [];
        $recipients = array_values(array_unique(array_filter(array_map(static function ($email) {
            $email = trim((string) $email);
            return filter_var($email, FILTER_VALIDATE_EMAIL) ?: null;
        }, $recipients))));
        if ($recipients === []) return false;

        $date = date('d/m/Y', strtotime((string) ($match['date'] ?? 'now')));
        $time = substr((string) ($match['time_from'] ?? ''), 0, 5) . ' a ' . substr((string) ($match['time_until'] ?? ''), 0, 5);
        $sport = (string) ($match['service_name'] ?? 'deporte');
        $matchUrl = base_url('app/partidos/detalle/' . (int) ($match['id'] ?? 0));
        if ($type === 'warning') {
            $subject = 'Aviso: faltan jugadores para un partido · La Barca';
            $title = 'Partido incompleto';
            $copy = 'El partido de <strong>' . esc($sport) . '</strong> del <strong>' . esc($date) . '</strong>, de <strong>' . esc($time) . '</strong>, todavía necesita <strong>' . $missing . '</strong> jugador' . ($missing === 1 ? '' : 'es') . '. El vencimiento es <strong>' . esc($deadline !== '' ? date('d/m/Y H:i', strtotime($deadline)) . ' hs' : 'el horario configurado') . '</strong>.';
        } elseif ($type === 'completed') {
            $subject = 'Partido completo · La Barca';
            $title = 'Partido completo';
            $copy = 'El partido de <strong>' . esc($sport) . '</strong> del <strong>' . esc($date) . '</strong>, de <strong>' . esc($time) . '</strong>, alcanzó la cantidad mínima de jugadores.';
        } else {
            $subject = 'Partido cancelado automáticamente · La Barca';
            $title = 'Partido cancelado automáticamente';
            $copy = 'El partido de <strong>' . esc($sport) . '</strong> del <strong>' . esc($date) . '</strong>, de <strong>' . esc($time) . '</strong>, no alcanzó la cantidad mínima y fue cancelado. Revisá el estado de la reserva y de las devoluciones, si corresponde.';
        }

        $sent = true;
        foreach ($recipients as $recipient) {
            $sent = $this->send($recipient, $subject, $this->layout($title, $copy, $matchUrl, 'Ver partido')) && $sent;
        }
        return $sent;
    }

    public function sendAdminRefundFailure(array $match, array $refund): bool
    {
        $recipients = preg_split('/[,;\s]+/', $this->emailSetting('email_reservas', '')) ?: [];
        $recipients = array_values(array_unique(array_filter(array_map(static function ($email) {
            $email = trim((string) $email);
            return filter_var($email, FILTER_VALIDATE_EMAIL) ?: null;
        }, $recipients))));
        if ($recipients === []) return false;
        $date = date('d/m/Y', strtotime((string) ($match['date'] ?? 'now')));
        $time = substr((string) ($match['time_from'] ?? ''), 0, 5) . ' a ' . substr((string) ($match['time_until'] ?? ''), 0, 5);
        $copy = 'No se pudo confirmar una devolución de Mercado Pago del partido de <strong>' . esc((string) ($match['service_name'] ?? 'deporte')) . '</strong> del <strong>' . esc($date) . '</strong>, de <strong>' . esc($time) . '</strong>. Jugador: <strong>' . esc(trim((string) ($refund['first_name'] ?? '') . ' ' . (string) ($refund['last_name'] ?? ''))) . '</strong>. Importe: <strong>$ ' . esc(number_format((float) ($refund['amount'] ?? 0), 2, ',', '.')) . '</strong>. Revisá la sección Devoluciones del portal.';
        $sent = true;
        foreach ($recipients as $recipient) $sent = $this->send($recipient, 'Revisión de devolución pendiente · La Barca', 'Devolución pendiente de revisión', $this->layout('Devolución pendiente de revisión', $copy, base_url('admin/portal?section=devoluciones'), 'Ver devoluciones')) && $sent;
        return $sent;
    }

    private function send(string $to, string $subject, string $message): bool
    {
        if (! $this->isConfigured()) {
            log_message('error', 'Portal de jugadores: servicio SMTP no configurado.');
            return false;
        }

        foreach ($this->accounts() as $account) {
            if (! $this->accountIsConfigured($account)) {
                continue;
            }

            try {
                $email = \Config\Services::email(null, false);
                $email->initialize([
                    'protocol' => $account['protocol'],
                    'SMTPHost' => $account['smtpHost'],
                    'SMTPUser' => $account['smtpUser'],
                    'SMTPPass' => str_replace(' ', '', (string) $account['smtpPassword']),
                    'SMTPPort' => $account['smtpPort'],
                    'SMTPTimeout' => $account['smtpTimeout'],
                    'SMTPKeepAlive' => false,
                    'SMTPCrypto' => $account['smtpCrypto'],
                    'SMTPOptions' => $this->config->SMTPOptions ?? [],
                    'mailType' => 'html',
                    'charset' => 'UTF-8',
                    'wordWrap' => true,
                    'CRLF' => "\r\n",
                    'newline' => "\r\n",
                ]);
                $email->setFrom($account['fromEmail'], $account['fromName']);
                $email->setTo($to);
                $email->setSubject($subject);
                $emailMessage = $message;
                $logoPath = FCPATH . 'assets/images/logo.png';
                $logoSrc = base_url(PUBLIC_FOLDER . 'assets/images/logo.png');
                if (is_file($logoPath) && $email->attach($logoPath, 'inline', 'la-barca-logo.png')) {
                    $logoCid = $email->setAttachmentCID($logoPath);
                    $logoSrc = is_string($logoCid) && $logoCid !== '' ? 'cid:' . $logoCid : $logoSrc;
                }
                $emailMessage = str_replace('{{LOGO_SRC}}', $logoSrc, $emailMessage);
                $email->setMessage($emailMessage);
                if ($email->send()) {
                    return true;
                }
                log_message('error', 'Portal de jugadores: SMTP rechazó un email para la cuenta configurada.');
            } catch (\Throwable $exception) {
                log_message('error', 'Portal de jugadores: error técnico en un intento SMTP: ' . $exception->getMessage());
            }
        }
        return false;
    }

    private function layout(string $title, string $copy, string $url, string $button): string
    {
        $logo = '{{LOGO_SRC}}';
        return '<!doctype html><html lang="es"><body style="margin:0;background:#171a1c;color:#f4f3ef;font-family:Arial,sans-serif;padding:28px 12px;">'
            . '<div style="max-width:560px;margin:auto;background:#24292b;border:1px solid #394246;border-radius:16px;padding:34px 28px;text-align:center;">'
            . '<div style="margin-bottom:24px;"><img src="' . $logo . '" width="190" alt="La Barca Centro Deportivo" style="display:inline-block;max-width:190px;height:auto;border:0;"><div style="margin-top:8px;color:#f47b20;font-size:12px;font-weight:bold;letter-spacing:2px;">LA BARCA CENTRO DEPORTIVO</div></div>'
            . '<h1 style="font-size:28px;margin:0 0 14px;color:#f4f3ef;">' . esc($title) . '</h1>'
            . '<p style="font-size:16px;line-height:1.6;color:#c2c7c5;">' . $copy . '</p>'
            . '<a href="' . esc($url) . '" style="display:inline-block;background:#f47b20;color:#171a1c;padding:14px 22px;border-radius:6px;font-weight:bold;text-decoration:none;margin-top:12px;">' . esc($button) . '</a>'
            . '</div></body></html>';
    }

    private function envOrConfig(string $key, $fallback)
    {
        $value = env($key, null);
        return $value === null || $value === '' ? $fallback : $value;
    }

    private function accounts(): array
    {
        $configured = $this->config->accounts ?? [];
        $envAccount = [
            'fromEmail' => $this->envOrConfig('player.email.fromEmail', ''),
            'fromName' => $this->envOrConfig('player.email.fromName', ''),
            'smtpUser' => $this->envOrConfig('player.email.smtpUser', ''),
            'smtpPassword' => $this->envOrConfig('player.email.smtpPassword', ''),
        ];

        // Si hay cuentas numeradas, conservarlas para poder probar cada cuenta
        // y hacer fallback. La cuenta general solo se usa cuando no existen.
        if ($configured === [] && ($envAccount['fromEmail'] !== '' || $envAccount['smtpUser'] !== '' || $envAccount['smtpPassword'] !== '')) {
            $configured = [$envAccount];
        }

        $accounts = [];
        foreach ($configured as $account) {
            $accounts[] = [
                'fromEmail' => (string) ($account['fromEmail'] ?? $this->config->fromEmail ?? ''),
                'fromName' => (string) ($account['fromName'] ?? $this->config->fromName ?? 'La Barca'),
                'smtpUser' => (string) ($account['SMTPUser'] ?? $account['smtpUser'] ?? $this->config->SMTPUser ?? ''),
                'smtpPassword' => (string) ($account['SMTPPass'] ?? $account['smtpPassword'] ?? $this->config->SMTPPass ?? ''),
                'protocol' => (string) $this->envOrConfig('player.email.protocol', $this->config->protocol ?? 'smtp'),
                'smtpHost' => (string) $this->envOrConfig('player.email.smtpHost', $this->config->SMTPHost ?? ''),
                'smtpPort' => (int) $this->envOrConfig('player.email.smtpPort', $this->config->SMTPPort ?? 587),
                'smtpTimeout' => max(5, (int) $this->envOrConfig('player.email.smtpTimeout', $this->config->SMTPTimeout ?? 8)),
                'smtpCrypto' => (string) $this->envOrConfig('player.email.smtpCrypto', $this->config->SMTPCrypto ?? 'tls'),
            ];
        }

        if ($accounts === []) {
            $accounts[] = [
                'fromEmail' => (string) $this->envOrConfig('player.email.fromEmail', $this->config->fromEmail ?? ''),
                'fromName' => (string) $this->envOrConfig('player.email.fromName', $this->config->fromName ?? 'La Barca'),
                'smtpUser' => (string) $this->envOrConfig('player.email.smtpUser', $this->config->SMTPUser ?? ''),
                'smtpPassword' => (string) $this->envOrConfig('player.email.smtpPassword', $this->config->SMTPPass ?? ''),
                'protocol' => $this->protocolFallback(),
                'smtpHost' => (string) $this->envOrConfig('player.email.smtpHost', $this->config->SMTPHost ?? ''),
                'smtpPort' => (int) $this->envOrConfig('player.email.smtpPort', $this->config->SMTPPort ?? 587),
                'smtpTimeout' => max(5, (int) $this->envOrConfig('player.email.smtpTimeout', $this->config->SMTPTimeout ?? 8)),
                'smtpCrypto' => (string) $this->envOrConfig('player.email.smtpCrypto', $this->config->SMTPCrypto ?? 'tls'),
            ];
        }

        return $accounts;
    }

    private function accountIsConfigured(array $account): bool
    {
        return trim($account['fromEmail']) !== ''
            && trim($account['smtpHost']) !== ''
            && trim($account['smtpUser']) !== ''
            && trim($account['smtpPassword']) !== '';
    }

    private function protocolFallback(): string
    {
        return (string) $this->envOrConfig('player.email.protocol', $this->config->protocol ?? 'smtp');
    }

    private function emailSetting(string $key, string $default): string
    {
        $row = (new ConfigModel())->where('clave', $key)->first();
        return trim((string) ($row['valor'] ?? '')) ?: $default;
    }
}
