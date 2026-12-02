<?php

namespace App\Services\Authentication;

use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class EmailOutboxQueue
{
    public function connection(): DatabaseQueue
    {
        $name = (string) config('email_outbox.queue_connection');
        $configuration = config("queue.connections.{$name}");

        if (! is_array($configuration)
            || ($configuration['driver'] ?? null) !== 'database'
            || ($configuration['after_commit'] ?? null) !== false) {
            throw new RuntimeException('Email outbox requires a database queue with after_commit=false.');
        }

        $queue = Queue::connection($name);

        if (! $queue instanceof DatabaseQueue
            || ($queue->getConfig()['after_commit'] ?? null) !== false
            || $queue->getDatabase() !== DB::connection()
            || $queue->getQueue(null) !== config('email_outbox.queue')) {
            throw new RuntimeException('Email outbox queue and outbox records must share the same database transaction.');
        }

        $workerTimeout = (int) config('email_outbox.worker_timeout_seconds');
        $retryAfter = (int) ($queue->getConfig()['retry_after'] ?? 0);
        $leaseDuration = (int) config('email_outbox.lease_seconds');

        if ($workerTimeout < 1 || $retryAfter <= $workerTimeout || $leaseDuration <= $retryAfter) {
            throw new RuntimeException('Email outbox requires worker timeout < queue retry_after < lease duration.');
        }

        return $queue;
    }

    public function table(): string
    {
        $table = $this->connection()->getConfig()['table'] ?? null;

        if (! is_string($table) || ! preg_match('/\A[A-Za-z0-9_]+\z/', $table)) {
            throw new RuntimeException('Email outbox queue table configuration is invalid.');
        }

        return $table;
    }
}
