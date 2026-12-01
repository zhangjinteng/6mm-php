<?php

declare(strict_types=1);

namespace SixMm\Shared\CopyTrading;

use RuntimeException;

final class ApplicationReviewException extends RuntimeException
{
    public function __construct(public readonly int $httpStatus, string $message)
    {
        parent::__construct($message);
    }
}
