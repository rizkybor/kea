<?php

namespace Tests\Feature;

use App\Modules\Commerce\Enums\OrderStatus;
use App\Modules\Commerce\Enums\VoucherType;
use App\Modules\Commerce\Gateways\SimulatorGateway;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Voucher;
use App\Modules\Identity\Models\User;
use App\Modules\Learning\Models\Enrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCatalog;
use Tests\TestCase;

class CheckoutFlowTest extends TestCase
{
    use BuildsCatalog, RefreshDatabase;

    public function test_learner_can_checkout_with_voucher_and_gets_enrolled_after_payment(): void
    {
        $program = $this->program();
        $cohort = $this->cohort($program);
        $voucher = Voucher::create(['code' => 'KEAHEMAT', 'type' => VoucherType::Percent, 'value' => 10, 'max_discount' => 300_000]);
        $learner = $this->user();
        Sanctum::actingAs($learner);

        $uuid = $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.discount', 0)
            ->assertJsonPath('data.total', 4_000_000)
            ->json('data.uuid');

        $this->assertSame(1, $cohort->fresh()->seats_taken);

        $this->postJson("/api/v1/orders/{$uuid}/vouchers", ['code' => 'keahemat'])
            ->assertOk()
            ->assertJsonPath('data.discount', 300_000)
            ->assertJsonPath('data.total', 3_700_000);

        $this->postJson("/api/v1/orders/{$uuid}/pay", ['method' => 'va', 'customer_name' => 'Sari', 'customer_phone' => '081234567890'])
            ->assertOk()
            ->assertJsonPath('data.payment_instruction.method', 'va')
            ->assertJsonPath('data.status', 'pending');

        $this->postJson("/api/v1/orders/{$uuid}/simulate-payment")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseHas('enrollments', ['user_id' => $learner->id, 'program_id' => $program->id, 'cohort_id' => $cohort->id, 'status' => 'active']);
        $this->assertSame(1, $voucher->fresh()->used_count);
        $this->assertSame(1, $cohort->fresh()->seats_taken);
    }

