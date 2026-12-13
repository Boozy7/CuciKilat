<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\MidtransService;
use App\Services\OrderWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class MidtransPaymentController extends Controller
{
    public function createSnapToken(string $orderCode, MidtransService $midtrans): JsonResponse
    {
        if (! $midtrans->isEnabled()) {
            return response()->json([
                'message' => 'Pembayaran online Midtrans belum diaktifkan.',
            ], 503);
        }

        $order = Order::query()
            ->with('service')
            ->where('order_code', strtoupper(trim($orderCode)))
            ->first();

        if ($order === null) {
            return response()->json([
                'message' => 'Kode order tidak ditemukan.',
            ], 404);
        }

        try {
            $result = $midtrans->createSnapToken($order);
        } catch (RuntimeException) {
            return response()->json([
                'message' => 'Layanan pembayaran sedang tidak dapat dihubungi. Silakan coba lagi.',
            ], 502);
        }

        return response()->json([
            'order_code' => $order->order_code,
            'final_amount' => $order->final_amount,
            'snap_token' => $result['snap_token'],
            'client_key' => $midtrans->clientKey(),
            'snap_js_url' => $midtrans->snapJsUrl(),
        ]);
    }

    public function notification(
        Request $request,
        MidtransService $midtrans,
        OrderWorkflowService $workflow,
    ): JsonResponse {
        if (! $midtrans->isEnabled()) {
            return response()->json([
                'message' => 'Pembayaran online Midtrans belum diaktifkan.',
            ], 503);
        }

        $validated = $request->validate([
            'order_id' => ['required', 'string', 'max:64'],
            'status_code' => ['required', 'string', 'max:16'],
            'gross_amount' => ['required', 'string', 'max:32'],
            'signature_key' => ['required', 'string', 'max:255'],
            'transaction_status' => ['required', 'string', 'max:32'],
            'fraud_status' => ['nullable', 'string', 'max:32'],
            'settlement_time' => ['nullable', 'string', 'max:64'],
        ]);

        $outcome = $midtrans->handleNotification($validated, $workflow);

        return match ($outcome['result']) {
            'invalid_signature' => response()->json(['message' => 'Signature tidak valid.'], 403),
            'not_found' => response()->json(['message' => 'Transaksi tidak ditemukan.'], 404),
            'amount_mismatch' => response()->json(['message' => 'Nominal pembayaran tidak sesuai tagihan.'], 422),
            default => response()->json([
                'status' => $outcome['result'],
                'payment_status' => $outcome['order']?->payment_status->value,
            ]),
        };
    }
}
