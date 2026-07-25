<?php

namespace IRPayment\Tests\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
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

class PaykanPaymentVerifyTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations()
    {
        $this->loadMigrationsFrom(
            workbench_path('database/migrations')
        );
    }

    public function test_payment_verification_status_invalid(): void
    {
        Event::fake();

        $response = $this->get(route('irpayment.payment.paykan.verify', [
            'ref_num' => fake()->uuid(),
            'order_id' => fake()->randomNumber(),
        ]));

        $response->assertViewIs('irpayment::invalid');

        $response->assertViewHas('errors', fn (MessageBag $errors) => $errors->has('ref_num')
            && $errors->has('tracking_code')
            && $errors->has('status')
            && $errors->missing('order_id'));

        Http::assertNothingSent();

        Event::assertNotDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentVerified::class);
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
            cardHash: null,
            cardMask: null,
            referenceId: null,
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
        $response->assertViewHasAll([
            'payment' => fn (Payment $actualPayment) => $actualPayment->is($payment),
            'verification' => fn (VerificationValueObject $actualVerification) => $actualVerification->code === 400
                && $actualVerification->message === 'Paykan verification failed.',
        ]);

        $this->assertSame(PaymentStatus::FAILED, $payment->status);
        $this->assertSame(400, $payment->code);

        Http::assertNothingSent();
        Event::assertDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentVerified::class);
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
            'tracking_code' => '123456',
            'status' => 'CANCELLED',
        ]));

        $payment->refresh();

        $response->assertOk();
        $response->assertViewIs('irpayment::canceled');
        $response->assertViewHas(
            'payment',
            fn (Payment $actualPayment) => $actualPayment->is($payment)
        );

        $this->assertSame(PaymentStatus::CANCELED, $payment->status);

        Http::assertNothingSent();
        Event::assertDispatched(PaymentCanceled::class);
        Event::assertNotDispatched(PaymentFailed::class);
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
}