    public function test_repeated_checkout_reuses_the_pending_order(): void
    {
        $program = $this->program();
        $cohort = $this->cohort($program);
        Sanctum::actingAs($this->user());

        $first = $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])->assertCreated()->json('data.uuid');
        $second = $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])->assertOk()->json('data.uuid');

        $this->assertSame($first, $second);
        $this->assertSame(1, $cohort->fresh()->seats_taken);
    }

    public function test_full_cohort_is_rejected_with_conflict(): void
    {
        $program = $this->program();
        $cohort = $this->cohort($program, ['quota' => 1, 'seats_taken' => 1]);
        Sanctum::actingAs($this->user());

        $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])
            ->assertStatus(409)
            ->assertJsonPath('code', 'cohort_full');
    }

    public function test_unverified_user_cannot_checkout(): void
    {
        $program = $this->program();
        $cohort = $this->cohort($program);
        Sanctum::actingAs($this->user(verified: false));

        $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])
            ->assertForbidden()
            ->assertJsonPath('code', 'email_unverified');
    }

    public function test_duplicate_webhooks_create_a_single_enrollment(): void
    {
        $program = $this->program();
        $cohort = $this->cohort($program);
        Sanctum::actingAs($this->user());

        $uuid = $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])->json('data.uuid');
        $this->postJson("/api/v1/orders/{$uuid}/pay", ['method' => 'qris', 'customer_name' => 'Sari', 'customer_phone' => '081234567890'])->assertOk();

        $simulator = app(SimulatorGateway::class);
        $body = json_encode($simulator->settlementPayload(Order::where('uuid', $uuid)->firstOrFail()));

        foreach ([1, 2] as $attempt) {
            $this->call('POST', '/api/v1/webhooks/simulator', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_SIMULATOR_SIGNATURE' => $simulator->sign($body),
            ], $body)->assertOk();
        }

        $this->assertSame(1, Enrollment::count());
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_webhook_with_invalid_signature_is_rejected(): void
    {
        $this->postJson('/api/v1/webhooks/simulator', ['order_id' => 'x', 'transaction_id' => 'y', 'gross_amount' => '1', 'transaction_status' => 'settlement'], ['X-Simulator-Signature' => 'salah'])
            ->assertForbidden();
    }

    public function test_midtrans_webhook_is_rejected_when_server_key_is_not_configured(): void
    {
        config(['payment.midtrans.server_key' => null]);
        $uuid = $this->pendingOrderUuid();

        $this->postJson('/api/v1/webhooks/midtrans', $this->midtransSettlement($uuid, serverKey: ''))
            ->assertForbidden();

        $this->assertSame(OrderStatus::Pending, Order::where('uuid', $uuid)->first()->status);
        $this->assertSame(0, Enrollment::count());
    }

    public function test_midtrans_webhook_signed_with_server_key_marks_order_paid(): void
    {
        config(['payment.midtrans.server_key' => 'SB-Mid-server-test']);
        $uuid = $this->pendingOrderUuid();

        $this->postJson('/api/v1/webhooks/midtrans', $this->midtransSettlement($uuid, serverKey: 'SB-Mid-server-test'))
            ->assertOk();

        $this->assertSame(OrderStatus::Paid, Order::where('uuid', $uuid)->first()->status);
    }

    public function test_learner_cannot_use_a_one_time_voucher_on_two_pending_orders(): void
    {
        $voucher = Voucher::create(['code' => 'SEKALI', 'type' => VoucherType::Fixed, 'value' => 250_000]);
        $learner = $this->user();
        $first = $this->orderWithVoucher($learner, 'SEKALI');
        $second = $this->orderWithVoucher($learner, 'SEKALI');

        $this->payOrder($first)->assertOk();
        $this->payOrder($second)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'voucher_invalid')
            ->assertJsonPath('errors.code.0', 'Voucher ini sudah pernah kamu pakai.');

        $this->assertNull(Order::where('uuid', $second)->first()->payment_instruction);
        $this->assertSame(0, $voucher->fresh()->used_count);
    }

    public function test_voucher_quota_counts_orders_waiting_for_payment(): void
    {
        Voucher::create(['code' => 'TERBATAS', 'type' => VoucherType::Fixed, 'value' => 250_000, 'quota' => 1]);
        $early = $this->orderWithVoucher($this->user(), 'TERBATAS');
        $late = $this->orderWithVoucher($this->user(), 'TERBATAS');

        $this->payOrder($early)->assertOk();
        $this->payOrder($late)
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Kuota voucher sudah habis.');

        $program = $this->program();
        $cohort = $this->cohort($program);
        Sanctum::actingAs($this->user());
        $third = $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])->json('data.uuid');
        $this->postJson("/api/v1/orders/{$third}/vouchers", ['code' => 'TERBATAS'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Kuota voucher sudah habis.');
    }

    public function test_expired_payment_reservation_releases_voucher_quota(): void
    {
        Voucher::create(['code' => 'TERBATAS', 'type' => VoucherType::Fixed, 'value' => 250_000, 'quota' => 1]);
        $abandoned = $this->orderWithVoucher($this->user(), 'TERBATAS');
        $next = $this->orderWithVoucher($this->user(), 'TERBATAS');

        $this->payOrder($abandoned)->assertOk();
        Order::where('uuid', $abandoned)->update(['reserved_until' => now()->subMinute()]);

        $this->payOrder($next)->assertOk()->assertJsonPath('data.payment_instruction.method', 'va');
    }

    public function test_voucher_deactivated_after_applying_is_rejected_at_payment(): void
    {
        $voucher = Voucher::create(['code' => 'PROMO', 'type' => VoucherType::Fixed, 'value' => 250_000]);
        $uuid = $this->orderWithVoucher($this->user(), 'PROMO');
        $voucher->update(['is_active' => false]);

        $this->payOrder($uuid)->assertUnprocessable()->assertJsonPath('code', 'voucher_invalid');
    }

    public function test_underpaid_settlement_does_not_mark_order_paid(): void
    {
        $program = $this->program();
        $cohort = $this->cohort($program);
        Sanctum::actingAs($this->user());

        $uuid = $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])->json('data.uuid');
        $this->postJson("/api/v1/orders/{$uuid}/pay", ['method' => 'va', 'customer_name' => 'Sari', 'customer_phone' => '081234567890']);

        $simulator = app(SimulatorGateway::class);
        $payload = ['gross_amount' => '1000'] + $simulator->settlementPayload(Order::where('uuid', $uuid)->firstOrFail());
        $body = json_encode($payload);

        $this->call('POST', '/api/v1/webhooks/simulator', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIMULATOR_SIGNATURE' => $simulator->sign($body),
        ], $body)->assertOk();

        $this->assertSame(OrderStatus::Pending, Order::where('uuid', $uuid)->first()->status);
        $this->assertSame(0, Enrollment::count());
    }

    public function test_expired_reservation_releases_the_seat(): void
    {
        $program = $this->program();
        $cohort = $this->cohort($program);
        Sanctum::actingAs($this->user());

        $uuid = $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])->json('data.uuid');
        $this->travel(31)->minutes();

        $this->artisan('orders:expire-reservations')->assertSuccessful();

        $this->assertSame(OrderStatus::Expired, Order::where('uuid', $uuid)->first()->status);
        $this->assertSame(0, $cohort->fresh()->seats_taken);
    }

    public function test_user_cannot_view_another_users_order(): void
    {
        $program = $this->program();
        $cohort = $this->cohort($program);
        Sanctum::actingAs($this->user());
        $uuid = $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])->json('data.uuid');

        Sanctum::actingAs($this->user());

        $this->getJson("/api/v1/orders/{$uuid}")->assertForbidden();
    }

    private function orderWithVoucher(User $learner, string $voucherCode): string
    {
        $program = $this->program();
        $cohort = $this->cohort($program);
        Sanctum::actingAs($learner);

        $uuid = $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])->json('data.uuid');
        $this->postJson("/api/v1/orders/{$uuid}/vouchers", ['code' => $voucherCode])->assertOk();

        return $uuid;
    }

    private function payOrder(string $uuid): TestResponse
    {
        Sanctum::actingAs(Order::where('uuid', $uuid)->firstOrFail()->user);

        return $this->postJson("/api/v1/orders/{$uuid}/pay", ['method' => 'va', 'customer_name' => 'Sari', 'customer_phone' => '081234567890']);
    }

    private function pendingOrderUuid(): string
    {
        $program = $this->program();
        $cohort = $this->cohort($program);
        Sanctum::actingAs($this->user());

        return $this->postJson('/api/v1/orders', ['program' => $program->slug, 'cohort_id' => $cohort->id])->json('data.uuid');
    }

    /**
     * @return array<string, string>
     */
    private function midtransSettlement(string $orderUuid, string $serverKey): array
    {
        $grossAmount = Order::where('uuid', $orderUuid)->firstOrFail()->total.'.00';

        return [
            'order_id' => $orderUuid,
            'transaction_id' => 'tx-'.$orderUuid,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'signature_key' => hash('sha512', $orderUuid.'200'.$grossAmount.$serverKey),
        ];
    }
}
