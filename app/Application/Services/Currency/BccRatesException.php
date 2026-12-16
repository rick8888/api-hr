<?php

declare(strict_types=1);

namespace App\Application\Services\Currency;

use RuntimeException;

/** Lecture des cours BCC impossible (page injoignable ou format changé). */
final class BccRatesException extends RuntimeException {}
