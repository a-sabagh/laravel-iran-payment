<?php

namespace IRPayment\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\MessageBag;
use IRPayment\DTO\VerificationValueObject;
use IRPayment\Enums\PaymentStatus;
use IRPayment\Enums\Zibal\ZibalVerificationResult;
use IRPayment\Enums\Zibal\ZibalVerificationStatus;
use IRPayment\Exceptions\PaymentDriverException;
use IRPayment\Facades\IRPayment;
use IRPayment\Http\Requests\ZibalPaymentVerifyRequest;
use IRPayment\Models\Payment;
use IRPayment\Repositories\PaymentRepository;

class ZibalPaymentController extends Controller
{
    /**
     * Find the payment by its Zibal tracking ID and handle the verification result.
     *
     * @see \IRPayment\Tests\Http\Controllers\ZibalPaymentVerifyTest
     */
    public function verify(ZibalPaymentVerifyRequest $request, PaymentRepository $paymentRepo): View
    {
        $authorityKey = $request->safe()->input('trackId');

        /** @var Payment|null $payment */
        $payment = $paymentRepo->findByAuthorityKey($authorityKey);

        if ($payment === null || (string) $payment->payment_method !== 'zibal') {
            $code = ZibalVerificationResult::INVALID_TRACK_ID->value;
            $errors = new MessageBag(['trackId' => __("irpayment::messages.zibal.verify.{$code}")]);

            return view('irpayment::invalid', compact('errors'));
        }

        if ($payment->completed) {
            $code = ZibalVerificationResult::ALREADY_VERIFIED->value;

            $verification = new VerificationValueObject(
                code: $payment->code ?? ZibalVerificationResult::SUCCESS->value,
                message: __("irpayment::messages.zibal.verify.{$code}"),
                referenceId: $payment->reference_id,
                cardHash: $payment->card_hash,
                cardMask: $payment->card_mask,
                gatewayStatus: ZibalVerificationStatus::VERIFIED->value,
            );

            return view('irpayment::verify', compact('payment', 'verification'));
        }

        if ($payment->hasStatus(PaymentStatus::CANCELED)) {
            return view('irpayment::canceled', compact('payment'));
        }

        $credentials = $request->credentials();

        try {
            $verification = IRPayment::driver('zibal')
                ->verify($payment->amount, $credentials);
        } catch (ConnectionException|PaymentDriverException $exception) {
            $verification = new VerificationValueObject(
                code: $exception->getCode() ?: -1,
                message: $exception->getMessage(),
            );

            return $this->handleFailedPayment($payment, $verification);
        }

        if (! in_array($verification->code, [
            ZibalVerificationResult::SUCCESS->value,
            ZibalVerificationResult::ALREADY_VERIFIED->value,
        ])) {
            return $this->handleFailedPayment($payment, $verification);
        }

        $status = $verification->gatewayStatus;

        if ($status !== ZibalVerificationStatus::VERIFIED->value || $verification->referenceId === null) {
            return view('irpayment::invalid', compact('payment', 'verification'));
        }

        if ($this->isCancelled($status)) {
            return $this->handleCanceledPayment($payment);
        }

        return $this->handleVerifiedPayment($payment, $verification);
    }

    /**
     * Determine whether Zibal reported a customer cancellation.
     */
    protected function isCancelled(?int $status): bool
    {
        return $status === ZibalVerificationStatus::CANCELED->value;
    }
}
