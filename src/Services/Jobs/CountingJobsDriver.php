<?php

namespace SteelAnts\LaravelBoilerplate\Services\Jobs;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;

/** Any other queue driver (sqs, beanstalkd, sync ...): the backend can tell how many jobs wait, not which. */
class CountingJobsDriver implements JobsDriver
{
    public function __construct(private array $queues)
    {
    }

    public function jobs(): Collection
    {
        return collect();
    }

    public function counts(): array
    {
        $waiting = 0;
        foreach ($this->queues as $queue) {
            try {
                $waiting += (int) Queue::size($queue);
            } catch (\Throwable) {
                // sync has no queue to measure
            }
        }

        return ['waiting' => $waiting, 'delayed' => 0, 'processing' => 0];
    }

    public function find(string $id): ?array
    {
        return null;
    }

    public function delete(string $id): void
    {
    }

    public function clear(): void
    {
        $connection = Queue::connection();
        foreach ($this->queues as $queue) {
            if (method_exists($connection, 'clear')) {
                $connection->clear($queue);
            }
        }
    }

    public function listable(): bool
    {
        return false;
    }
}
