<?php

namespace IRPayment\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class PaykanPaymentVerifyRequest extends FormRequest
{
    /**
     * Get the credentials expected by the Paykan verification endpoint.
     *
     * @return array<string, mixed>
     */
    public function credentials(): array
    {
        $validated = $this->validated();

        return [
            'order_id' => $validated['order_id'],
            'tracking_code' => $validated['tracking_code'],
            'ref_num' => $validated['ref_num'],
            'card_no' => $validated['card_no'] ?? null,
            'hashed_card_no' => $validated['hashed_card_no'] ?? null,
        ];
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'order_id' => ['required'],
            'ref_num' => ['required', 'string', 'exists:payments,authority_key'],
            'tracking_code' => [
                'nullable',
                'numeric',
                Rule::requiredIf(
                    fn () => ! in_array($this->input('status'), ['FAILED', 'CANCELLED'], true)
                ),
            ],
            'status' => [
                'required',
                'string',
                Rule::in(['CONFIRMED', 'FAILED', 'INVALID_CARD', 'CANCELLED']),
            ],
            'card_no' => ['nullable', 'string'],
            'hashed_card_no' => ['nullable', 'string'],
        ];
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $nullableFields = ['tracking_code', 'card_no', 'hashed_card_no'];

        $this->merge(
            collect($nullableFields)
                ->filter(function (string $key) {
                    $value = $this->input($key);

                    return is_string($value) && strcasecmp($value, 'none') === 0;
                })
                ->mapWithKeys(fn (string $key) => [$key => null])
                ->all()
        );
    }

    /**
     * Render the package's invalid-payment view when validation fails.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->view('irpayment::invalid', ['errors' => $validator->errors()])
        );
    }
}
