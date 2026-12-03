<?php

namespace IRPayment\Tests\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use IRPayment\DTO\VerificationValueObject;
use IRPayment\Enums\PaymentChannel;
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

class ZibalPaymentVerifyTest extends TestCase
{
    use RefreshDatabase;

    private const TRACK_ID = 15966442233311;

    private const GATEWAY = 'https://gateway.zibal.ir';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'irpayment.currency_symbol' => 'IRT',
            'irpayment.drivers.zibal.active' => true,
            'irpayment.drivers.zibal.merchant_id' => 'zibal',
        ]);

        Http::preventStrayRequests();
    }

    protected function defineDatabaseMigrations()
    {
        $this->loadMigrationsFrom(workbench_path('database/migrations'));
    }

    public function test_process_and_callback_verify_the_payment_once(): void
    {
        Event::fake();
        Http::fake([
            self::GATEWAY.'/v1/request' => Http::response(['result' => 100, 'trackId' => self::TRACK_ID]),
            self::GATEWAY.'/v1/verify' => Http::response([
                'result' => 100,
                'status' => 1,
                'amount' => 16000,
                'refNumber' => 12312,
                'cardNumber' => '62741****44',
            ]),
        ]);

        $payment = $this->payment(['authority_key' => null, 'phone' => '09123456789']);
        $result = IRPayment::driver('zibal')->process($payment);

        $this->assertSame((string) self::TRACK_ID, $result->authorityKey);
        $this->assertSame(self::GATEWAY.'/start/'.self::TRACK_ID, $result->redirectResponseUrl);
        $payment->update(['authority_key' => $result->authorityKey]);

        $this->get($this->callbackUrl())->assertOk()->assertViewIs('irpayment::verify');
        $this->get($this->callbackUrl(success: 0, status: 3))->assertOk()->assertViewIs('irpayment::verify');

        $payment->refresh();
        $this->assertSame(PaymentStatus::COMPLETE, $payment->status);
        $this->assertSame(100, $payment->code);
        $this->assertSame(12312, $payment->reference_id);
        $this->assertSame('62741****44', $payment->card_mask);
        Event::assertDispatchedTimes(PaymentVerified::class, 1);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->url() === self::GATEWAY.'/v1/request'
            && $request->data() === [
                'merchant' => 'zibal',
                'amount' => 16000,
                'callbackUrl' => route('irpayment.payment.zibal.verify'),
                'description' => $payment->description,
                'mobile' => $payment->phone,
            ]);
        Http::assertSent(fn (Request $request) => $request->url() === self::GATEWAY.'/v1/verify'
            && $request->data() === ['merchant' => 'zibal', 'trackId' => self::TRACK_ID]);
    }

    public function test_zibal_uses_the_configured_base_url_for_all_gateway_urls(): void
    {
        $gateway = 'https://zibal.example.test';
        config(['irpayment.drivers.zibal.base_url' => $gateway.'/']);

        Http::fake([
            $gateway.'/v1/request' => Http::response(['result' => 100, 'trackId' => self::TRACK_ID]),
            $gateway.'/v1/verify' => Http::response([
                'result' => 100,
                'status' => 1,
                'amount' => 16000,
                'refNumber' => 12312,
            ]),
        ]);

        $payment = $this->payment(['authority_key' => null, 'phone' => null]);
        $result = IRPayment::driver('zibal')->process($payment);
        $payment->update(['authority_key' => $result->authorityKey]);

        $this->assertSame($gateway.'/start/'.self::TRACK_ID, $result->redirectResponseUrl);
        $this->get($this->callbackUrl())->assertOk()->assertViewIs('irpayment::verify');
        Http::assertSent(fn (Request $request) => $request->url() === $gateway.'/v1/request'
            && ! array_key_exists('mobile', $request->data()));
        Http::assertSentCount(2);
    }

    public function test_payment_request_uses_the_request_result_message(): void
    {
        Http::fake([
            self::GATEWAY.'/v1/request' => Http::response(['result' => 117]),
        ]);

        $this->expectException(PaymentDriverException::class);
        $this->expectExceptionCode(117);
        $this->expectExceptionMessage(__('irpayment::messages.zibal.request.117'));

        IRPayment::driver('zibal')->process($this->payment(['authority_key' => null]));
    }

    public function test_callback_completes_an_already_verified_payment_with_matching_details(): void
    {
        Event::fake();
        Http::fake([
            self::GATEWAY.'/v1/verify' => Http::response([
                'result' => 201,
                'status' => 1,
                'amount' => 16000,
                'refNumber' => 12312,
                'cardNumber' => '62741****44',
            ]),
        ]);
        $payment = $this->payment(['reference_id' => null, 'card_mask' => null]);

        $this->get($this->callbackUrl())
            ->assertOk()
            ->assertViewIs('irpayment::verify');

        $this->assertSame(PaymentStatus::COMPLETE, $payment->refresh()->status);
        $this->assertSame(201, $payment->code);
        $this->assertSame(12312, $payment->reference_id);
        $this->assertSame('62741****44', $payment->card_mask);
        Event::assertDispatchedTimes(PaymentVerified::class, 1);
        Event::assertNotDispatched(PaymentFailed::class);
        Http::assertSentCount(1);
    }

    public function test_callback_rejects_an_undocumented_verification_result(): void
    {
        Event::fake();
        Http::fake([
            self::GATEWAY.'/v1/verify' => Http::response([
                'result' => 101,
                'status' => 1,
                'amount' => 16000,
                'refNumber' => 12312,
            ]),
        ]);
        $payment = $this->payment();

        $this->get($this->callbackUrl())
            ->assertOk()
            ->assertViewIs('irpayment::invalid')
            ->assertViewHas('verification', fn (VerificationValueObject $verification) => $verification->code === -1
                && $verification->message === __('irpayment::messages.zibal.invalid_response'));

        $this->assertSame(PaymentStatus::FAILED, $payment->refresh()->status);
        $this->assertSame(-1, $payment->code);
        Event::assertDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentVerified::class);
    }

    public static function incompleteAlreadyVerifiedResponses(): array
    {
        return [
            'no details' => [['result' => 201]],
            'no reference number' => [['result' => 201, 'status' => 1, 'amount' => 16000]],
            'no amount' => [['result' => 201, 'status' => 1, 'refNumber' => 12312]],
        ];
    }

    #[DataProvider('incompleteAlreadyVerifiedResponses')]
    public function test_callback_keeps_an_already_verified_payment_processing_when_details_are_missing(array $response): void
    {
        Event::fake();
        Http::fake([
            self::GATEWAY.'/v1/verify' => Http::response($response),
        ]);
        $payment = $this->payment(['reference_id' => null]);

        $this->get($this->callbackUrl())
            ->assertOk()
            ->assertViewIs('irpayment::invalid')
            ->assertViewHas('verification', fn (VerificationValueObject $verification) => $verification->code === 201
                && $verification->referenceId === null);

        $this->assertSame(PaymentStatus::PROCESSING, $payment->refresh()->status);
        $this->assertNull($payment->reference_id);
        Event::assertNotDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentVerified::class);
        Http::assertSentCount(1);
    }

    public static function verificationSuccessResults(): array
    {
        return [
            'verified' => [100],
            'already verified' => [201],
        ];
    }

    #[DataProvider('verificationSuccessResults')]
    public function test_callback_rejects_an_amount_mismatch(int $result): void
    {
        Event::fake();
        config(['irpayment.currency_symbol' => 'IRR']);
        Http::fake([
            self::GATEWAY.'/v1/verify' => Http::response([
                'result' => $result,
                'status' => 1,
                'amount' => 16000,
                'refNumber' => 12312,
            ]),
        ]);
        $payment = $this->payment();

        $this->get($this->callbackUrl())->assertOk()->assertViewIs('irpayment::invalid');

        $this->assertSame(PaymentStatus::FAILED, $payment->refresh()->status);
        $this->assertNull($payment->code);
        Event::assertNotDispatched(PaymentVerified::class);
    }

    public function test_callback_rejects_a_success_result_without_a_verified_status(): void
    {
        Event::fake();
        Http::fake([
            self::GATEWAY.'/v1/verify' => Http::response([
                'result' => 100,
                'status' => 2,
                'amount' => 16000,
                'refNumber' => 12312,
            ]),
        ]);
        $payment = $this->payment();

        $this->get($this->callbackUrl())
            ->assertOk()
            ->assertViewIs('irpayment::invalid')
            ->assertViewHas('verification', fn (VerificationValueObject $verification) => $verification->code === -1
                && $verification->message === __('irpayment::messages.zibal.invalid_response'));

        $this->assertSame(PaymentStatus::FAILED, $payment->refresh()->status);
        $this->assertSame(-1, $payment->code);
        Event::assertDispatched(PaymentFailed::class);
        Event::assertNotDispatched(PaymentVerified::class);
    }

    public function test_verification_failure_uses_the_message_for_the_gateway_status(): void
    {
        app()->setLocale('fa_IR');
        Http::fake([
            self::GATEWAY.'/v1/verify' => Http::response(['result' => 202, 'status' => 5]),
        ]);
        $payment = $this->payment();

        $this->get($this->callbackUrl())
            ->assertOk()
            ->assertViewIs('irpayment::invalid')
            ->assertViewHas('verification', fn (VerificationValueObject $verification) => $verification->code === 202
                && $verification->message === __('irpayment::messages.zibal.status.5')
                && $verification->message !== __('irpayment::messages.zibal.verify.202'));

        $this->assertSame(PaymentStatus::FAILED, $payment->refresh()->status);
        $this->assertSame(202, $payment->code);
    }

    public static function unsuccessfulVerificationResponses(): array
    {
        return [
            'no status' => [['result' => 202]],
            'pending' => [['result' => 202, 'status' => -1]],
            'canceled' => [['result' => 202, 'status' => 3]],
        ];
    }

    #[DataProvider('unsuccessfulVerificationResponses')]
    public function test_callback_records_a_failed_payment_for_an_unsuccessful_gateway_result(array $response): void
    {
        Event::fake();
        Http::fake([
            self::GATEWAY.'/v1/verify' => Http::response($response),
        ]);
        $payment = $this->payment();

        $this->get($this->callbackUrl(success: 0, status: 3))->assertOk()->assertViewIs('irpayment::invalid');

        $this->assertSame(PaymentStatus::FAILED, $payment->refresh()->status);
        $this->assertSame(202, $payment->code);
        Event::assertDispatchedTimes(PaymentFailed::class, 1);
        Event::assertNotDispatched(PaymentCanceled::class);
        Http::assertSentCount(1);
    }

    public function test_callback_cannot_verify_another_drivers_payment(): void
    {
        Http::fake();
        $payment = $this->payment(['payment_method' => 'zarinpal']);

        $this->get($this->callbackUrl())->assertOk()->assertViewIs('irpayment::invalid');

        $this->assertSame(PaymentStatus::PROCESSING, $payment->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_callback_rejects_an_unknown_track_id(): void
    {
        Http::fake();

        $this->get($this->callbackUrl())
            ->assertOk()
            ->assertViewIs('irpayment::invalid')
            ->assertViewHas('errors');

        Http::assertNothingSent();
    }

    public function test_callback_rejects_missing_query_parameters(): void
    {
        Http::fake();
        $payment = $this->payment();

        $this->get(route('irpayment.payment.zibal.verify', ['trackId' => self::TRACK_ID]))
            ->assertOk()
            ->assertViewIs('irpayment::invalid')
            ->assertViewHas('errors', fn ($errors) => $errors->has(['success', 'status']));

        $this->assertSame(PaymentStatus::PROCESSING, $payment->refresh()->status);
        Http::assertNothingSent();
    }

    private function payment(array $attributes = []): Payment
    {
        return Payment::factory()
            ->processing()
            ->for(Order::factory(), 'paymentable')
            ->create([
                'payment_method' => 'zibal',
                'payment_channel' => PaymentChannel::ONLINE,
                'authority_key' => (string) self::TRACK_ID,
                'amount' => 1600,
                ...$attributes,
            ]);
    }

    private function callbackUrl(int $success = 1, int $status = 2): string
    {
        return route('irpayment.payment.zibal.verify', [
            'trackId' => self::TRACK_ID,
            'success' => $success,
            'status' => $status,
        ]);
    }
}
