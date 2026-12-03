<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default Driver
    |--------------------------------------------------------------------------
    |
    | This value determines which of the following driver to use.
    | You can switch to a another driver at runtime using strategy design pattern.
    |
    */
    'default' => env('IRPAYMENT_DRIVER_DEFAULT', 'default'),

    /** @var 'IRT'|'IRR' */
    'currency_symbol' => env('IRPAYMENT_CURRENCY_SYMBOL', 'IRT'),

    /*
    |--------------------------------------------------------------------------
    | List of drivers
    |--------------------------------------------------------------------------
    |
    | These are the list of drivers to use for this package.
    | You can change the name. Then you'll have to change
    | it in the map array too.
    |
    */
    'drivers' => [
        'zarinpal' => [
            'active' => env('IRPAYMENT_ZARINPAL_ACTIVE', 0),
            'merchant_id' => env('IRPAYMENT_ZARINPAL_MERCHANT_ID', ''),
            'currency' => 'IRT',
        ],
        'payping' => [
            'active' => env('IRPAYMENT_PAYPING_ACTIVE', 0),
            'token' => env('IRPAYMENT_PAYPING_TOKEN', ''),
            'currency' => 'IRT',
        ],
        'paykan' => [
            'active' => env('IRPAYMENT_PAYPING_ACTIVE', 0),
            'merchant_id' => env('IRPAYMENT_PAYKAN_MERCHANT_ID', ''),
            'currency' => 'IRT',
        ],
        'zibal' => [
            'active' => env('IRPAYMENT_ZIBAL_ACTIVE', 0),
            'merchant_id' => env('IRPAYMENT_ZIBAL_MERCHANT_ID', ''),
            'base_url' => env('IRPAYMENT_ZIBAL_BASE_URL', 'https://gateway.zibal.ir'),
            'currency' => 'IRR',
        ],
        'card_transfer' => [
            'active' => env('IRPAYMENT_CARD_TRANSFER_ACTIVE', 1),
            'currency' => 'IRT',
        ],
        'credit' => [
            'active' => env('IRPAYMENT_CREDIT_ACTIVE', 1),
            'currency' => 'IRT',
        ],
    ],

];
