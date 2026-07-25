<?php

namespace IRPayment\Tests\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use IRPayment\DTO\VerificationValueObject;
use IRPayment\Enums\PaymentStatus;
use IRPayment\Events\PaymentCanceled;
use IRPayment\Events\PaymentFailed;
use IRPayment\Events\PaymentVerified;
use IRPayment\Exceptions\PaymentDriverException;
use IRPayment\Facades\IRPayment;
use IRPayment\Models\Payment;
use IRPayment\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Workbench\App\Models\Order;

use function Orchestra\Testbench\workbench_path;

class PaykanPaymentVerifyFailureTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations()
    {
        $this->loadMigrationsFrom(
            workbench_path('database/migrations')
        );
    }

    public function test_payment_verification_failed(): void
    {
        Event::fake();

        $order = Order::factory()->create();

        $payment = Payment::factory()
            ->processing()
            ->for($order, 'paymentable')
            ->create();

        $verification = new VerificationValueObject(
            code: 400,
            message: 'Paykan verification failed.',
        );

        IRPayment::shouldReceive('driver->verify')
            ->once()
            ->with($payment->amount, [
                'order_id' => (string) $order->id,
                'tracking_code' => '123456',
                'ref_num' => $payment->authority_key,
                'card_no' => null,
                'hashed_card_no' => null,
            ])
            ->andReturn($verification);

        $response = $this->get(route('irpayment.payment.paykan.verify', [
            'ref_num' => $payment->authority_key,
            'order_id' => (string) $order->id,
            'tracking_code' => '123456',
            'status' => 'CONFIRMED',
        ]));

        $payment->refresh();

        $response->assertViewIs('irpayment::invalid');

        $this->assertSame(PaymentStatus::FAILED, $payment->status);
        $this->assertSame(400, $payment->code);

        Http::assertNothingSent();
        Event::assertDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentVerified::class);
    }

    public function test_failed_callback_with_none_values_does_not_call_driver(): void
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
            'status' => 'FAILED',
            'card_no' => 'None',
            'hashed_card_no' => 'None',
        ]));

        $payment->refresh();

        $response->assertOk();
        $response->assertViewIs('irpayment::invalid');
        $response->assertViewHasAll([
            'payment' => fn (Payment $actualPayment) => $actualPayment->is($payment),
            'verification' => fn (VerificationValueObject $actualVerification) => $actualVerification->code === 508
                && $actualVerification->referenceId === null
                && $actualVerification->cardHash === null
                && $actualVerification->cardMask === null,
        ]);
        $response->assertViewMissing('errors');

        $this->assertSame(PaymentStatus::FAILED, $payment->status);
        $this->assertSame(508, $payment->code);

        Http::assertNothingSent();
        Event::assertDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentCanceled::class);
        Event::assertNotDispatched(PaymentVerified::class);
    }

    public static function driverThrowableProvider(): array
    {
        return [
            'payment driver exception' => [PaymentDriverException::class, 500],
            'runtime exception' => [\RuntimeException::class, 0],
            'php error' => [\Error::class, 0],
        ];
    }

    #[DataProvider('driverThrowableProvider')]
    public function test_payment_verification_handles_driver_throwables(
        string $throwableClass,
        int $throwableCode
    ): void {
        Event::fake();

        $order = Order::factory()->create();

        $payment = Payment::factory()
            ->processing()
            ->for($order, 'paymentable')
            ->create();

        $throwable = new $throwableClass('Paykan verification unavailable.', $throwableCode);

        IRPayment::shouldReceive('driver->verify')
            ->once()
            ->andThrow($throwable);

        $response = $this->get(route('irpayment.payment.paykan.verify', [
            'ref_num' => $payment->authority_key,
            'order_id' => (string) $order->id,
            'tracking_code' => '123456',
            'status' => 'CONFIRMED',
        ]));

        $payment->refresh();

        $response->assertOk();
        $response->assertViewIs('irpayment::invalid');
        $response->assertViewHasAll([
            'payment' => fn (Payment $actualPayment) => $actualPayment->is($payment),
            'verification' => fn (VerificationValueObject $actualVerification) => $actualVerification->code === ($throwableCode ?: -1)
                && $actualVerification->message === 'Paykan verification unavailable.',
        ]);

        $this->assertSame(PaymentStatus::FAILED, $payment->status);
        $this->assertSame($throwableCode ?: -1, $payment->code);

        Http::assertNothingSent();
        Event::assertDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentCanceled::class);
        Event::assertNotDispatched(PaymentVerified::class);
    }
}
