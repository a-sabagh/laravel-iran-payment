<?php

namespace IRPayment\Tests\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
use IRPayment\Events\PaymentFailed;
use IRPayment\Events\PaymentVerified;
use IRPayment\Tests\TestCase;

use function Orchestra\Testbench\workbench_path;

class PaykanPaymentVerifyValidationTest extends TestCase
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
        $this->withoutExceptionHandling();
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
}
