<?php

namespace IRPayment\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class ZibalPaymentVerifyRequest extends FormRequest
{
    /**
     * Get the credentials expected by the Zibal verification endpoint.
     *
     * @return array{trackId: int}
     */
    public function credentials(): array
    {
        $validated = $this->validated();

        return [
            'trackId' => (int) $validated['trackId'],
        ];
    }

    /**
     * Get the validation rules for the Zibal callback fields.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'trackId' => ['required', 'integer', 'min:1'],
            'success' => ['required', 'in:0,1'],
            'status' => ['required', 'integer'],
            'orderId' => ['nullable', 'string'],
        ];
    }

    /**
     * Render the package's invalid-payment view when validation fails.
     *
     * @throws HttpResponseException
     */
    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(
            response()->view('irpayment::invalid', ['errors' => $validator->errors()])
        );
    }
}
