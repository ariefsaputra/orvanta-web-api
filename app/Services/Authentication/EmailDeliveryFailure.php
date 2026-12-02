<?php

namespace App\Services\Authentication;

final readonly class EmailDeliveryFailure
{
    public function __construct(
        public string $category,
        public string $code,
        public bool $retryable,
    ) {}
}
