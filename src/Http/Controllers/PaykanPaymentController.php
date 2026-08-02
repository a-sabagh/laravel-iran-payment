<?php

namespace IRPayment\Http\Controllers;

use Illuminate\Contracts\View\View;
use IRPayment\DTO\VerificationValueObject;
use IRPayment\Facades\IRPayment;
use IRPayment\Http\Requests\PaykanPaymentVerifyRequest;
use IRPayment\Repositories\PaymentRepository;
use Throwable;

class PaykanPaymentController extends Controller
{
    /** @see \IRPayment\Tests\Http\Controllers\PaykanPaymentVerifyTest */
    public function verify(PaykanPaymentVerifyRequest $request, PaymentRepository $paymentRepo): View
    {
        // authority key same as reference number
        $authorityKey = $request->safe()->input('ref_num');

        /** @var \IRPayment\Models\Payment $payment */
        $payment = $paymentRepo->findByAuthorityKey($authorityKey);

        $status = $request->safe()->input('status');

        if ($status !== 'CONFIRMED') {
            $verification = new VerificationValueObject(
                code: 508,
                message: __('irpayment::messages.paykan.message.FAILED'),
            );

            return $this->handleFailedPayment($payment, $verification);
        }

        if ($payment->completed) {
            $verification = new VerificationValueObject(
                code: $payment->code ?? 100,
                message: __('irpayment::messages.paykan.message.CONFIRMED'),
                referenceId: $payment->reference_id,
                cardHash: $payment->card_hash,
                cardMask: $payment->card_mask,
            );

            return $this->handleVerifiedPayment($payment, $verification);
        }

        $credentials = $request->credentials();

        try {
            $verification = IRPayment::driver('paykan')
                ->verify($payment->amount, $credentials);
        } catch (Throwable $exception) {
            $verification = new VerificationValueObject(
                code: $exception->getCode() ?: -1,
                message: $exception->getMessage(),
            );

            return $this->handleFailedPayment($payment, $verification);
        }

        if ($verification->isFailed()) {
            return $this->handleFailedPayment($payment, $verification);
        }

        if ($verification->isAlreadyVerified()) {
            return $this->handleAlreadyVerifiedPayment($payment, $verification);
        }

        return $this->handleVerifiedPayment($payment, $verification);
    }
}
