<?php

namespace IRPayment\Drivers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use IRPayment\Contracts\OnlineChannel;
use IRPayment\Contracts\PaymentDriver;
use IRPayment\DTO\ProcessResponseValueObject;
use IRPayment\DTO\VerificationValueObject;
use IRPayment\Enums\PaymentChannel;
use IRPayment\Enums\Zibal\ZibalVerificationResult;
use IRPayment\Enums\Zibal\ZibalVerificationStatus;
use IRPayment\Exceptions\PaymentDriverException;
use IRPayment\Models\Payment;

class Zibal implements OnlineChannel, PaymentDriver
{
    /**
     * Create the driver with the configured Zibal settings.
     *
     * @param Collection<string, mixed> $config
     */
    public function __construct(
        public Collection $config
    ) {}

    /**
     * Get the URL Zibal uses to return the customer after payment.
     */
    public function CallbackUrl(): string
    {
        return route('irpayment.payment.zibal.verify');
    }

    /**
     * Create a payment session and return its redirect URL and authority key.
     *
     * @throws ConnectionException
     * @throws PaymentDriverException
     *
     * @see \IRPayment\Tests\Http\Controllers\ZibalPaymentVerifyTest
     */
    public function process(Payment $payment): ProcessResponseValueObject
    {
        $response = $this->request($payment);

        $authorityKey = (string) data_get($response, 'trackId');

        $redirectResponseUrl = $this->startPay($authorityKey);

        return new ProcessResponseValueObject(
            redirectResponseUrl: $redirectResponseUrl,
            authorityKey: $authorityKey,
        );
    }

    /**
     * Request a payment session from Zibal and validate its tracking ID.
     *
     * @return array<string, mixed>
     *
     * @throws ConnectionException
     * @throws PaymentDriverException
     */
    public function request(Payment $payment): array
    {
        $url = $this->baseUrl().'/v1/request';

        $data = [
            'merchant' => $this->config->get('merchant_id'),
            'amount' => $this->normalizeAmount($payment->amount),
            'callbackUrl' => $this->CallbackUrl(),
            'description' => $payment->description,
        ];

        if ($payment->phone !== null) {
            $data['mobile'] = $payment->phone;
        }

        $httpResponse = Http::asJson()->acceptJson()->post($url, $data);
        $response = $this->parseResponse($httpResponse);
        $code = data_get($response, 'result');

        if ($code !== ZibalVerificationResult::SUCCESS->value) {
            $message = $this->resultMessage($response, 'request');

            throw new PaymentDriverException($message, $code);
        }

        $trackId = data_get($response, 'trackId');

        if (! is_int($trackId) || $trackId < 1) {
            $message = Lang::get('irpayment::messages.zibal.invalid_response');

            throw new PaymentDriverException($message);
        }

        return $response;
    }

    /**
     * Build the payment page URL for the Zibal tracking ID.
     */
    public function startPay(string $authorityKey): string
    {
        return $this->baseUrl()."/start/$authorityKey";
    }

    /**
     * Verify the Zibal tracking ID and check the reported amount against the payment.
     *
     * @param array<string, mixed> $credentials Verification credentials containing the Zibal trackId.
     *
     * @throws ConnectionException
     * @throws PaymentDriverException
     *
     * @see \IRPayment\Tests\Http\Controllers\ZibalPaymentVerifyTest
     */
    public function verify(int $amount, array $credentials): VerificationValueObject
    {
        $url = $this->baseUrl().'/v1/verify';

        $data = [
            'merchant' => $this->config->get('merchant_id'),
            'trackId' => data_get($credentials, 'trackId'),
        ];

        $httpResponse = Http::asJson()->acceptJson()->post($url, $data);
        $response = $this->parseResponse($httpResponse);
        $result = ZibalVerificationResult::tryFrom(data_get($response, 'result'));
        $status = data_get($response, 'status');
        $reportedAmount = data_get($response, 'amount');
        $referenceId = data_get($response, 'refNumber');

        if ($result === null) {
            $message = Lang::get('irpayment::messages.zibal.invalid_response');

            throw new PaymentDriverException($message);
        }

        if (! is_int($status)) {
            $status = null;
        }

        $message = $this->resultMessage($response, 'verify');

        $hasValidDetails =
            $status === ZibalVerificationStatus::VERIFIED->value &&
            is_int($reportedAmount) &&
            is_int($referenceId) &&
            $referenceId > 0;

        $alreadyVerified = $result === ZibalVerificationResult::ALREADY_VERIFIED && $hasValidDetails;

        if ($result !== ZibalVerificationResult::SUCCESS && ! $alreadyVerified) {
            return new VerificationValueObject(
                code: $result->value,
                message: Lang::get('irpayment::messages.zibal.status')[(string) $status] ?? $message,
                gatewayStatus: $status,
            );
        }

        if (! $hasValidDetails) {
            throw new PaymentDriverException(Lang::get('irpayment::messages.zibal.invalid_response'));
        }

        if ($reportedAmount !== $this->normalizeAmount($amount)) {
            $message = Lang::get('irpayment::messages.zibal.amount_mismatch');

            return new VerificationValueObject(null, $message);
        }

        return new VerificationValueObject(
            code: $result->value,
            message: $message,
            referenceId: $referenceId,
            cardMask: data_get($response, 'cardNumber'),
            gatewayStatus: $status,
        );
    }

    /**
     * Get the configured gateway URL with trailing slashes removed.
     */
    protected function baseUrl(): string
    {
        return rtrim($this->config->get('base_url'), '/');
    }

    /**
     * Decode the gateway response and validate its HTTP status and result code.
     *
     * @return array<string, mixed>
     *
     * @throws PaymentDriverException
     */
    protected function parseResponse(Response $httpResponse): array
    {
        $response = $httpResponse->json();

        if (! $httpResponse->ok()) {
            $message = Lang::get('irpayment::messages.zibal.http_error');

            throw new PaymentDriverException($message);
        }

        $code = data_get($response, 'result');

        if (! is_int($code)) {
            $message = Lang::get('irpayment::messages.zibal.invalid_response');

            throw new PaymentDriverException($message);
        }

        return $response;
    }

    /**
     * Convert the configured payment currency to the rials expected by Zibal.
     */
    protected function normalizeAmount(int $amount): int
    {
        if (config('irpayment.currency_symbol', 'IRT') === 'IRT') {
            return $amount * 10;
        }

        return $amount;
    }

    /**
     * Get the translated result message or fall back to the gateway response.
     *
     * @param array<string, mixed> $response
     * @param 'request'|'verify' $operation
     * @return string
     */
    protected function resultMessage(array $response, string $operation): string
    {
        $code = data_get($response, 'result');
        $key = "irpayment::messages.zibal.$operation.$code";

        if (Lang::has($key)) {
            return Lang::get($key);
        }

        $message = data_get($response, 'message');

        if (is_string($message) && $message !== '') {
            return $message;
        }

        return Lang::get('irpayment::messages.zibal.failed');
    }

    /**
     * Get the configured or translated driver title.
     */
    public function title(): string
    {
        return $this->config->get('title', Lang::get('irpayment::drivers.zibal.title'));
    }

    /**
     * Get the configured or translated driver description.
     */
    public function description(): string
    {
        return $this->config->get('description', Lang::get('irpayment::drivers.zibal.description'));
    }

    /**
     * Get the online payment channel used by this driver.
     */
    public function channel(): PaymentChannel
    {
        return PaymentChannel::ONLINE;
    }
}
