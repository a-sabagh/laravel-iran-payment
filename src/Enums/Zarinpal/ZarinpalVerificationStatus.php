<?php

namespace IRPayment\Enums\Zarinpal;

enum ZarinpalVerificationStatus: string
{
    case CANCELED = 'NOK';
    case SUCCESS = 'OK';
}
