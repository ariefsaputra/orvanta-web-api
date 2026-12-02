<?php

namespace App\Services\Attendance;

use RuntimeException;

class AttendanceCommandException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $statusCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
