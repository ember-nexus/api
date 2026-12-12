<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * Two different keys of one array are the same key after the Unicode normalization (NFC), e.g. `é` once composed and
 * once decomposed. Callers turn this into a 400 response.
 */
class NfcKeyCollisionException extends RuntimeException
{
    public function __construct(
        public readonly string $key,
    ) {
        parent::__construct(sprintf("The key '%s' exists more than once after Unicode normalization (NFC).", $key));
    }
}
