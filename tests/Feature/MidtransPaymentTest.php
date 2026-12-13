<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MidtransPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-test-secret-key';

    private const CLIENT_KEY = 'SB-Mid-client-test-public-key';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ServiceSeeder::class);
    }

    private function enableMidtrans(): void
    {
        config([
            'services.midtrans.server_key' => self::SERVER_KEY,
            'services.midtrans.client_key' => self::CLIENT_KEY,
            'services.midtrans.is_production' => false,
        ]);
    }

    private function makeWeighedExpressOrder(array $overrides = []): Order
    {
        $express = Service::where('code', 'EXPRESS')->firstOrFail();

        return Order::factory()->create(array_merge([
            'service_id' => $express->id,
            'status' => OrderStatus::Processing,
            'actual_weight_grams' => 2510,
            'billed_weight_kg' => '3.00',
            'applied_unit_price' => 7000,
            'applied_surcharge_percent' => 50,
            'final_amount' => 31500,
            'weighed_at' => CarbonImmutable::parse('2026-12-13 09:00:00', 'Asia/Jakarta')->utc(),
            'estimated_completion_at' => CarbonImmutable::parse('2026-12-14 09:00:00', 'Asia/Jakarta')->utc(),
            'payment_status' => PaymentStatus::Unpaid,
            'paid_at' => null,
        ], $overrides));
    }

    private function sign(string $orderId, string $statusCode, string $grossAmount): string
    {
        return hash('sha512', $orderId.$statusCode.$grossAmount.self::SERVER_KEY);
    }

    public function test_midtrans_endpoints_return_503_when_feature_flag_is_disabled(): void
    {
        config([
            'services.midtrans.server_key' => null,
            'services.midtrans.client_key' => null,
        ]);

        $order = $this->makeWeighedExpressOrder();

        $this->postJson(route('orders.pay.snap', $order->order_code))
            ->assertStatus(503);

        $this->postJson(route('payments.midtrans.notification'), [])
            ->assertStatus(503);
    }

    public function test_can_create_snap_token_for_weighed_unpaid_order_without_leaking_pii(): void
    {
        $this->enableMidtrans();

        $order = $this->makeWeighedExpressOrder([
            'customer_name' => 'Rahasia Pelanggan',
            'customer_phone' => '081299998888',
            'pickup_address' => 'Jl. Privasi No. 99',
        ]);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-demo-12345',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-demo-12345',
            ], 201),
        ]);

        $response = $this->postJson(route('orders.pay.snap', $order->order_code));

        $response
            ->assertOk()
            ->assertExactJson([
                'order_code' => $order->order_code,
                'final_amount' => 31500,
                'snap_token' => 'snap-token-demo-12345',
                'client_key' => self::CLIENT_KEY,
                'snap_js_url' => 'https://app.sandbox.midtrans.com/snap/snap.js',
            ]);

        $this->assertStringNotContainsString('Rahasia Pelanggan', $response->getContent());
        $this->assertStringNotContainsString('081299998888', $response->getContent());
        $this->assertStringNotContainsString('Jl. Privasi No. 99', $response->getContent());
        $this->assertStringNotContainsString(self::SERVER_KEY, $response->getContent());

        $order->refresh();
        $this->assertSame('snap-token-demo-12345', $order->snap_token);
        $this->assertStringStartsWith($order->order_code.'-', (string) $order->midtrans_order_id);
    }

    public function test_cannot_create_snap_token_if_order_not_weighed_already_paid_or_delivered(): void
    {
        $this->enableMidtrans();
        Http::fake();

        $unweighed = Order::factory()->create([
            'service_id' => Service::where('code', 'REGULER')->firstOrFail()->id,
            'status' => OrderStatus::WaitingPickup,
        ]);

        $paid = $this->makeWeighedExpressOrder([
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
        ]);

        $delivered = $this->makeWeighedExpressOrder([
            'status' => OrderStatus::Delivered,
            'delivered_at' => now(),
        ]);

        $this->postJson(route('orders.pay.snap', $unweighed->order_code))->assertStatus(422);
        $this->postJson(route('orders.pay.snap', $paid->order_code))->assertStatus(422);
        $this->postJson(route('orders.pay.snap', $delivered->order_code))->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_settlement_notification_marks_order_paid_and_counts_in_wib_daily_revenue(): void
    {
        $this->enableMidtrans();

        $order = $this->makeWeighedExpressOrder([
            'midtrans_order_id' => 'CK-20261213-SETTLE-1700000001',
            'snap_token' => 'snap-token-settle',
        ]);

        $grossAmount = '31500.00';

        $this->postJson(route('payments.midtrans.notification'), [
            'order_id' => $order->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'signature_key' => $this->sign($order->midtrans_order_id, '200', $grossAmount),
            'transaction_status' => 'settlement',
            'settlement_time' => '2026-12-13 14:30:00',
        ])
            ->assertOk()
            ->assertJson([
                'status' => 'updated',
                'payment_status' => 'paid',
            ]);

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertNotNull($order->paid_at);

        $staff = User::factory()->create();

        $this->actingAs($staff)
            ->getJson('/staff/reports/daily-revenue?date=2026-12-13')
            ->assertOk()
            ->assertJsonPath('total_revenue', 31500)
            ->assertJsonPath('paid_orders_count', 1);
    }

    public function test_pending_notification_is_excluded_from_daily_revenue_and_expire_reverts_to_unpaid(): void
    {
        $this->enableMidtrans();

        $order = $this->makeWeighedExpressOrder([
            'midtrans_order_id' => 'CK-20261213-PEND01-1700000002',
            'snap_token' => 'snap-token-pending',
        ]);

        $grossAmount = '31500.00';

        $this->postJson(route('payments.midtrans.notification'), [
            'order_id' => $order->midtrans_order_id,
            'status_code' => '201',
            'gross_amount' => $grossAmount,
            'signature_key' => $this->sign($order->midtrans_order_id, '201', $grossAmount),
            'transaction_status' => 'pending',
        ])
            ->assertOk()
            ->assertJson([
                'status' => 'updated',
                'payment_status' => 'pending',
            ]);

        $staff = User::factory()->create();

        $this->actingAs($staff)
            ->getJson('/staff/reports/daily-revenue?date=2026-12-13')
            ->assertOk()
            ->assertJsonPath('total_revenue', 0)
            ->assertJsonPath('paid_orders_count', 0);

        $this->postJson(route('payments.midtrans.notification'), [
            'order_id' => $order->midtrans_order_id,
            'status_code' => '202',
            'gross_amount' => $grossAmount,
            'signature_key' => $this->sign($order->midtrans_order_id, '202', $grossAmount),
            'transaction_status' => 'expire',
        ])
            ->assertOk()
            ->assertJson([
                'status' => 'updated',
                'payment_status' => 'unpaid',
            ]);

        $order->refresh();
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
        $this->assertNull($order->paid_at);
        $this->assertNull($order->snap_token);
    }

    public function test_notification_rejects_invalid_signature_and_amount_mismatch(): void
    {
        $this->enableMidtrans();

        $order = $this->makeWeighedExpressOrder([
            'midtrans_order_id' => 'CK-20261213-SEC001-1700000003',
            'snap_token' => 'snap-token-sec',
        ]);

        // Invalid signature -> 403
        $this->postJson(route('payments.midtrans.notification'), [
            'order_id' => $order->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => '31500.00',
            'signature_key' => 'forged-signature',
            'transaction_status' => 'settlement',
        ])->assertStatus(403);

        // Valid signature but tampered amount -> 422
        $wrongAmount = '1000.00';
        $this->postJson(route('payments.midtrans.notification'), [
            'order_id' => $order->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => $wrongAmount,
            'signature_key' => $this->sign($order->midtrans_order_id, '200', $wrongAmount),
            'transaction_status' => 'settlement',
        ])->assertStatus(422);

        $order->refresh();
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
    }

    public function test_duplicate_settlement_is_idempotent_and_delivered_order_stays_immutable(): void
    {
        $this->enableMidtrans();

        $paidOrder = $this->makeWeighedExpressOrder([
            'midtrans_order_id' => 'CK-20261213-IDEMP1-1700000004',
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => CarbonImmutable::parse('2026-12-13 10:00:00', 'Asia/Jakarta')->utc(),
        ]);

        $grossAmount = '31500.00';

        $this->postJson(route('payments.midtrans.notification'), [
            'order_id' => $paidOrder->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'signature_key' => $this->sign($paidOrder->midtrans_order_id, '200', $grossAmount),
            'transaction_status' => 'settlement',
            'settlement_time' => '2026-12-13 18:00:00',
        ])
            ->assertOk()
            ->assertJson([
                'status' => 'already_paid',
                'payment_status' => 'paid',
            ]);

        $this->assertSame(
            '2026-12-13 10:00:00',
            $paidOrder->refresh()->paid_at->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
        );

        $deliveredOrder = $this->makeWeighedExpressOrder([
            'status' => OrderStatus::Delivered,
            'delivered_at' => now(),
            'midtrans_order_id' => 'CK-20261213-DELIV1-1700000005',
            'payment_status' => PaymentStatus::Unpaid,
        ]);

        $this->postJson(route('payments.midtrans.notification'), [
            'order_id' => $deliveredOrder->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'signature_key' => $this->sign($deliveredOrder->midtrans_order_id, '200', $grossAmount),
            'transaction_status' => 'settlement',
        ])
            ->assertOk()
            ->assertJson([
                'status' => 'ignored_delivered',
                'payment_status' => 'unpaid',
            ]);

        $this->assertSame(PaymentStatus::Unpaid, $deliveredOrder->refresh()->payment_status);
    }
}
