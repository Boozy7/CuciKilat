<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class MidtransService
{
    public function isEnabled(): bool
    {
        return $this->serverKey() !== '' && $this->clientKey() !== '';
    }

    public function serverKey(): string
    {
        return trim((string) config('services.midtrans.server_key', ''));
    }

    public function clientKey(): string
    {
        return trim((string) config('services.midtrans.client_key', ''));
    }

    public function isProduction(): bool
    {
        return (bool) config('services.midtrans.is_production', false);
    }

    public function snapApiUrl(): string
    {
        return $this->isProduction()
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
    }

    public function snapJsUrl(): string
    {
        return $this->isProduction()
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js';
    }

    /**
     * @return array{snap_token: string, midtrans_order_id: string, redirect_url: ?string}
     */
    public function createSnapToken(Order $order): array
    {
        if (! $order->isWeighed()) {
            throw ValidationException::withMessages([
                'order' => ['Tagihan belum tersedia. Order baru dapat dibayar setelah ditimbang petugas.'],
            ]);
        }

        if ($order->isDelivered()) {
            throw ValidationException::withMessages([
                'order' => ['Order yang sudah diserahkan tidak dapat diubah.'],
            ]);
        }

        if ($order->isPaid()) {
            throw ValidationException::withMessages([
                'order' => ['Order ini sudah berstatus lunas.'],
            ]);
        }

        $order->loadMissing('service');

        $midtransOrderId = "{$order->order_code}-".now()->timestamp.strtoupper(Str::random(4));

        $response = Http::withBasicAuth($this->serverKey(), '')
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->post($this->snapApiUrl(), [
                'transaction_details' => [
                    'order_id' => $midtransOrderId,
                    'gross_amount' => (int) $order->final_amount,
                ],
                'item_details' => [
                    [
                        'id' => $order->service->code,
                        'price' => (int) $order->final_amount,
                        'quantity' => 1,
                        'name' => Str::limit("CuciKilat - {$order->service->name} ({$order->order_code})", 50, ''),
                    ],
                ],
                'customer_details' => [
                    'first_name' => $order->customer_name,
                    'phone' => $order->customer_phone,
                ],
            ]);

        $token = $response->json('token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Gagal membuat transaksi pembayaran Midtrans.');
        }

        $order->update([
            'midtrans_order_id' => $midtransOrderId,
            'snap_token' => $token,
        ]);

        return [
            'snap_token' => $token,
            'midtrans_order_id' => $midtransOrderId,
            'redirect_url' => is_string($response->json('redirect_url')) ? $response->json('redirect_url') : null,
        ];
    }

    public function verifySignature(
        string $orderId,
        string $statusCode,
        string $grossAmount,
        string $signatureKey,
    ): bool {
        if ($this->serverKey() === '' || $signatureKey === '') {
            return false;
        }

        $expected = hash('sha512', $orderId.$statusCode.$grossAmount.$this->serverKey());

        return hash_equals($expected, $signatureKey);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{result: string, order: ?Order}
     */
    public function handleNotification(array $payload, OrderWorkflowService $workflow): array
    {
        $midtransOrderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $grossAmount = (string) ($payload['gross_amount'] ?? '');
        $signatureKey = (string) ($payload['signature_key'] ?? '');
        $transactionStatus = strtolower((string) ($payload['transaction_status'] ?? ''));
        $fraudStatus = isset($payload['fraud_status']) ? strtolower((string) $payload['fraud_status']) : null;

        if (! $this->verifySignature($midtransOrderId, $statusCode, $grossAmount, $signatureKey)) {
            return ['result' => 'invalid_signature', 'order' => null];
        }

        $order = Order::query()
            ->with('service')
            ->where('midtrans_order_id', $midtransOrderId)
            ->first();

        if ($order === null) {
            return ['result' => 'not_found', 'order' => null];
        }

        if (! is_numeric($grossAmount) || (int) round((float) $grossAmount) !== (int) $order->final_amount) {
            return ['result' => 'amount_mismatch', 'order' => $order];
        }

        if ($order->isDelivered()) {
            return ['result' => 'ignored_delivered', 'order' => $order];
        }

        if ($order->isPaid()) {
            return ['result' => 'already_paid', 'order' => $order];
        }

        $targetStatus = $this->mapTransactionStatus($transactionStatus, $fraudStatus);

        if ($targetStatus === null) {
            return ['result' => 'ignored', 'order' => $order];
        }

        $paidAt = null;

        if ($targetStatus === PaymentStatus::Paid) {
            $paidAt = $this->parseSettlementTime($payload['settlement_time'] ?? null);
        }

        $updated = $workflow->updatePaymentStatus($order, $targetStatus, $paidAt);

        if ($targetStatus === PaymentStatus::Unpaid && $updated->snap_token !== null) {
            $updated->update(['snap_token' => null]);
        }

        return ['result' => 'updated', 'order' => $updated->refresh()->load('service')];
    }

    private function mapTransactionStatus(string $transactionStatus, ?string $fraudStatus): ?PaymentStatus
    {
        return match ($transactionStatus) {
            'settlement' => PaymentStatus::Paid,
            'capture' => $fraudStatus === 'challenge' ? PaymentStatus::Pending : PaymentStatus::Paid,
            'pending' => PaymentStatus::Pending,
            'deny', 'cancel', 'expire', 'failure' => PaymentStatus::Unpaid,
            default => null,
        };
    }

    private function parseSettlementTime(mixed $settlementTime): CarbonImmutable
    {
        if (is_string($settlementTime) && trim($settlementTime) !== '') {
            try {
                return CarbonImmutable::parse($settlementTime, DailyRevenueReportService::REPORT_TIMEZONE)->utc();
            } catch (Throwable) {
                // Fallback ke waktu server saat format settlement_time tidak valid.
            }
        }

        return now()->toImmutable();
    }
}
