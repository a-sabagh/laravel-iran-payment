<?php

namespace IRPayment\Contracts;

use IRPayment\DTO\ProcessResponseValueObject;
use IRPayment\DTO\VerificationValueObject;
use IRPayment\Models\Payment;

interface OnlineChannel
{
    /**
     * Get the URL used by the gateway after the payment attempt.
     */
    public function CallbackUrl(): string;

    /**
     * Start a payment and return its redirect URL and authority key.
     */
    public function process(Payment $payment): ProcessResponseValueObject;

    /**
     * Verify a payment using the gateway credentials.
     *
     * @param  array<string, mixed>  $credentials
     */
    public function verify(int $amount, array $credentials): VerificationValueObject;
}
