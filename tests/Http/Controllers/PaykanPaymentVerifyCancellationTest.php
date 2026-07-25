<?php

namespace IRPayment\Tests\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use IRPayment\Enums\PaymentStatus;
use IRPayment\Events\PaymentFailed;
use IRPayment\Events\PaymentVerified;
use IRPayment\Facades\IRPayment;
use IRPayment\Models\Payment;
use IRPayment\Tests\TestCase;
use Workbench\App\Models\Order;

use function Orchestra\Testbench\workbench_path;

class PaykanPaymentVerifyCancellationTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations()
    {
        $this->loadMigrationsFrom(
            workbench_path('database/migrations')
        );
    }

    public function test_payment_verification_canceled_without_calling_driver(): void
    {
        Event::fake();

        $order = Order::factory()->create();

        $payment = Payment::factory()
            ->processing()
            ->for($order, 'paymentable')
            ->create();

        IRPayment::shouldReceive('driver')->never();

        $response = $this->get(route('irpayment.payment.paykan.verify', [
            'ref_num' => $payment->authority_key,
            'order_id' => (string) $order->id,
            'tracking_code' => 'None',
            'status' => 'CANCELLED',
            'card_no' => 'None',
            'hashed_card_no' => 'None',
        ]));

        $payment->refresh();

        $response->assertOk();

        $response->assertViewIs('irpayment::invalid');
        $response->assertViewHas(
            'payment',
            fn (Payment $actualPayment) => $actualPayment->is($payment)
        );

        $this->assertSame(PaymentStatus::FAILED, $payment->status);

        Http::assertNothingSent();
        Event::assertDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentVerified::class);
    }
}
