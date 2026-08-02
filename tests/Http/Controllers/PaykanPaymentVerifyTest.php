<?php

namespace IRPayment\Tests\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use IRPayment\DTO\VerificationValueObject;
use IRPayment\Enums\PaymentStatus;
use IRPayment\Events\PaymentFailed;
use IRPayment\Events\PaymentVerified;
use IRPayment\Facades\IRPayment;
use IRPayment\Models\Payment;
use IRPayment\Tests\TestCase;
use Workbench\App\Models\Order;

use function Orchestra\Testbench\workbench_path;

class PaykanPaymentVerifyTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations()
    {
        $this->loadMigrationsFrom(
            workbench_path('database/migrations')
        );
    }

    public function test_payment_verify_in_happy_path(): void
    {
        Event::fake();

        $order = Order::factory()->create();

        $payment = Payment::factory()
            ->processing()
            ->for($order, 'paymentable')
            ->create();

        $verification = new VerificationValueObject(
            code: 100,
            message: 'Payment verified.',
            cardHash: $cardHash = hash('sha256', '6037991234561234'),
            cardMask: '6037******1234',
            referenceId: 654321,
        );

        IRPayment::shouldReceive('driver->verify')
            ->once()
            ->with($payment->amount, [
                'order_id' => (string) $order->id,
                'tracking_code' => '654321',
                'ref_num' => $payment->authority_key,
                'card_no' => '6037991234561234',
                'hashed_card_no' => '6037******1234',
            ])
            ->andReturn($verification);

        $response = $this->get(route('irpayment.payment.paykan.verify', [
            'ref_num' => $payment->authority_key,
            'order_id' => (string) $order->id,
            'tracking_code' => '654321',
            'status' => 'CONFIRMED',
            'card_no' => '6037991234561234',
            'hashed_card_no' => '6037******1234',
        ]));

        $payment->refresh();

        $response->assertOk();
        $response->assertViewIs('irpayment::verify');
        $response->assertViewHasAll([
            'payment' => fn (Payment $actualPayment) => $actualPayment->is($payment),
            'verification' => fn (VerificationValueObject $actualVerification) => $actualVerification->code === 100
                && $actualVerification->referenceId === 654321,
        ]);

        $this->assertSame(PaymentStatus::COMPLETE, $payment->status);
        $this->assertSame(100, $payment->code);
        $this->assertSame(654321, $payment->reference_id);
        $this->assertSame($cardHash, $payment->card_hash);
        $this->assertSame('6037******1234', $payment->card_mask);

        Http::assertNothingSent();

        Event::assertNotDispatched(PaymentFailed::class);
        Event::assertDispatched(PaymentVerified::class);
    }

    public function test_completed_payment_is_returned_without_calling_driver_verify(): void
    {
        Event::fake();

        $order = Order::factory()->create();

        $payment = Payment::factory()
            ->complete()
            ->for($order, 'paymentable')
            ->state([
                'code' => 100,
                'reference_id' => 654321,
                'card_hash' => $cardHash = hash('sha256', '6037991234561234'),
                'card_mask' => '6037******1234',
            ])
            ->create();

        IRPayment::shouldReceive('driver')->never();

        $response = $this->get(route('irpayment.payment.paykan.verify', [
            'ref_num' => $payment->authority_key,
            'order_id' => (string) $order->id,
            'tracking_code' => '654321',
            'status' => 'CONFIRMED',
            'card_no' => '6037991234561234',
            'hashed_card_no' => '6037******1234',
        ]));

        $payment->refresh();

        $response->assertOk();
        $response->assertViewIs('irpayment::verify');
        $response->assertViewHasAll([
            'payment' => fn (Payment $actualPayment) => $actualPayment->is($payment),
            'verification' => fn (VerificationValueObject $actualVerification) => $actualVerification->code === 100
                && $actualVerification->referenceId === 654321
                && $actualVerification->cardHash === $cardHash
                && $actualVerification->cardMask === '6037******1234',
        ]);

        $this->assertSame(PaymentStatus::COMPLETE, $payment->status);

        Http::assertNothingSent();

        Event::assertNotDispatched(PaymentFailed::class);
        Event::assertDispatched(PaymentVerified::class);
    }
}
