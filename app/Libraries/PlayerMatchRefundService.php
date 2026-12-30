<?php

namespace App\Libraries;

use App\Models\MercadoPagoKeysModel;

use MercadoPago\Refund;
use MercadoPago\SDK;

/**
 * Cola y procesa devoluciones de aportes individuales de partidos cancelados.
 * Una devolución solo pasa a "refunded" cuando Mercado Pago devuelve un ID.
 */
class PlayerMatchRefundService
{
    private $db;

    public function __construct()
    {
        $this->db = \Config\Database::connect();
    }

    public function queueForCancelledMatch(int $matchId): int
    {
        if ($matchId <= 0 || ! $this->db->tableExists('player_match_auto_refunds') || ! $this->db->tableExists('player_match_participant_payments')) return 0;
        $rows = $this->db->table('player_match_participant_payments p')
            ->select('p.participant_id, p.player_id, p.amount, p.provider_payment_id, p.provider')
            ->where('p.match_id', $matchId)
            ->where('p.status', 'approved')
            ->get()->getResultArray();
        $queued = 0;
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $paymentId = trim((string) ($row['provider_payment_id'] ?? ''));
            $data = [
                'match_id' => $matchId,
                'participant_id' => (int) ($row['participant_id'] ?? 0),
                'player_id' => (int) ($row['player_id'] ?? 0),
                'payment_id' => $paymentId !== '' && ctype_digit($paymentId) ? (int) $paymentId : null,
                'amount' => round((float) ($row['amount'] ?? 0), 2),
                'provider' => (string) ($row['provider'] ?? 'mercadopago'),
                'status' => $paymentId !== '' ? 'pending' : 'pending',
                'last_error' => $paymentId === '' ? 'El pago aprobado no tiene identificador de Mercado Pago.' : null,
                'requested_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            try {
                $inserted = $this->db->table('player_match_auto_refunds')->ignore(true)->insert($data);
                if ($inserted) $queued++;
            } catch (\Throwable $exception) {
                log_message('error', 'No se pudo encolar la devolución del partido: ' . $exception->getMessage());
            }
        }
        return $queued;
    }

    public function processPending(int $limit = 20): array
    {
        if (! $this->db->tableExists('player_match_auto_refunds')) return ['processed' => 0, 'refunded' => 0, 'failed' => 0];
        $rows = $this->db->table('player_match_auto_refunds')
            ->groupStart()->whereIn('status', ['pending', 'failed'])->orGroupStart()->where('status', 'processing')->where('updated_at <=', date('Y-m-d H:i:s', strtotime('-10 minutes')))->groupEnd()->groupEnd()
            ->where('attempts <', 3)
            ->orderBy('updated_at', 'ASC')
            ->get(max(1, min(100, $limit)))->getResultArray();
        $result = ['processed' => 0, 'refunded' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $result['processed']++;
            $id = (int) $row['id'];
            $now = date('Y-m-d H:i:s');
            $this->db->table('player_match_auto_refunds')->where('id', $id)->whereIn('status', ['pending', 'failed'])->set([
                'status' => 'processing', 'attempts' => (int) ($row['attempts'] ?? 0) + 1, 'updated_at' => $now,
            ])->update();

            $paymentId = (string) ((int) ($row['payment_id'] ?? 0));
            if ((int) ($row['payment_id'] ?? 0) <= 0) {
                $this->markFailed($id, 'No hay un identificador válido de Mercado Pago para solicitar la devolución.', $now);
                $match = $this->matchForAdmin((int) ($row['match_id'] ?? 0));
                if ($match && (int) ($row['attempts'] ?? 0) === 0) (new PlayerEmailService())->sendAdminRefundFailure($match, $row);
                $result['failed']++;
                continue;
            }

            try {
                $keys = (new MercadoPagoKeysModel())->first();
                if (empty($keys['access_token'])) throw new \RuntimeException('Mercado Pago no está configurado.');
                SDK::setAccessToken($keys['access_token']);
                $refund = new Refund(['payment_id' => $paymentId]);
                $refund->amount = round((float) ($row['amount'] ?? 0), 2);
                if (! $refund->save() || empty($refund->id)) {
                    $error = method_exists($refund, 'Error') ? (string) $refund->Error() : 'Mercado Pago no confirmó la devolución.';
                    throw new \RuntimeException($error !== '' ? $error : 'Mercado Pago no confirmó la devolución.');
                }
                $this->db->table('player_match_auto_refunds')->where('id', $id)->update([
                    'status' => 'refunded', 'provider_refund_id' => (string) $refund->id, 'last_error' => null, 'processed_at' => $now, 'updated_at' => $now,
                ]);
                $result['refunded']++;
            } catch (\Throwable $exception) {
                $this->markFailed($id, 'No se pudo confirmar la devolución con Mercado Pago.', $now, $exception->getMessage());
                $match = $this->matchForAdmin((int) ($row['match_id'] ?? 0));
                if ($match && (int) ($row['attempts'] ?? 0) === 0) (new PlayerEmailService())->sendAdminRefundFailure($match, $row);
                $result['failed']++;
                log_message('error', 'Devolución de partido: fallo técnico en Mercado Pago: ' . $exception->getMessage());
            }
        }
        return $result;
    }

    public function pendingForAdmin(int $limit = 100): array
    {
        if (! $this->db->tableExists('player_match_auto_refunds')) return [];
        return $this->db->table('player_match_auto_refunds r')
            ->select('r.*, m.status AS match_status, b.date, b.time_from, b.time_until, s.name AS service_name, p.first_name, p.last_name, p.email')
            ->join('player_matches m', 'm.id = r.match_id', 'left')
            ->join('bookings b', 'b.id = m.booking_id', 'left')
            ->join('fields f', 'f.id = b.id_field', 'left')
            ->join('services s', 's.code = f.service_type', 'left')
            ->join('player_accounts p', 'p.id = r.player_id', 'left')
            ->whereIn('r.status', ['pending', 'processing', 'failed'])
            ->orderBy('r.updated_at', 'ASC')
            ->get(max(1, min(250, $limit)))->getResultArray();
    }

    private function markFailed(int $id, string $message, string $now, string $technical = ''): void
    {
        $this->db->table('player_match_auto_refunds')->where('id', $id)->update(['status' => 'failed', 'last_error' => $message, 'updated_at' => $now]);
        if ($technical !== '') log_message('error', 'Detalle técnico de devolución pendiente: ' . $technical);
    }

    private function matchForAdmin(int $matchId): ?array
    {
        if ($matchId <= 0) return null;
        return $this->db->table('player_matches m')->select('m.id, b.date, b.time_from, b.time_until, s.name AS service_name')->join('bookings b', 'b.id = m.booking_id', 'left')->join('fields f', 'f.id = b.id_field', 'left')->join('services s', 's.code = f.service_type', 'left')->where('m.id', $matchId)->get()->getRowArray() ?: null;
    }
}
