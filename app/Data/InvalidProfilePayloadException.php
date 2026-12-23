<?php

declare(strict_types=1);

namespace App\Data;

use RuntimeException;

final class InvalidProfilePayloadException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        string $message,
    ) {
        parent::__construct($message);
    }
}
