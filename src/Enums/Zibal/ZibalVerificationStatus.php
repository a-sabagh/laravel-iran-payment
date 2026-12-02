<?php

namespace IRPayment\Enums\Zibal;

enum ZibalVerificationStatus: int
{
    case INTERNAL_ERROR = -2;
    case PENDING = -1;
    case VERIFIED = 1;
    case PAID_NOT_VERIFIED = 2;
    case CANCELED = 3;
    case INVALID_CARD = 4;
    case INSUFFICIENT_FUNDS = 5;
    case INCORRECT_PASSWORD = 6;
    case REQUEST_LIMIT_EXCEEDED = 7;
    case DAILY_PAYMENT_COUNT_LIMIT_EXCEEDED = 8;
    case DAILY_PAYMENT_AMOUNT_LIMIT_EXCEEDED = 9;
    case INVALID_CARD_ISSUER = 10;
    case SWITCH_ERROR = 11;
    case CARD_UNAVAILABLE = 12;
    case REFUNDED = 15;
    case REFUND_PENDING = 16;
    case REVERSED = 18;
    case INVALID_MERCHANT = 21;
}
