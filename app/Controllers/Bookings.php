<?php

namespace App\Controllers;

use App\Controllers\BaseController;
use App\Libraries\AvailabilityService;
use App\Libraries\CustomerOfferService;
use App\Libraries\PrintBookings;
use App\Models\BookingSlotsModel;
use App\Models\BookingsModel;
use App\Models\AdminLogsModel;
use App\Models\CancelReservationsModel;
use App\Models\ConfigModel;
use App\Models\CustomersModel;
use App\Models\FieldsModel;
use App\Models\MercadoPagoModel;
use App\Models\MercadoPagoKeysModel;
use App\Models\PaymentsModel;
use App\Models\ServicesModel;
use App\Models\TimeModel;
use App\Models\UsersModel;
use App\Models\RateModel;
use CodeIgniter\I18n\Time;

class Bookings extends BaseController
{
    private function normalizeColorHex(?string $color): string
    {
        $value = strtoupper(trim((string)$color));
        return preg_match('/^#[0-9A-F]{6}$/', $value) ? $value : '#F39323';
    }

    private function normalizePercentageValue($value): ?float
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }

        if ($value === '' || ! is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    private function getCurrentReservationRate(): ?float
    {
        $rateRow = (new RateModel())->first();
        return $this->normalizePercentageValue($rateRow['value'] ?? null);
    }

    private function calculateExpectedPartial(float $total, ?float $rate): ?float
    {
        if ($rate === null) {
            return null;
        }

        return round(($total * $rate) / 100, 2);
    }

    private function applyReservationRateSnapshot(array $booking, ?float $rate, bool $forcePartial = true): array
    {
        $booking['reservation_rate'] = $rate;
        if ($forcePartial && array_key_exists('total', $booking) && $rate !== null) {
            $booking['parcial'] = $this->calculateExpectedPartial((float) ($booking['total'] ?? 0), $rate);
        }

        return $booking;
    }

    private function getCurrentUserContext(): array
    {
        $userId = session()->get('id_user') ?? session()->get('id') ?? null;
        $userId = is_numeric($userId) ? (int) $userId : null;
        $userName = trim((string) (session()->get('name') ?? session()->get('user') ?? session()->get('email') ?? ''));

        if ($userId) {
            $user = (new UsersModel())->find($userId);
            if ($user) {
                $userName = trim((string) ($user['name'] ?? $user['user'] ?? $userName));
            }
        }

        return [$userId, $userName !== '' ? $userName : null];
    }

    private function formatBookingCreator(array $booking): array
    {
        $type = trim((string) ($booking['created_by_type'] ?? ''));
        $name = trim((string) ($booking['created_by_name'] ?? ''));
        $userId = isset($booking['created_by_user_id']) && $booking['created_by_user_id'] !== '' ? (int) $booking['created_by_user_id'] : null;

        if ($type === '') {
            $type = $name !== '' ? 'ADMINISTRADOR' : 'CLIENTE';
        }

        $typeUpper = strtoupper($type);
        if (str_contains($typeUpper, 'CLIENT')) {
            $type = 'CLIENTE';
        } elseif (str_contains($typeUpper, 'ADMIN')) {
            $type = 'ADMINISTRADOR';
        }

        if ($type === 'CLIENTE') {
            return [
                'type' => 'CLIENTE',
                'name' => 'CLIENTE',
                'user_id' => $userId,
                'label' => 'CLIENTE',
            ];
        }

        $displayName = $name !== '' ? $name : ($userId ? ('Usuario #' . $userId) : 'N/D');

        return [
            'type' => $type,
            'name' => $displayName,
            'user_id' => $userId,
            'label' => trim($type . ' - ' . $displayName),
        ];
    }

    private function resolveBookingPayments(int $bookingId): array
    {
        $paymentsModel = new PaymentsModel();
        $usersModel = new UsersModel();

        $payments = $paymentsModel->where('id_booking', $bookingId)
            ->orderBy('created_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->findAll();

        $result = [];
        foreach ($payments as $payment) {
            $userName = null;
            $userId = isset($payment['id_user']) ? (int) $payment['id_user'] : null;
            if ($userId) {
                $userName = $usersModel->getUserName($userId);
                if ($userName === null) {
                    $user = $usersModel->find($userId);
                    $userName = $user['name'] ?? $user['user'] ?? null;
                }
            }

            $result[] = [
                'id' => (int) ($payment['id'] ?? 0),
                'created_at' => $payment['created_at'] ?? null,
                'date' => $payment['date'] ?? null,
                'amount' => (float) ($payment['amount'] ?? 0),
                'payment_method' => $payment['payment_method'] ?? null,
                'user_id' => $userId,
                'user_name' => $userName ?: ($userId ? ('Usuario #' . $userId) : 'Sistema'),
                'mercado_pago_id' => $payment['id_mercado_pago'] ?? null,
            ];
        }

        return $result;
    }

    private function summarizeBookingPayments(array $payments): array
    {
        $rawTotal = 0.0;
        $uniqueTotal = 0.0;
        $uniqueKeys = [];
        $duplicates = [];

        foreach ($payments as $payment) {
            $amount = (float) ($payment['amount'] ?? 0);
            $rawTotal += $amount;

            $idMercadoPago = trim((string) ($payment['mercado_pago_id'] ?? ''));
            $key = $idMercadoPago !== ''
                ? 'mp:' . $idMercadoPago
                : 'row:' . (int) ($payment['id'] ?? 0);

            if (isset($uniqueKeys[$key])) {
                $duplicates[] = $payment;
                continue;
            }

            $uniqueKeys[$key] = true;
            $uniqueTotal += $amount;
        }

        return [
            'raw_total' => round($rawTotal, 2),
            'unique_total' => round($uniqueTotal, 2),
            'duplicates' => $duplicates,
        ];
    }

    private function fetchMercadoPagoPaymentDataForAudit(?string $paymentId): ?array
    {
        $paymentId = trim((string) $paymentId);
        if ($paymentId === '') {
            return null;
        }

        $tokenRow = (new MercadoPagoKeysModel())->first();
        $token = trim((string) ($tokenRow['access_token'] ?? ''));
        if ($token === '') {
            return null;
        }

        $url = 'https://api.mercadopago.com/v1/payments/' . urlencode($paymentId);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ]);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $verifySsl = getenv('MP_VERIFY_SSL');
        if ($verifySsl === '0' || strtolower((string) $verifySsl) === 'false') {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        }

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            log_message('error', 'No se pudo consultar MP en auditoria: ' . $curlError);
            return null;
        }

        $payload = json_decode($response, true);
        if (!is_array($payload) || $statusCode < 200 || $statusCode >= 300) {
            log_message('error', 'MP auditoria respondio error payment_id=' . $paymentId . ' http_status=' . $statusCode);
            return null;
        }

        return [
            'payment_id' => isset($payload['id']) ? (string) $payload['id'] : $paymentId,
            'status' => isset($payload['status']) ? (string) $payload['status'] : null,
            'collection_status' => isset($payload['collection_status']) ? (string) $payload['collection_status'] : null,
            'transaction_amount' => isset($payload['transaction_amount']) ? (float) $payload['transaction_amount'] : null,
            'merchant_order_id' => isset($payload['merchant_order_id']) ? (string) $payload['merchant_order_id'] : null,
            'date_approved' => isset($payload['date_approved']) ? (string) $payload['date_approved'] : null,
            'date_created' => isset($payload['date_created']) ? (string) $payload['date_created'] : null,
            'payment_type_id' => isset($payload['payment_type_id']) ? (string) $payload['payment_type_id'] : null,
        ];
    }

    private function buildBookingAuditPayload(array $booking): array
    {
        $bookingId = (int) ($booking['id'] ?? 0);
        $field = (new FieldsModel())->getField($booking['id_field'] ?? null) ?? [];
        $serviceType = (string) ($field['service_type'] ?? 'football');
        $service = (new ServicesModel())->getByCode($serviceType) ?? [];
        $customer = null;
        if (!empty($booking['id_customer'])) {
            $customer = (new CustomersModel())->find((int) $booking['id_customer']);
        }

        $reservationRate = $this->normalizePercentageValue($booking['reservation_rate'] ?? null);
        $total = (float) ($booking['total'] ?? 0);
        $expectedPartial = $this->calculateExpectedPartial($total, $reservationRate);
        $storedPartial = isset($booking['parcial']) ? (float) $booking['parcial'] : null;

        $payments = $this->resolveBookingPayments($bookingId);
        $paymentSummary = $this->summarizeBookingPayments($payments);
        $paymentSum = (float) ($paymentSummary['unique_total'] ?? 0);
        $rawPaymentSum = (float) ($paymentSummary['raw_total'] ?? 0);

        $mercadoPagoModel = new MercadoPagoModel();
        $mpRow = $mercadoPagoModel->where('id_booking', $bookingId)
            ->orderBy('id', 'DESC')
            ->first();
        $mpLive = null;
        if (!empty($mpRow['payment_id'])) {
            $mpLive = $this->fetchMercadoPagoPaymentDataForAudit((string) $mpRow['payment_id']);
        }

        $creator = $this->formatBookingCreator($booking);
        $warnings = [];
        if ($reservationRate === null) {
            $warnings[] = 'Porcentaje de reserva no registrado para esta operación.';
        }
        if ($expectedPartial !== null && $storedPartial !== null && abs($expectedPartial - $storedPartial) > 0.01) {
            $warnings[] = 'Advertencia: parcial almacenado no coincide con el porcentaje de reserva.';
        }
        $storedPayment = (float) ($booking['payment'] ?? 0);
        if ($paymentSum > 0 && abs($paymentSum - $storedPayment) > 0.01) {
            $warnings[] = 'Advertencia: el total de pagos registrados no coincide con el pago almacenado.';
        }
        if (!empty($paymentSummary['duplicates'])) {
            $warnings[] = 'Advertencia: se detectaron registros duplicados de pago con el mismo identificador de Mercado Pago.';
        }
        if ($expectedPartial !== null) {
            $firstMpPayment = null;
            foreach ($payments as $payment) {
                if (strtolower((string) ($payment['payment_method'] ?? '')) === 'mercado_pago') {
                    $firstMpPayment = $payment;
                    break;
                }
            }
            if ($firstMpPayment && abs(((float) $firstMpPayment['amount']) - $expectedPartial) > 0.01) {
                $warnings[] = 'Advertencia: el primer pago de Mercado Pago no coincide con la seña esperada.';
            }
            if ($mpLive && isset($mpLive['transaction_amount']) && abs(((float) $mpLive['transaction_amount']) - $expectedPartial) > 0.01) {
                $warnings[] = 'Advertencia: Mercado Pago registró un importe diferente a la seña esperada.';
            }
        }

        $paymentMethod = trim((string) ($booking['payment_method'] ?? ''));
        $paymentTotal = (float) ($booking['payment'] ?? 0);
        $saldo = (float) ($booking['diference'] ?? max(0, $total - $paymentTotal));

        return [
            'booking' => $booking,
            'field' => $field,
            'service' => $service,
            'customer' => $customer,
            'creator' => $creator,
            'reservation_rate' => $reservationRate,
            'expected_partial' => $expectedPartial,
            'stored_partial' => $storedPartial,
            'booking_payment_snapshot' => (float) ($booking['payment'] ?? 0),
            'booking_reservation_snapshot' => array_key_exists('reservation', $booking) && $booking['reservation'] !== null
                ? (float) $booking['reservation']
                : null,
            'payments_total' => $paymentSum,
            'payments_total_raw' => $rawPaymentSum,
            'payments_total_unique' => $paymentSum,
            'payment_method' => $paymentMethod,
            'saldo' => $saldo,
            'payments' => $payments,
            'duplicate_payments' => $paymentSummary['duplicates'],
            'mercado_pago' => $mpRow,
            'mercado_pago_live' => $mpLive,
            'warnings' => $warnings,
        ];
    }

    private function bookingEmailHtml(array $booking, string $fieldName, string $serviceColor, string $fecha, string $horario, string $duracion, string $localidad, string $title = 'Nueva reserva recibida', string $subtitle = 'Detalle completo de la operación'): string
    {
        $cliente = htmlspecialchars((string)($booking['name'] ?? 'N/D'), ENT_QUOTES, 'UTF-8');
        $telefono = htmlspecialchars((string)($booking['phone'] ?? 'N/D'), ENT_QUOTES, 'UTF-8');
        $localidadLabel = htmlspecialchars($localidad !== '' ? $localidad : 'N/D', ENT_QUOTES, 'UTF-8');
        $tipoReserva = htmlspecialchars($fieldName, ENT_QUOTES, 'UTF-8');
        $fechaLabel = htmlspecialchars($fecha, ENT_QUOTES, 'UTF-8');
        $horarioLabel = htmlspecialchars($horario, ENT_QUOTES, 'UTF-8');
        $duracionLabel = htmlspecialchars($duracion, ENT_QUOTES, 'UTF-8');
        $total = format_price_ar((float)($booking['total'] ?? 0));
        $pagado = format_price_ar((float)($booking['payment'] ?? 0));
        $saldo = format_price_ar((float)($booking['diference'] ?? 0));
        $detalle = htmlspecialchars((string)($booking['description'] ?? 'Reserva'), ENT_QUOTES, 'UTF-8');

        return "
        <!doctype html>
        <html lang=\"es\">
        <head>
            <meta charset=\"UTF-8\">
            <meta name=\"color-scheme\" content=\"light\">
            <meta name=\"supported-color-schemes\" content=\"light\">
            <style>
                :root { color-scheme: light only; }
                html, body { background-color: #f3f6fb !important; color: #1f2937 !important; -webkit-text-size-adjust: 100%; }
                @media (prefers-color-scheme: dark) {
                    html, body { background-color: #f3f6fb !important; color: #1f2937 !important; }
                    .booking-email-card { background-color: #ffffff !important; color: #1f2937 !important; }
                    .booking-email-muted { color: #6b7280 !important; }
                    .booking-email-content, .booking-email-details, .booking-email-details td { background-color: #ffffff !important; color: #1f2937 !important; }
                }
            </style>
        </head>
        <body style=\"margin:0;padding:0;background-color:#f3f6fb;color:#1f2937;\">
        <div style=\"margin:0;padding:24px;background-color:#f3f6fb;font-family:Segoe UI,Arial,sans-serif;color:#1f2937;\">
            <table role=\"presentation\" width=\"100%\" cellspacing=\"0\" cellpadding=\"0\" style=\"max-width:680px;margin:0 auto;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e5e7eb;\">
                <tr>
                    <td bgcolor=\"#f09424\" style=\"padding:22px 24px;background:#f09424 !important;color:#111827 !important;\">
                        <div style=\"font-size:22px;font-weight:700;color:#111827 !important;\">{$title}</div>
                        <div style=\"font-size:13px;margin-top:4px;color:#111827 !important;\">{$subtitle}</div>
                    </td>
                </tr>
                <tr>
                    <td class=\"booking-email-content\" style=\"padding:20px 24px;background-color:#ffffff;color:#1f2937;\">
                        <div style=\"margin-bottom:14px;\">
                            <span style=\"display:inline-block;background:{$serviceColor};color:#fff;padding:8px 12px;border-radius:999px;font-size:12px;font-weight:700;letter-spacing:.3px;\">{$tipoReserva}</span>
                        </div>
                        <table class=\"booking-email-details\" role=\"presentation\" width=\"100%\" cellspacing=\"0\" cellpadding=\"0\" style=\"font-size:14px;border-collapse:collapse;background-color:#ffffff;color:#1f2937;\">
                            <tr><td class=\"booking-email-muted\" style=\"padding:8px 0;color:#6b7280;\">Cliente</td><td style=\"padding:8px 0;font-weight:600;color:#1f2937;\">{$cliente}</td></tr>
                            <tr><td style=\"padding:8px 0;color:#6b7280;\">Teléfono</td><td style=\"padding:8px 0;font-weight:600;\">{$telefono}</td></tr>
                            <tr><td style=\"padding:8px 0;color:#6b7280;\">Localidad</td><td style=\"padding:8px 0;font-weight:600;\">{$localidadLabel}</td></tr>
                            <tr><td style=\"padding:8px 0;color:#6b7280;\">Fecha</td><td style=\"padding:8px 0;font-weight:600;\">{$fechaLabel}</td></tr>
                            <tr><td style=\"padding:8px 0;color:#6b7280;\">Horario</td><td style=\"padding:8px 0;font-weight:600;\">{$horarioLabel}</td></tr>
                            <tr><td style=\"padding:8px 0;color:#6b7280;\">Duración</td><td style=\"padding:8px 0;font-weight:600;\">{$duracionLabel}</td></tr>
                            <tr><td style=\"padding:8px 0;color:#6b7280;\">Total</td><td style=\"padding:8px 0;font-weight:700;\">{$total}</td></tr>
                            <tr><td style=\"padding:8px 0;color:#6b7280;\">Pagado</td><td style=\"padding:8px 0;font-weight:700;color:#065f46;\">{$pagado}</td></tr>
                            <tr><td style=\"padding:8px 0;color:#6b7280;\">Saldo</td><td style=\"padding:8px 0;font-weight:700;color:#b45309;\">{$saldo}</td></tr>
                            <tr><td style=\"padding:8px 0;color:#6b7280;vertical-align:top;\">Detalle</td><td style=\"padding:8px 0;font-weight:600;\">{$detalle}</td></tr>
                        </table>
                    </td>
                </tr>
            </table>
        </div>
        </body>
        </html>";
    }

    private function logAdminAction(string $action, string $entityType, $entityId, $oldData = null, $newData = null): void
    {
        try {
            $db = \Config\Database::connect();
            if (! $db->tableExists('admin_logs')) {
                return;
            }
            $adminId = session()->get('id_user') ?: null;
            $adminName = session()->get('name') ?? session()->get('user') ?? null;
            if (!$adminName && !$adminId) {
                $adminName = 'CLIENTE WEB';
            }
            $payload = [
                'admin_id' => $adminId,
                'admin_name' => $adminName,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'old_data' => $oldData === null ? null : json_encode($oldData, JSON_UNESCAPED_UNICODE),
                'new_data' => $newData === null ? null : json_encode($newData, JSON_UNESCAPED_UNICODE),
                'created_at' => date('Y-m-d H:i:s'),
            ];
            $tableFields = $db->getFieldNames('admin_logs');
            if (!is_array($tableFields) || empty($tableFields)) {
                return;
            }
            $allowed = array_flip($tableFields);
            foreach (array_keys($payload) as $key) {
                if (!isset($allowed[$key])) {
                    unset($payload[$key]);
                }
            }
            $db->table('admin_logs')->insert($payload);
        } catch (\Throwable $e) {
            log_message('error', 'No se pudo guardar admin log: ' . $e->getMessage());
        }
    }

    private function normalizeTime($time): string
    {
        $slotModel = new BookingSlotsModel();
        return $slotModel->normalizeTime($time);
    }

    private function hasBookingOverlap(BookingsModel $bookingsModel, BookingSlotsModel $bookingSlotsModel, $date, $fieldId, $timeFrom, $timeUntil, ?int $ignoreBookingId = null, bool $onlineOnly = true): bool
    {
        $timeFrom = $bookingSlotsModel->normalizeTime($timeFrom);
        $timeUntil = $bookingSlotsModel->normalizeTime($timeUntil);
        $pendingThreshold = date('Y-m-d H:i:s', strtotime('-15 minutes'));

        $builder = $bookingsModel->where('date', $date)
            ->where('id_field', $fieldId)
            ->where('annulled', 0)
            ->groupStart()
                ->where('approved', 1)
                ->orWhere('payment >', 0)
                ->orWhere('total_payment', 1)
                ->orWhere('booking_time >=', $pendingThreshold)
            ->groupEnd();

        if ($ignoreBookingId !== null) {
            $builder->where('id !=', $ignoreBookingId);
        }

        foreach ($builder->findAll() as $booking) {
            if ($bookingSlotsModel->rangesOverlap($timeFrom, $timeUntil, $booking['time_from'], $booking['time_until'])) {
                return true;
            }
        }

        return $bookingSlotsModel->hasActiveOverlap($date, $fieldId, $timeFrom, $timeUntil, $ignoreBookingId);
    }

    private function extractBookingItems($data): array
    {
        $items = [[
            'fecha' => $data->fecha ?? null,
            'cancha' => $data->cancha ?? null,
            'horarioDesde' => $data->horarioDesde ?? null,
            'horarioHasta' => $data->horarioHasta ?? null,
            'is_additional' => false,
        ]];

        $additional = $data->additionalQuincho ?? null;
        if ($additional && !empty($additional->enabled)) {
            $items[] = [
                'fecha' => $additional->fecha ?? ($data->fecha ?? null),
                'cancha' => $additional->cancha ?? null,
                'horarioDesde' => $additional->horarioDesde ?? null,
                'horarioHasta' => $additional->horarioHasta ?? null,
                'is_additional' => true,
            ];
        }

        return $items;
    }

    private function validateItemsAvailability(array $items, BookingsModel $bookingsModel, BookingSlotsModel $bookingSlotsModel, ?int $ignoreBookingId = null, bool $onlineOnly = true): ?string
    {
        $fieldsModel = new FieldsModel();
        $primaryField = null;
        foreach ($items as $index => $item) {
            if (empty($item['fecha']) || empty($item['cancha']) || empty($item['horarioDesde']) || empty($item['horarioHasta'])) {
                return 'Faltan datos de fecha, servicio u horario.';
            }
            $field = $fieldsModel->getField($item['cancha']);
            if (!$field) {
                return 'El servicio seleccionado no existe.';
            }
            if ((int)($field['service_active'] ?? 1) !== 1 || (string)($field['disabled'] ?? '0') === '1') {
                return 'El servicio seleccionado no esta activo.';
            }
            if ($onlineOnly && (int)($field['online_available'] ?? 1) !== 1) {
                return 'El servicio seleccionado no esta disponible para reservar online.';
            }
            if ($index === 0) {
                $primaryField = $field;
            } elseif (($field['service_type'] ?? '') !== 'quincho' || (int)($primaryField['allows_quincho_addon'] ?? 0) !== 1) {
                return 'El quincho adicional no esta habilitado para este servicio.';
            }
            $from = $bookingSlotsModel->timeToMinutes($item['horarioDesde']);
            $until = $bookingSlotsModel->timeToMinutes($item['horarioHasta']);
            if ($until <= $from) {
                $until += 24 * 60;
            }
            $duration = $until - $from;
            $activeWindow = null;
            $fieldAvailabilityWindows = !empty($field['variable_duration_by_schedule']) ? ($field['availability_windows'] ?? []) : [];
            foreach ($fieldAvailabilityWindows as $window) {
                $windowFrom = $bookingSlotsModel->timeToMinutes($window['start_time'] ?? '00:00');
                $windowUntil = $bookingSlotsModel->timeToMinutes($window['end_time'] ?? '00:00');
                if ($from >= $windowFrom && $from < $windowUntil) {
                    $activeWindow = $window;
                    break;
                }
            }
            $blockMinutes = (int)($activeWindow['duration_minutes'] ?? $field['duration_minutes'] ?? $field['block_minutes'] ?? $field['slot_interval_minutes'] ?? $field['booking_interval_minutes'] ?? 60);
            if ($duration <= 0 || $duration !== max(1, $blockMinutes)) {
                return 'La duración seleccionada no es válida para el servicio.';
            }
            $availabilityWindows = $fieldAvailabilityWindows;
            if ($availabilityWindows !== []) {
                $insideWindow = false;
                foreach ($availabilityWindows as $window) {
                    $windowFrom = $bookingSlotsModel->timeToMinutes($window['start_time'] ?? '00:00');
                    $windowUntil = $bookingSlotsModel->timeToMinutes($window['end_time'] ?? '00:00');
                    if ($from >= $windowFrom && $until <= $windowUntil) {
                        $insideWindow = true;
                        break;
                    }
                }
                if (! $insideWindow) {
                    return 'El horario seleccionado está fuera de la franja disponible para la cancha.';
                }
            }
            if (AvailabilityService::isReservationInPast($item['fecha'], $item['horarioDesde'])) {
                return 'No se puede reservar en una fecha u horario ya pasados.';
            }
            if ($this->isClosedForDateField($item['fecha'], $item['cancha'])) {
                return 'No se puede reservar: hay un cierre informado para esa fecha.';
            }
            if ($this->hasBookingOverlap($bookingsModel, $bookingSlotsModel, $item['fecha'], $item['cancha'], $item['horarioDesde'], $item['horarioHasta'], $ignoreBookingId, $onlineOnly)) {
                return $index === 0
                    ? 'El horario seleccionado ya está ocupado o en proceso.'
                    : 'El quincho no está disponible en el horario seleccionado.';
            }
        }

        return null;
    }

    private function buildSlotData(array $item, string $status, ?int $bookingId = null): array
    {
        $slot = [
            'date' => $item['fecha'],
            'id_field' => $item['cancha'],
            'time_from' => $this->normalizeTime($item['horarioDesde']),
            'time_until' => $this->normalizeTime($item['horarioHasta']),
            'status' => $status,
            'active' => 1,
            'expires_at' => $status === 'pending' ? date('Y-m-d H:i:s', strtotime('+15 minutes')) : null,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        if ($bookingId !== null) {
            $slot['booking_id'] = $bookingId;
        }

        return $slot;
    }

    private function createEmailService(array $account = [])
    {
        $emailConfig = config('Email');
        $email = \Config\Services::email(null, false);
        $email->initialize([
            'protocol' => $emailConfig->protocol,
            'SMTPHost' => $emailConfig->SMTPHost,
            'SMTPUser' => $account['SMTPUser'] ?? $emailConfig->SMTPUser,
            'SMTPPass' => str_replace(' ', '', (string)($account['SMTPPass'] ?? $emailConfig->SMTPPass)),
            'SMTPPort' => $emailConfig->SMTPPort,
            'SMTPTimeout' => $emailConfig->SMTPTimeout ?: 8,
            'SMTPKeepAlive' => false,
            'SMTPCrypto' => $emailConfig->SMTPCrypto,
            'SMTPOptions' => $emailConfig->SMTPOptions,
            'mailType' => 'html',
            'charset' => $emailConfig->charset,
            'wordWrap' => $emailConfig->wordWrap,
            'CRLF' => $emailConfig->CRLF,
            'newline' => $emailConfig->newline,
            'validate' => $emailConfig->validate,
        ]);

        return $email;
    }

    private function sendEmailWithFallback($to, string $subject, string $message): bool
    {
        $emailConfig = config('Email');
        $accounts = $emailConfig->accounts ?? [];

        if ($accounts === []) {
            $accounts = [[
                'fromEmail' => $emailConfig->fromEmail,
                'fromName' => $emailConfig->fromName,
                'SMTPUser' => $emailConfig->SMTPUser,
                'SMTPPass' => $emailConfig->SMTPPass,
            ]];
        }

        foreach ($accounts as $account) {
            try {
                $email = $this->createEmailService($account);
                $fromEmail = $account['fromEmail'] ?? $emailConfig->fromEmail;
                $fromName = $account['fromName'] ?? $emailConfig->fromName;
                $email->setFrom($fromEmail, $fromName);
                $email->setTo($to);
                $email->setSubject($subject);
                $email->setMessage($message);

                if ($email->send()) {
                    log_message('info', 'Email de reserva enviado a los destinatarios internos configurados.');
                    return true;
                }

                log_message('error', 'Fallo envio SMTP con ' . ($fromEmail ?: 'sin cuenta') . ': ' . $email->printDebugger(['headers']));
            } catch (\Throwable $e) {
                log_message('error', 'Fallo envio SMTP con ' . (($account['fromEmail'] ?? '') ?: 'sin cuenta') . ': ' . $e->getMessage());
            }
        }

        return false;
    }

    private function parseEmailRecipients(string $toEmail): array
    {
        return array_values(array_filter(array_map(
            static fn($email) => filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL) ?: null,
            preg_split('/[;,\s]+/', $toEmail) ?: []
        )));
    }

    private function isClosedForDateField($date, $fieldId)
    {
        if (empty($date)) {
            return false;
        }
        $cancelModel = new CancelReservationsModel();
        $closures = $cancelModel->where('cancel_date', $date)->findAll();
        if (empty($closures)) {
            return false;
        }
        foreach ($closures as $c) {
            if (empty($c['field_id'])) {
                return true;
            }
            if (!empty($fieldId) && !empty($c['field_id']) && (int)$c['field_id'] === (int)$fieldId) {
                return true;
            }
        }
        return false;
    }

    private function sendBookingEmail($bookingId, string $subjectSuffix = '')
    {
        $configModel = new ConfigModel();
        $toRow = $configModel->where('clave', 'email_reservas')->first();
        $toEmail = $toRow['valor'] ?? '';
        $toEmails = is_string($toEmail) ? $this->parseEmailRecipients($toEmail) : [];
        if ($toEmails === []) log_message('warning', 'No hay destinatarios internos válidos para la reserva.');

        $bookingsModel = new BookingsModel();
        $fieldsModel = new FieldsModel();
        $servicesModel = new ServicesModel();
        $booking = $bookingsModel->getBooking($bookingId);
        if (!$booking) {
            return;
        }

        // Los emails deben mostrar el nombre completo del cliente. Algunas
        // reservas históricas conservan solo el nombre en bookings, pero la
        // ficha de customers tiene también el apellido.
        $customer = !empty($booking['id_customer'])
            ? (new CustomersModel())->find((int) $booking['id_customer'])
            : null;
        if (!$customer && !empty($booking['phone'])) {
            $customer = (new CustomersModel())->where('phone', $booking['phone'])->first();
        }
        $fullCustomerName = trim((string) ($customer['name'] ?? '') . ' ' . (string) ($customer['last_name'] ?? ''));
        if ($fullCustomerName !== '') {
            $booking['name'] = $fullCustomerName;
        }

        $field = $fieldsModel->getField($booking['id_field']);
        $fieldName = $field['name'] ?? 'N/D';
        $serviceType = (string)($field['service_type'] ?? 'football');
        $service = $servicesModel->getByCode($serviceType);
        $serviceColor = $this->normalizeColorHex($service['color'] ?? null);
        $fecha = $booking['date'] ? date('d/m/Y', strtotime($booking['date'])) : 'N/D';
        $horario = ($booking['time_from'] ?? '') . ' a ' . ($booking['time_until'] ?? '');
        $slotModel = new BookingSlotsModel();
        $fromMinutes = $slotModel->timeToMinutes($booking['time_from'] ?? '00:00');
        $untilMinutes = $slotModel->timeToMinutes($booking['time_until'] ?? '00:00');
        if ($untilMinutes <= $fromMinutes) {
            $untilMinutes += 24 * 60;
        }
        $duracion = minutesToHuman($untilMinutes - $fromMinutes);
        $localidad = $booking['locality'] ?? '';
        $message = $this->bookingEmailHtml($booking, $fieldName, $serviceColor, $fecha, $horario, $duracion, $localidad);
        $customerTitle = $subjectSuffix !== '' ? 'Tu reserva fue anulada' : 'Tu reserva fue registrada';
        $customerSubtitle = $subjectSuffix !== '' ? 'La reserva fue anulada y el horario quedó liberado.' : 'Este es el detalle de tu reserva.';
        $customerMessage = $this->bookingEmailHtml($booking, $fieldName, $serviceColor, $fecha, $horario, $duracion, $localidad, $customerTitle, $customerSubtitle);

        $caPath = ROOTPATH . 'cacert.pem';
        if (is_file($caPath)) {
            ini_set('openssl.cafile', $caPath);
            ini_set('openssl.capath', $caPath);
        }
        stream_context_set_default([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ]);
        $subjectName = trim((string)($booking['name'] ?? 'Cliente'));
        $subjectDate = $booking['date'] ? date('d/m/Y', strtotime($booking['date'])) : 'Sin fecha';
        $subjectRow = $configModel->where('clave', 'email_reservas_asunto')->first();
        $subjectTemplate = trim((string) ($subjectRow['valor'] ?? '')) ?: 'Reserva: {cliente}';
        $subject = strtr($subjectTemplate, [
            '{cliente}' => $subjectName,
            '{empresa}' => 'La Barca',
            '{fecha}' => $subjectDate,
        ]);
        $subject .= $subjectSuffix;
        if ($toEmails !== [] && !$this->sendEmailWithFallback($toEmails, $subject, $message)) {
            log_message('error', 'No se pudo enviar email de reserva #' . $bookingId . ' con ninguna cuenta SMTP configurada.');
        }
        $customerEmail = filter_var(trim((string) ($booking['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $customerSubject = $subjectSuffix !== '' ? 'Tu reserva fue anulada - La Barca' : 'Tu reserva fue registrada - La Barca';
        if ($customerEmail && !in_array($customerEmail, $toEmails, true) && !$this->sendEmailWithFallback([$customerEmail], $customerSubject, $customerMessage)) {
            log_message('error', 'No se pudo enviar la confirmación al cliente de la reserva #' . $bookingId . '.');
        }
    }

    public function saveBooking()
    {
        $bookingsModel = new BookingsModel();
        $bookingSlotsModel = new BookingSlotsModel();
        $customersModel = new CustomersModel();

        $data = $this->request->getJSON();
        $db = \Config\Database::connect();
        $bookingsHasEmail = $db->fieldExists('email', 'bookings');
        $customersHasEmail = $db->fieldExists('email', 'customers');
        $this->ensureLocalityExists($data->localidad ?? null);
        $items = $this->extractBookingItems($data);
        $availabilityError = $this->validateItemsAvailability($items, $bookingsModel, $bookingSlotsModel, null, true);
        if ($availabilityError !== null) {
            return $this->response->setJSON($this->setResponse(409, true, null, $availabilityError));
        }

        $bookingPhone = trim((string) ($data->telefono ?? ''));
        $offerService = new CustomerOfferService();
        $bookingQuote = $offerService->calculateBookingQuote(
            $items,
            $bookingPhone !== '' ? $bookingPhone : null,
            is_string($data->fecha ?? null) ? $data->fecha : null
        );
        if (!empty($bookingQuote['error'])) {
            return $this->response->setJSON($this->setResponse(409, true, null, $bookingQuote['message'] ?? 'No se pudo calcular la oferta del cliente.'));
        }

        $finalTotal = (float) ($bookingQuote['final_total'] ?? 0);
        $originalTotal = (float) ($bookingQuote['original_total'] ?? $finalTotal);
        $discountTotal = (float) ($bookingQuote['discount_total'] ?? 0);
        $freeBooking = $finalTotal <= 0;
        $discountPercentage = $originalTotal > 0 ? round(($discountTotal * 100) / $originalTotal, 2) : 0;
        $paymentAmount = round((float) ($data->monto ?? 0), 2);
        $reservationRate = $this->getCurrentReservationRate();
        $partialAmount = $reservationRate !== null
            ? $this->calculateExpectedPartial($finalTotal, $reservationRate)
            : round((float) ($data->parcial ?? 0), 2);
        $reservationAmount = round((float) ($data->reservacion ?? 0), 2);
        $customerId = !empty($bookingQuote['customer']['id']) ? (int) $bookingQuote['customer']['id'] : null;
        $customerOfferId = !empty($bookingQuote['customer_offer_id']) ? (int) $bookingQuote['customer_offer_id'] : null;
        $bookingEmail = filter_var(trim((string) ($data->email ?? '')), FILTER_VALIDATE_EMAIL) ?: null;
        $bookingName = trim((string) ($data->nombre ?? ''));
        if ($bookingName === '' && ! empty($data->buscarJugadores)) $bookingName = 'La Barca - Partido abierto';
        $queryBooking = [
            'date'                  => $data->fecha,
            'id_field'              => $data->cancha,
            'time_from'             => $this->normalizeTime($data->horarioDesde),
            'time_until'            => $this->normalizeTime($data->horarioHasta),
            'name'                  => $data->nombre,
            'phone'                 => $data->telefono,
            'email'                 => $bookingEmail,
            'locality'              => $data->localidad ?? null,
            'id_customer'           => $customerId,
            'customer_offer_id'     => $customerOfferId,
            'original_total'        => $originalTotal,
            'discount_percentage'   => $discountPercentage,
            'discount_amount'       => $discountTotal,
            'payment'               => $paymentAmount,
            'approved'              => $freeBooking ? 1 : 0,
            'total'                 => $finalTotal,
            'parcial'               => $partialAmount,
            'reservation_rate'      => $reservationRate,
            'diference'             => max(0, $finalTotal - $paymentAmount),
            'reservation'           => $reservationAmount,
            'total_payment'         => $freeBooking ? 1 : ($data->pagoTotal ?? 0),
            'payment_method'        => $freeBooking ? 'Sin cargo' : ($data->metodoDePago ?? 'Mercado Pago'),
            'id_preference_parcial' => $data->preferenceIdParcial ?? '',
            'id_preference_total'   => $data->preferenceIdTotal ?? '',
            'use_offer'             => $customerOfferId ? 1 : 0,
            'booking_time'          => date("Y-m-d H:i:s"),
            'mp'                    => $freeBooking ? 1 : 0,
            'annulled'              => 0, // Aseguramos que este nuevo registro no esté anulado
            'created_by_type'       => 'CLIENTE',
            'created_by_name'       => 'CLIENTE',
            'created_by_user_id'    => null,
        ];

        $queryCustomer = [
            'name'  => $data->nombre,
            'phone' => $data->telefono,
            'email' => $bookingEmail,
            'offer' => 0,
            'city'  => $data->localidad ?? null,
        ];
        if (! $bookingsHasEmail) unset($queryBooking['email']);
        if (! $customersHasEmail) unset($queryCustomer['email']);

        $existingCustomer = $customersModel->findAll();
        $exist = true;

        if ($existingCustomer) {
            foreach ($existingCustomer as $customer) {
                if ($customer['phone'] == $data->telefono) {
                    $exist = false;

                    $updateCustomer = [
                        'name' => $data->nombre,
                        'city' => $data->localidad ?? null,
                    ];
                    if ($bookingEmail) {
                        if ($customersHasEmail) $updateCustomer['email'] = $bookingEmail;
                    }

                    if ($data->oferta == 1) {
                        $updateCustomer['offer'] = 0;
                    }

                    $customersModel->update($customer['id'], $updateCustomer);
                    break;
                }
            }
        }

        if ($exist) {
            $customersModel->insert($queryCustomer);
        }

        try {
            if (count($queryBooking) != 0) {
                $db->transBegin();

                $slotId = $bookingSlotsModel->createSlot($this->buildSlotData($items[0], $freeBooking ? 'confirmed' : 'pending'));
                if (!$slotId) {
                    $db->transRollback();
                    return $this->response->setJSON($this->setResponse(409, true, null, 'El horario ya está en proceso de reserva.'));
                }

                $bookingsModel->insert($queryBooking);
                $bookingId = $bookingsModel->getInsertID();
                $this->logAdminAction('create_booking', 'booking', $bookingId, null, $queryBooking);

                $bookingSlotsModel->update($slotId, ['booking_id' => $bookingId]);

                if (count($items) > 1) {
                    $additional = $items[1];
                    $additionalQuote = $bookingQuote['items'][1] ?? null;
                    $additionalOffer = $additionalQuote['offer'] ?? [];
                    $additionalQuery = $queryBooking;
                    $additionalQuery['date'] = $additional['fecha'];
                    $additionalQuery['id_field'] = $additional['cancha'];
                    $additionalQuery['time_from'] = $this->normalizeTime($additional['horarioDesde']);
                    $additionalQuery['time_until'] = $this->normalizeTime($additional['horarioHasta']);
                    $additionalQuery['id_customer'] = $customerId;
                    $additionalQuery['customer_offer_id'] = !empty($additionalOffer['customer_offer_id']) ? (int) $additionalOffer['customer_offer_id'] : $customerOfferId;
                    $additionalQuery['original_total'] = (float) ($additionalQuote['original_amount'] ?? 0);
                    $additionalQuery['discount_percentage'] = !empty($additionalOffer['applicable']) ? (float) ($additionalOffer['value'] ?? 0) : 0;
                    $additionalQuery['discount_amount'] = (float) ($additionalQuote['discount_amount'] ?? 0);
                    $additionalQuery['total'] = (float) ($additionalQuote['final_amount'] ?? 0);
                    $additionalQuery['parcial'] = 0;
                    $additionalQuery['reservation_rate'] = $reservationRate;
                    $additionalQuery['diference'] = 0;
                    $additionalQuery['reservation'] = 0;
                    $additionalQuery['payment'] = 0;
                    $additionalQuery['use_offer'] = !empty($additionalOffer['applicable']) ? 1 : 0;
                    $additionalQuery['description'] = trim(($additionalQuery['description'] ?? '') . ' Quincho adicional de la reserva #' . $bookingId);

                    $additionalSlotId = $bookingSlotsModel->createSlot($this->buildSlotData($additional, $freeBooking ? 'confirmed' : 'pending'));
                    if (!$additionalSlotId) {
                        $db->transRollback();
                        return $this->response->setJSON($this->setResponse(409, true, null, 'El quincho no está disponible en el horario seleccionado.'));
                    }

                    $bookingsModel->insert($additionalQuery);
                    $additionalBookingId = $bookingsModel->getInsertID();
                    $this->logAdminAction('create_booking', 'booking', $additionalBookingId, null, $additionalQuery);
                    $bookingSlotsModel->update($additionalSlotId, ['booking_id' => $additionalBookingId]);
                }

                $db->transCommit();
                $this->sendBookingEmail($bookingId);
                return $this->response->setJSON($this->setResponse(null, null, null, 'Respuesta exitosa'));
            }
        } catch (\Exception $e) {
            if ($db->transStatus() === false) {
                $db->transRollback();
            }
            return $this->response->setJSON($this->setResponse(404, true, null, $e->getMessage()));
        }
    }



    public function getBookings($fecha)
    {
        $bookingsModel = new BookingsModel();
        $bookingSlotsModel = new BookingSlotsModel();
        $fieldsModel = new FieldsModel();
        $timeModel = new TimeModel();

        $time = $timeModel->getOpeningTime();

        $occupied = [];
        if ($fecha != '') {
            $now = date('Y-m-d H:i:s');

            // Limpiar locks vencidos para no mostrar falsos bloqueos.
            $this->expireActiveBookingSlots($bookingSlotsModel, [
                'status' => 'pending',
                'expires_at <' => $now,
            ]);

            // 1) Reservas reales (tabla bookings): siempre bloquean si no están anuladas.
            $bookings = $bookingsModel->where('date', $fecha)
                ->where('annulled', 0)
                ->findAll();

            foreach ($bookings as $b) {
                $occupied[] = [
                    'id_field' => $b['id_field'],
                    'time_from' => $b['time_from'],
                    'time_until' => $b['time_until'],
                ];
            }

            // 2) Locks temporales (tabla booking_slots): solo pendientes vigentes.
            $pendingSlots = $bookingSlotsModel->where('date', $fecha)
                ->where('active', 1)
                ->where('status', 'pending')
                ->where('expires_at >=', $now)
                ->findAll();

            foreach ($pendingSlots as $s) {
                $occupied[] = [
                    'id_field' => $s['id_field'],
                    'time_from' => $s['time_from'],
                    'time_until' => $s['time_until'],
                ];
            }
        }

        $timeBookings = [];

        foreach ($occupied as $slot) {
            $field = $fieldsModel->getField($slot['id_field']);
            $timeBookings[] = [
                'id_cancha' => $slot['id_field'],
                'nombre_cancha' => $field['name'] ?? 'N/D',
                'service_type' => $field['service_type'] ?? 'football',
                'time_from' => $bookingSlotsModel->normalizeTime($slot['time_from']),
                'time_until' => $bookingSlotsModel->normalizeTime($slot['time_until']),
                'time' => [
                    $bookingSlotsModel->normalizeTime($slot['time_from']),
                    $bookingSlotsModel->normalizeTime($slot['time_until']),
                ],
            ];
        }

        try {
            return $this->response->setJSON($this->setResponse(null, null, $timeBookings, 'Respuesta exitosa'));
        } catch (\Exception $e) {
            return $this->response->setJSON($this->setResponse(404, true, null, $e->getMessage()));
        }
    }


    public function completePayment($id)
    {
        $bookingsModel = new BookingsModel();
        $paymentsModel = new PaymentsModel();
        $data = $this->request->getJSON();
        $booking = $bookingsModel->getBooking($id);

        // log_message('info', 'Datos recibidos: ' . print_r($idUser, true));

        $pagoTotal =  $data->pago + $booking['payment'] == $booking['total'] ? 1 : 0;

        $queryBookings = [
            'total_payment' => $pagoTotal,
            'payment' => $booking['payment'] + $data->pago,
            'diference' => $booking['total'] - ($booking['payment'] + $data->pago),
        ];

        $queryPayments = [
            'id_user' => $data->idUser,
            'id_booking' => $id,
            'id_customer' => $data->idCustomer,
            'amount' => $data->pago,
            'payment_method' => $data->medioPago,
            'date' => Time::now()->toDateString(),
            'created_at' => Time::now(),
        ];

        try {
            $bookingsModel->update($id, $queryBookings);
            $paymentsModel->insert($queryPayments);
            $this->logAdminAction('complete_payment', 'booking', $id, $booking, array_merge($queryBookings, [
                'payment_delta' => $data->pago,
                'payment_method' => $data->medioPago,
            ]));
            return  $this->response->setJSON($this->setResponse(null, null, null, 'Respuesta exitosa'));
        } catch (\Exception $e) {
            return  $this->response->setJSON($this->setResponse(404, true, null, $e->getMessage()));
        }
    }


    public function getBooking($id)
    {
        $bookingsModel = new BookingsModel();
        $booking = $bookingsModel->getBooking($id);

        if ($booking) {
            try {
                return  $this->response->setJSON($this->setResponse(null, null, $booking, 'Respuesta exitosa'));
            } catch (\Exception $e) {
                return  $this->response->setJSON($this->setResponse(404, true, null, $e->getMessage()));
            }
        }
    }

    public function getBookingAudit($id)
    {
        $bookingsModel = new BookingsModel();
        $booking = $bookingsModel->getBooking($id);

        if (!$booking) {
            return $this->response->setJSON($this->setResponse(404, true, null, 'Reserva no encontrada.'));
        }

        try {
            $audit = $this->buildBookingAuditPayload($booking);
            $audit['booking_id'] = (int) ($booking['id'] ?? 0);
            $audit['creator_label'] = $audit['creator']['label'] ?? 'N/D';
            $audit['expected_partial_label'] = $audit['expected_partial'] === null ? 'No registrado' : $audit['expected_partial'];
            $audit['reservation_rate_label'] = $audit['reservation_rate'] === null ? 'No registrado' : $audit['reservation_rate'];
            $audit['stored_partial_label'] = $audit['stored_partial'] === null ? 'No registrado' : $audit['stored_partial'];
            $audit['payment_sum_label'] = $audit['payments_total'];
            $audit['first_mp_payment'] = null;
            foreach ($audit['payments'] as $payment) {
                if (strtolower((string) ($payment['payment_method'] ?? '')) === 'mercado_pago') {
                    $audit['first_mp_payment'] = $payment;
                    break;
                }
            }
            return $this->response->setJSON($this->setResponse(null, null, $audit, 'Respuesta exitosa'));
        } catch (\Throwable $e) {
            return $this->response->setJSON($this->setResponse(500, true, null, $e->getMessage()));
        }
    }

    public function getReports()
    {
        $paymentsModel = new PaymentsModel();
        $bookingsModel = new BookingsModel();
        $data = $this->request->getJSON();

        // 1. Limpieza básica de filtros
        $user = (empty($data->user) || $data->user == '') ? 'all' : $data->user;

        // 2. Consulta con JOINs para traer datos de Usuario y Cliente de un solo golpe
        $query = $paymentsModel->select('
            payments.date, 
            payments.amount, 
            payments.id_user, 
            payments.payment_method, 
            payments.id_mercado_pago,
            users.user as nombre_usuario, 
            customers.name as nombre_cliente, 
            customers.phone as telefono_cliente,
            bookings.id as booking_id,
            bookings.name as booking_name,
            bookings.phone as booking_phone,
            bookings.payment as booking_payment,
            bookings.total as booking_total,
            bookings.total_payment as booking_total_payment
        ')
            ->join('users', 'users.id = payments.id_user', 'left')
            ->join('customers', 'customers.id = payments.id_customer', 'left')
            ->join('bookings', 'bookings.id = payments.id_booking', 'left')
            ->where('payments.date >=', $data->fechaDesde)
            ->where('payments.date <=', $data->fechaHasta);

        if ($user !== 'all') {
            $query->where('payments.id_user', $user);
        }

        $paymentsResult = $query->findAll();

        // 3. Formateo de salida evitando contar dos veces el mismo pago de Mercado Pago.
        $payments = [];
        $seenPaymentKeys = [];

        foreach ($paymentsResult as $p) {
            $bookingId = (int) ($p['booking_id'] ?? 0);
            $paymentId = trim((string) ($p['id_mercado_pago'] ?? ''));
            $rowId = (int) ($p['id'] ?? 0);
            $dedupeKey = $bookingId . '|' . ($paymentId !== '' ? 'mp:' . $paymentId : 'row:' . $rowId);

            if (isset($seenPaymentKeys[$dedupeKey])) {
                continue;
            }
            $seenPaymentKeys[$dedupeKey] = true;

            $monto = (float)($p['amount'] ?? 0);
            $metodo = strtolower(str_replace(' ', '_', (string)($p['payment_method'] ?? '')));
            if ($monto <= 0 && $metodo === 'mercado_pago') {
                $monto = ($p['booking_total_payment'] ?? 0) ? ($p['booking_total'] ?? 0) : ($p['booking_payment'] ?? 0);
            }

            $payments[] = [
                'fecha'           => date("d/m/Y", strtotime($p['date'])),
                'pago'            => $monto,
                'usuario'         => $p['nombre_usuario'] ?? 'N/A',
                'idUsuario'       => $p['id_user'],
                'cliente'         => $p['nombre_cliente'] ?? $p['booking_name'] ?? 'N/A',
                'telefonoCliente' => $p['telefono_cliente'] ?? $p['booking_phone'] ?? 'N/A',
                'metodoPago'      => $p['payment_method'],
                'idMercadoPago'   => $p['id_mercado_pago'],
                'bookingId'       => $p['booking_id'],
                'totalReserva'    => $p['booking_total'],
            ];
        }

        // Agregar una única fila de respaldo por reserva cuando no existe un pago real registrado.
        $mpBookings = $bookingsModel->select('bookings.date, bookings.payment, bookings.reservation, bookings.total, bookings.total_payment, bookings.payment_method, bookings.id, bookings.name as booking_name, bookings.phone as booking_phone, customers.name as customer_name, customers.phone as customer_phone')
            ->join('customers', 'customers.id = bookings.id_customer', 'left')
            ->join('payments', 'payments.id_booking = bookings.id', 'left')
            ->where('bookings.date >=', $data->fechaDesde)
            ->where('bookings.date <=', $data->fechaHasta)
            ->where('bookings.mp', 1)
            ->whereIn('bookings.payment_method', ['Mercado Pago', 'mercado_pago'])
            ->where('payments.id', null)
            ->findAll();

        foreach ($mpBookings as $b) {
            $monto = (float) ($b['payment'] ?? 0);
            if ($monto <= 0) {
                $monto = (float) ($b['reservation'] ?? 0);
            }
            $payments[] = [
                'fecha'           => date("d/m/Y", strtotime($b['date'])),
                'pago'            => $monto,
                'usuario'         => 'CLIENTE',
                'idUsuario'       => null,
                'cliente'         => $b['customer_name'] ?? $b['booking_name'] ?? 'N/A',
                'telefonoCliente' => $b['customer_phone'] ?? $b['booking_phone'] ?? 'N/A',
                'metodoPago'      => 'mercado_pago',
                'idMercadoPago'   => null,
                'bookingId'       => $b['id'],
                'totalReserva'    => $b['total'],
            ];
        }

        // Ajuste de consistencia: garantizar que el pagado del reporte no sea menor al pago acumulado de la reserva.
        $paidByBooking = [];
        foreach ($payments as $p) {
            $bid = (int)($p['bookingId'] ?? 0);
            if ($bid <= 0) continue;
            $paidByBooking[$bid] = ($paidByBooking[$bid] ?? 0) + (float)($p['pago'] ?? 0);
        }

        $bookingsRangeQuery = $bookingsModel
            ->select('bookings.id, bookings.date, bookings.payment, bookings.total, bookings.payment_method, bookings.name as booking_name, bookings.phone as booking_phone, customers.name as customer_name, customers.phone as customer_phone')
            ->join('customers', 'customers.id = bookings.id_customer', 'left')
            ->where('bookings.date >=', $data->fechaDesde)
            ->where('bookings.date <=', $data->fechaHasta)
            ->where('bookings.annulled', 0);

        if ($user !== 'all') {
            $bookingsRangeQuery->where('bookings.created_by_user_id', $user);
        }

        $bookingsRange = $bookingsRangeQuery->findAll();

        foreach ($bookingsRange as $b) {
            $bookingId = (int)$b['id'];
            $bookingPaid = (float)($b['payment'] ?? 0);
            $alreadyPaid = (float)($paidByBooking[$bookingId] ?? 0);

            if ($bookingPaid > ($alreadyPaid + 0.0001)) {
                $missing = $bookingPaid - $alreadyPaid;
                $payments[] = [
                    'fecha'           => date("d/m/Y", strtotime($b['date'])),
                    'pago'            => $missing,
                    'usuario'         => 'AJUSTE',
                    'idUsuario'       => null,
                    'cliente'         => $b['customer_name'] ?? $b['booking_name'] ?? 'N/A',
                    'telefonoCliente' => $b['customer_phone'] ?? $b['booking_phone'] ?? 'N/A',
                    'metodoPago'      => $b['payment_method'] ?? 'N/D',
                    'idMercadoPago'   => null,
                    'bookingId'       => $bookingId,
                    'totalReserva'    => $b['total'],
                ];
                $paidByBooking[$bookingId] = $bookingPaid;
            }
        }

        // 4. Respuesta
        try {
            return $this->response->setJSON($this->setResponse(null, null, $payments, 'Respuesta exitosa'));
        } catch (\Exception $e) {
            return $this->response->setJSON($this->setResponse(500, true, null, $e->getMessage()));
        }
    }

    public function cancelBooking()
    {
        $mercadoPagoModel = new MercadoPagoModel();
        $bookingsModel = new BookingsModel();
        $bookingSlotsModel = new BookingSlotsModel();
        $data = $this->request->getJSON();
        $idBooking = $data->idBooking;
        $oldBooking = $bookingsModel->getBooking($idBooking);
        $mpPayment = $mercadoPagoModel->where('id_booking', $idBooking)->first();

        try {
            if (isset($mpPayment)) {
                $mercadoPagoModel->update($mpPayment['id'], ['annulled' => 1]);
            }
            $bookingsModel->update($idBooking, ['annulled' => 1]);
            $bookingSlotsModel->where('booking_id', $idBooking)
                ->where('active', 1)
                ->set(['active' => 0, 'status' => 'cancelled'])
                ->update();
            $this->logAdminAction('cancel_booking', 'booking', $idBooking, $oldBooking, ['annulled' => 1]);
            if ($oldBooking) {
                $this->sendBookingEmail($idBooking, ' - ANULADA');
            }

            return $this->response->setJSON($this->setResponse(null, null, null, 'Respuesta exitosa'));
        } catch (\Exception $e) {
            return  $this->response->setJSON($this->setResponse(404, true, null, $e->getMessage()));
        }
    }

    public function editBooking()
    {
        $bookingsModel = new BookingsModel();
        $bookingSlotsModel = new BookingSlotsModel();
        $data = $this->request->getJSON();
        $idBooking = $data->bookingId;
        $db = \Config\Database::connect();
        $this->ensureLocalityExists($data->localidad ?? null);

        $currentBooking = $bookingsModel->getBooking($idBooking);
        if (!$currentBooking) {
            return $this->response->setJSON($this->setResponse(404, true, null, 'Reserva no encontrada.'));
        }

        $queryUpdate = [
            'id_field' => $data->cancha,
            'diference' => $data->diferencia,
            'date' => $data->fecha,
            'time_from' => $this->normalizeTime($data->horarioDesde),
            'time_until' => $this->normalizeTime($data->horarioHasta),
            'total_payment' => $data->pagoTotal,
            'parcial' => $data->parcial,
            'total' => $data->total,
            'locality' => $data->localidad ?? null,
            'edited_by_user_id' => session()->get('id_user'),
            'edited_by_name' => session()->get('name') ?? session()->get('user'),
            'edited_at' => date('Y-m-d H:i:s'),
        ];

        try {
            $changedSlot = $currentBooking['date'] != $data->fecha
                || $currentBooking['id_field'] != $data->cancha
                || $currentBooking['time_from'] != $data->horarioDesde
                || $currentBooking['time_until'] != $data->horarioHasta;

            $db->transBegin();

            if ($changedSlot) {
                $availabilityError = $this->validateItemsAvailability([[
                    'fecha' => $data->fecha,
                    'cancha' => $data->cancha,
                    'horarioDesde' => $data->horarioDesde,
                    'horarioHasta' => $data->horarioHasta,
                ]], $bookingsModel, $bookingSlotsModel, (int)$idBooking, false);
                if ($availabilityError !== null) {
                    $db->transRollback();
                    return $this->response->setJSON($this->setResponse(409, true, null, $availabilityError));
                }

                $slotData = [
                    'date' => $data->fecha,
                    'id_field' => $data->cancha,
                    'time_from' => $this->normalizeTime($data->horarioDesde),
                    'time_until' => $this->normalizeTime($data->horarioHasta),
                    'status' => 'confirmed',
                    'active' => 1,
                    'expires_at' => null,
                    'created_at' => date('Y-m-d H:i:s'),
                    'booking_id' => $idBooking,
                ];

                $slotId = $bookingSlotsModel->createSlot($slotData, (int)$idBooking);
                if (!$slotId) {
                    $db->transRollback();
                    return $this->response->setJSON($this->setResponse(409, true, null, 'El horario ya está ocupado o en proceso.'));
                }
            }

            $bookingsModel->update($idBooking, $queryUpdate);
            $this->logAdminAction('edit_booking', 'booking', $idBooking, $currentBooking, $queryUpdate);

            if ($changedSlot) {
                $bookingSlotsModel->where('booking_id', $idBooking)
                    ->where('active', 1)
                    ->where('id !=', $slotId)
                    ->set(['active' => 0, 'status' => 'cancelled'])
                    ->update();
            }

            $db->transCommit();

            return  $this->response->setJSON($this->setResponse(null, null, null, 'Respuesta exitosa'));
        } catch (\Exception $e) {
            if ($db->transStatus() === false) {
                $db->transRollback();
            }
            return  $this->response->setJSON($this->setResponse(404, true, null, $e->getMessage()));
        }
    }

    public function getMpPayments()
    {
        $bookingsModel = new BookingsModel();
        $data = $this->request->getJSON();

        $bookings = $bookingsModel->where('date >=', $data->fechaDesde)
            ->where('date <=', $data->fechaHasta)
            ->findAll();

        $reservations = [];

        foreach ($bookings as $booking) {
            $fecha = date("d/m/Y", strtotime($booking['date']));
            $reservation = intval($booking['reservation']);

            if (array_key_exists($fecha, $reservations)) {
                $reservations[$fecha] += $reservation;
            } else {
                $reservations[$fecha] = $reservation;
            }
        }

        $result = [];

        foreach ($reservations as $fecha => $pago) {
            $result[] = [
                'fecha' => $fecha,
                'reserva' => $pago
            ];
        }

        try {
            return  $this->response->setJSON($this->setResponse(null, null, $result, 'Respuesta exitosa'));
        } catch (\Exception $e) {
            return  $this->response->setJSON($this->setResponse(404, true, null, $e->getMessage()));
        }
    }

    public function confirmMP()
    {
        $bookingsModel = new BookingsModel();
        $data = $this->request->getJSON();

        try {
            $currentBooking = $bookingsModel->getBooking($data->bookingId);
            $bookingsModel->update($data->bookingId, ['mp' => $data->confirm]);
            $this->logAdminAction($data->confirm ? 'booking_payment_approved' : 'booking_payment_not_approved', 'booking', $data->bookingId, $currentBooking, ['mp' => $data->confirm]);

            return $this->response->setJSON($this->setResponse(null, null, null, 'Respuesta exitosa'));
        } catch (\Exception $e) {
            return $this->response->setJSON($this->setResponse(404, true, null, $e->getMessage()));
        }
    }

    public function saveAdminBooking()
    {
        $bookingsModel = new BookingsModel();
        $bookingSlotsModel = new BookingSlotsModel();
        $customersModel = new CustomersModel();
        $data = $this->request->getJSON();
        if ($data && ! empty($data->admin_mode) && isset($data->booking) && is_object($data->booking)) {
            $bookingData = (array) $data->booking;
            $bookingData['buscarJugadores'] = ! empty($data->buscarJugadores);
            $data = (object) $bookingData;
        }
        if ($data && empty($data->buscarJugadores) && ! filter_var(trim((string) ($data->email ?? '')), FILTER_VALIDATE_EMAIL)) {
            return $this->response->setJSON($this->setResponse(422, true, null, 'Para una reserva común tenés que informar un email de cliente.'));
        }
        $db = \Config\Database::connect();
        $bookingsHasEmail = $db->fieldExists('email', 'bookings');
        $customersHasEmail = $db->fieldExists('email', 'customers');
        $this->ensureLocalityExists($data->localidad ?? null);
        $items = $this->extractBookingItems($data);
        $availabilityError = $this->validateItemsAvailability($items, $bookingsModel, $bookingSlotsModel, null, false);
        if ($availabilityError !== null) {
            return $this->response->setJSON($this->setResponse(409, true, null, $availabilityError));
        }

        $bookingPhone = trim((string) ($data->telefono ?? ''));
        $offerService = new CustomerOfferService();
        $bookingQuote = $offerService->calculateBookingQuote(
            $items,
            $bookingPhone !== '' ? $bookingPhone : null,
            is_string($data->fecha ?? null) ? $data->fecha : null
        );
        if (!empty($bookingQuote['error'])) {
            return $this->response->setJSON($this->setResponse(409, true, null, $bookingQuote['message'] ?? 'No se pudo calcular la oferta del cliente.'));
        }

        $finalTotal = (float) ($bookingQuote['final_total'] ?? 0);
        $originalTotal = (float) ($bookingQuote['original_total'] ?? $finalTotal);
        $discountTotal = (float) ($bookingQuote['discount_total'] ?? 0);
        $discountPercentage = $originalTotal > 0 ? round(($discountTotal * 100) / $originalTotal, 2) : 0;
        $paymentAmount = round((float) ($data->monto ?? 0), 2);
        $pagoTotal = abs($paymentAmount - $finalTotal) < 0.01 ? 1 : 0;
        $reservationRate = $this->getCurrentReservationRate();
        $partialAmount = $reservationRate !== null
            ? $this->calculateExpectedPartial($finalTotal, $reservationRate)
            : null;
        $customerId = !empty($bookingQuote['customer']['id']) ? (int) $bookingQuote['customer']['id'] : null;
        $customerOfferId = !empty($bookingQuote['customer_offer_id']) ? (int) $bookingQuote['customer_offer_id'] : null;
        $bookingEmail = filter_var(trim((string) ($data->email ?? '')), FILTER_VALIDATE_EMAIL) ?: null;
        $bookingName = trim((string) ($data->nombre ?? ''));
        if ($bookingName === '' && ! empty($data->buscarJugadores)) $bookingName = 'La Barca - Partido abierto';

        $queryBooking = [
            'date'            => $data->fecha,
            'id_field'        => $data->cancha,
            'time_from'       => $this->normalizeTime($data->horarioDesde),
            'time_until'      => $this->normalizeTime($data->horarioHasta),
            'name'            => $bookingName,
            'phone'           => $data->telefono,
            'email'           => $bookingEmail,
            'locality'        => $data->localidad ?? null,
            'id_customer'     => $customerId,
            'customer_offer_id' => $customerOfferId,
            'original_total'  => $originalTotal,
            'discount_percentage' => $discountPercentage,
            'discount_amount' => $discountTotal,
            'payment'         => $paymentAmount,
            'total'           => $finalTotal,
            'parcial'         => $partialAmount,
            'reservation_rate'=> $reservationRate,
            'description'     => $data->descripcion,
            'diference'       => max(0, $finalTotal - $paymentAmount),
            'total_payment'   => $pagoTotal,
            'payment_method'  => $data->metodoDePago,
            'approved'        => 1,
            'mp'              => 1,
            'annulled'        => 0,
            'created_by_type' => 'ADMINISTRADOR',
            'created_by_name' => session()->get('name') ?? session()->get('user'),
            'created_by_user_id' => session()->get('id_user'),
        ];
        if (! $bookingsHasEmail) unset($queryBooking['email']);

        try {
            $db->transBegin();

            $slotId = $bookingSlotsModel->createSlot($this->buildSlotData($items[0], 'confirmed'));
            if (!$slotId) {
                $db->transRollback();
                return $this->response->setJSON($this->setResponse(409, true, null, 'Ya existe una reserva activa o en proceso para esa fecha, cancha y horario.'));
            }

            $insertOk = $bookingsModel->insert($queryBooking);
            if (!$insertOk) {
                $db->transRollback();
                return $this->response->setJSON($this->setResponse(500, true, null, 'No se pudo guardar la reserva. Verifica los datos e intenta nuevamente.'));
            }
            $bookingId = $bookingsModel->getInsertID();
            $this->logAdminAction('create_booking', 'booking', $bookingId, null, $queryBooking);
            $bookingSlotsModel->update($slotId, ['booking_id' => $bookingId]);

            if (count($items) > 1) {
                $additional = $items[1];
                $additionalQuote = $bookingQuote['items'][1] ?? null;
                $additionalOffer = $additionalQuote['offer'] ?? [];
                $additionalQuery = $queryBooking;
                $additionalQuery['date'] = $additional['fecha'];
                $additionalQuery['id_field'] = $additional['cancha'];
                $additionalQuery['time_from'] = $this->normalizeTime($additional['horarioDesde']);
                $additionalQuery['time_until'] = $this->normalizeTime($additional['horarioHasta']);
                $additionalQuery['id_customer'] = $customerId;
                $additionalQuery['customer_offer_id'] = !empty($additionalOffer['customer_offer_id']) ? (int) $additionalOffer['customer_offer_id'] : $customerOfferId;
                $additionalQuery['original_total'] = (float) ($additionalQuote['original_amount'] ?? 0);
                $additionalQuery['discount_percentage'] = !empty($additionalOffer['applicable']) ? (float) ($additionalOffer['value'] ?? 0) : 0;
                $additionalQuery['discount_amount'] = (float) ($additionalQuote['discount_amount'] ?? 0);
                $additionalQuery['total'] = (float) ($additionalQuote['final_amount'] ?? 0);
                $additionalQuery['payment'] = 0;
                $additionalQuery['parcial'] = 0;
                $additionalQuery['reservation_rate'] = $reservationRate;
                $additionalQuery['diference'] = 0;
                $additionalQuery['description'] = trim(($additionalQuery['description'] ?? '') . ' Quincho adicional de la reserva #' . $bookingId);
                $additionalQuery['use_offer'] = !empty($additionalOffer['applicable']) ? 1 : 0;

                $additionalSlotId = $bookingSlotsModel->createSlot($this->buildSlotData($additional, 'confirmed'));
                if (!$additionalSlotId) {
                    $db->transRollback();
                    return $this->response->setJSON($this->setResponse(409, true, null, 'El quincho no está disponible en el horario seleccionado.'));
                }
                $bookingsModel->insert($additionalQuery);
                $additionalBookingId = $bookingsModel->getInsertID();
                $this->logAdminAction('create_booking', 'booking', $additionalBookingId, null, $additionalQuery);
                $bookingSlotsModel->update($additionalSlotId, ['booking_id' => $additionalBookingId]);
            }

            if (!empty($data->telefono)) {
                $existingCustomer = $customersModel->where('phone', $data->telefono)->first();
                $customerPayload = [
                    'name' => $data->nombre,
                    'phone' => $data->telefono,
                    'email' => $bookingEmail,
                    'offer' => 0,
                    'city' => $data->localidad ?? null,
                ];
                if (! $customersHasEmail) unset($customerPayload['email']);

                if ($existingCustomer) {
                    $customerUpdate = [
                        'name' => $data->nombre,
                        'city' => $data->localidad ?? null,
                    ];
                    if ($customersHasEmail) $customerUpdate['email'] = $bookingEmail ?: ($existingCustomer['email'] ?? null);
                    $customersModel->update($existingCustomer['id'], $customerUpdate);
                } else {
                    $customersModel->insert($customerPayload);
                }
            }

            $db->transCommit();
            $this->sendBookingEmail($bookingId);
            $matchOptions = is_array($data->matchOptions ?? null)
                ? $data->matchOptions
                : (is_object($data->matchOptions ?? null) ? json_decode(json_encode($data->matchOptions), true) : null);
            if (! empty($data->buscarJugadores) && is_array($matchOptions) && ! empty($matchOptions['enabled'])) {
                $organizerId = 0;
                if ($db->tableExists('player_accounts')) {
                    $organizer = $db->table('player_accounts')->groupStart()
                        ->where('email', strtolower((string) ($bookingEmail ?? '')))
                        ->orWhere('phone', $bookingPhone)
                        ->groupEnd()->get()->getRowArray();
                    $organizerId = (int) ($organizer['id'] ?? 0);
                }
                try {
                    $publication = new \App\Libraries\PlayerMatchPublicationService();
                    if ($publication->queue((int) $bookingId, $organizerId, $matchOptions)) {
                        $publication->publishIfEligible((int) $bookingId);
                    }
                } catch (\Throwable $exception) {
                    log_message('error', 'No se pudo publicar automáticamente el partido de la reserva #' . (int) $bookingId . ': ' . $exception->getMessage());
                }
            }
            return $this->response->setJSON($this->setResponse(null, null, ['bookingId' => (int) $bookingId], 'Respuesta exitosa'));
        } catch (\Exception $e) {
            if ($db->transStatus() === false) {
                $db->transRollback();
            }
            return  $this->response->setJSON($this->setResponse(404, true, null, $e->getMessage()));
        }
    }

    public function bookingPdf($bookingId)
    {
        $pdfLibrary = new PrintBookings();
        $bookingsModel = new BookingsModel();
        $mercadoPagoModel = new MercadoPagoModel();
        $fieldsModel = new FieldsModel();

        $booking = $bookingsModel->getBooking($bookingId);
        if (!$booking) {
            return $this->response->setStatusCode(404)->setBody('Reserva no encontrada.');
        }
        $mpPayment = $mercadoPagoModel->where('id_booking', $bookingId)->first();
        $mpPayment = $mpPayment ?? ['payment_id' => 'N/A', 'status' => 'N/A'];
        $slotModel = new BookingSlotsModel();
        $fromMinutes = $slotModel->timeToMinutes($booking['time_from']);
        $untilMinutes = $slotModel->timeToMinutes($booking['time_until']);
        if ($untilMinutes <= $fromMinutes) {
            $untilMinutes += 24 * 60;
        }
        $durationMinutes = $untilMinutes - $fromMinutes;

        //Generar PDF
        $printData = [
            'nombre' => $booking['name'],
            'telefono' => $booking['phone'],
            'fecha' => $booking['date'],
            'horario' => $this->normalizeTime($booking['time_from']) . ' a ' . $this->normalizeTime($booking['time_until']),
            'duracion' => minutesToHuman($durationMinutes),
            'cancha' => $fieldsModel->getField($booking['id_field'])['name'],
            'id_mercado_pago' => $mpPayment['payment_id'],
            'estado_pago' => $mpPayment['status'],
            'total_cancha' => $booking['total'],
            'pagado' => $booking['payment'],
            'saldo' => $booking['diference'],
            'detalle' => $booking['description'] ?? '',
        ];

        $pdf = $pdfLibrary->renderBooking($printData);

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $pdf['name'] . '"')
            ->setBody($pdf['content']);
    }

    public function generateReportPdf($user, $fechaDesde, $fechaHasta)
    {
        $usersModel = new UsersModel();
        $paymentsModel = new PaymentsModel();
        $customersModel = new CustomersModel();
        $bookingsModel = new BookingsModel();
        $pdfLibrary = new PrintBookings();

        $query = $paymentsModel->select('
            payments.*,
            bookings.payment as booking_payment,
            bookings.total as booking_total,
            bookings.total_payment as booking_total_payment
        ')
            ->join('bookings', 'bookings.id = payments.id_booking', 'left')
            ->where('date >=', $fechaDesde)
            ->where('date <=', $fechaHasta);

        if ($user !== 'all') {
            $query->where('id_user', $user);
        }

        $paymentsResult = $query->findAll();

        $payments = [];
        $seenPaymentKeys = [];

        foreach ($paymentsResult as $payment) {
            $bookingId = (int) ($payment['id_booking'] ?? 0);
            $paymentId = trim((string) ($payment['id_mercado_pago'] ?? ''));
            $rowId = (int) ($payment['id'] ?? 0);
            $dedupeKey = $bookingId . '|' . ($paymentId !== '' ? 'mp:' . $paymentId : 'row:' . $rowId);

            if (isset($seenPaymentKeys[$dedupeKey])) {
                continue;
            }
            $seenPaymentKeys[$dedupeKey] = true;

            $monto = (float)($payment['amount'] ?? 0);
            $metodo = strtolower(str_replace(' ', '_', (string)($payment['payment_method'] ?? '')));
            if ($monto <= 0 && $metodo === 'mercado_pago') {
                $monto = ($payment['booking_total_payment'] ?? 0) ? ($payment['booking_total'] ?? 0) : ($payment['booking_payment'] ?? 0);
            }
            $userName = null;
            if (!empty($payment['id_user'])) {
                $userName = $usersModel->getUserName($payment['id_user']);
            }
            $pago = [
                'fecha' => date("d/m/Y", strtotime($payment['date'])),
                'pago' => $monto,
                'usuario' => $userName ?: 'No informado',
                'idUsuario' => $payment['id_user'],
                'cliente' => $customersModel->getCustomerName($payment['id_customer']),
                'telefonoCliente' => $customersModel->getCustomerPhone($payment['id_customer']),
                'metodoPago' => $payment['payment_method'],
                'idMercadoPago' => $payment['id_mercado_pago'],
                'bookingId' => $bookingId,
                'totalReserva' => $payment['booking_total'],
            ];

            array_push($payments, $pago);
        }

        $mpBookings = $bookingsModel->select('bookings.date, bookings.payment, bookings.reservation, bookings.total, bookings.total_payment, bookings.payment_method, bookings.id, bookings.name as booking_name, bookings.phone as booking_phone, customers.name as customer_name, customers.phone as customer_phone')
            ->join('customers', 'customers.id = bookings.id_customer', 'left')
            ->join('payments', 'payments.id_booking = bookings.id', 'left')
            ->where('bookings.date >=', $fechaDesde)
            ->where('bookings.date <=', $fechaHasta)
            ->where('bookings.mp', 1)
            ->whereIn('bookings.payment_method', ['Mercado Pago', 'mercado_pago'])
            ->where('payments.id', null);

        if ($user !== 'all') {
            $mpBookings->where('bookings.created_by_user_id', $user);
        }

        $mpBookingsResult = $mpBookings->findAll();

        foreach ($mpBookingsResult as $b) {
            $monto = (float) ($b['payment'] ?? 0);
            if ($monto <= 0) {
                $monto = (float) ($b['reservation'] ?? 0);
            }
            $pago = [
                'fecha' => date("d/m/Y", strtotime($b['date'])),
                'pago' => $monto,
                'usuario' => 'CLIENTE',
                'idUsuario' => null,
                'cliente' => $b['customer_name'] ?? $b['booking_name'] ?? 'N/A',
                'telefonoCliente' => $b['customer_phone'] ?? $b['booking_phone'] ?? 'N/A',
                'metodoPago' => 'mercado_pago',
                'idMercadoPago' => null,
                'bookingId' => $b['id'],
                'totalReserva' => $b['total'],
            ];

            array_push($payments, $pago);
        }

        // Ajuste de consistencia para PDF: incluir diferencia faltante hasta bookings.payment.
        $paidByBooking = [];
        foreach ($payments as $p) {
            $bid = (int)($p['bookingId'] ?? 0);
            if ($bid <= 0) continue;
            $paidByBooking[$bid] = ($paidByBooking[$bid] ?? 0) + (float)($p['pago'] ?? 0);
        }

        $bookingsRangeQuery = $bookingsModel
            ->select('bookings.id, bookings.date, bookings.payment, bookings.total, bookings.payment_method, bookings.name as booking_name, bookings.phone as booking_phone, customers.name as customer_name, customers.phone as customer_phone')
            ->join('customers', 'customers.id = bookings.id_customer', 'left')
            ->where('bookings.date >=', $fechaDesde)
            ->where('bookings.date <=', $fechaHasta)
            ->where('bookings.annulled', 0);

        if ($user !== 'all') {
            $bookingsRangeQuery->where('bookings.created_by_user_id', $user);
        }

        $bookingsRange = $bookingsRangeQuery->findAll();

        foreach ($bookingsRange as $b) {
            $bookingId = (int)$b['id'];
            $bookingPaid = (float)($b['payment'] ?? 0);
            $alreadyPaid = (float)($paidByBooking[$bookingId] ?? 0);
            if ($bookingPaid > ($alreadyPaid + 0.0001)) {
                $missing = $bookingPaid - $alreadyPaid;
                $payments[] = [
                    'fecha' => date("d/m/Y", strtotime($b['date'])),
                    'pago' => $missing,
                    'usuario' => 'AJUSTE',
                    'idUsuario' => null,
                    'cliente' => $b['customer_name'] ?? $b['booking_name'] ?? 'N/A',
                    'telefonoCliente' => $b['customer_phone'] ?? $b['booking_phone'] ?? 'N/A',
                    'metodoPago' => $b['payment_method'] ?? 'N/D',
                    'idMercadoPago' => null,
                    'bookingId' => $bookingId,
                    'totalReserva' => $b['total'],
                ];
                $paidByBooking[$bookingId] = $bookingPaid;
            }
        }

        $pdf = $pdfLibrary->renderReports($payments);

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $pdf['name'] . '"')
            ->setBody($pdf['content']);
    }

    public function generatePaymentsReportPdf($fechaDesde, $fechaHasta)
    {
        $bookingsModel = new BookingsModel();
        $pdfLibrary = new PrintBookings();

        $bookings = $bookingsModel->where('date >=', $fechaDesde)
            ->where('date <=', $fechaHasta)
            ->findAll();

        $reservations = [];

        foreach ($bookings as $booking) {
            $fecha = date("d/m/Y", strtotime($booking['date']));
            $reservation = intval($booking['reservation']);

            if (array_key_exists($fecha, $reservations)) {
                $reservations[$fecha] += $reservation;
            } else {
                $reservations[$fecha] = $reservation;
            }
        }

        $result = [];

        foreach ($reservations as $fecha => $pago) {
            $result[] = [
                'fecha' => $fecha,
                'reserva' => $pago
            ];
        }

        $pdf = $pdfLibrary->renderPaymentsReports($result);

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $pdf['name'] . '"')
            ->setBody($pdf['content']);
    }


    public function setResponse($code = 200, $error = false, $data = null, $message = '')
    {
        $response = [
            'error' => $error,
            'code' => $code,
            'data' => $data,
            'message' => $message,
        ];

        return $response;
    }
}
