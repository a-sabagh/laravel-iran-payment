<?php

namespace IRPayment\Enums\Zibal;

enum ZibalVerificationResult: int
{
    case SUCCESS = 100;
    case MERCHANT_NOT_FOUND = 102;
    case MERCHANT_INACTIVE = 103;
    case INVALID_MERCHANT = 104;
    case UNREGISTERED_IP = 115;
    case ALREADY_VERIFIED = 201;
    case PAYMENT_UNSUCCESSFUL = 202;
    case INVALID_TRACK_ID = 203;
}
