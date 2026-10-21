<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;

final class UnsupportedPaymentPhoneException extends RuntimeException {}
