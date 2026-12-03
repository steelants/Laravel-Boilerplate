<?php

namespace SteelAnts\LaravelBoilerplate\Services;

use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use SteelAnts\LaravelBoilerplate\Services\Jobs\CountingJobsDriver;
use SteelAnts\LaravelBoilerplate\Services\Jobs\DatabaseJobsDriver;
use SteelAnts\LaravelBoilerplate\Services\Jobs\JobsDriver;
use SteelAnts\LaravelBoilerplate\Services\Jobs\RedisJobsDriver;

/** Jobs and failed jobs for every queue driver; the controller and the data table call only this. */
class JobsService
{
    public static function jobs(): Collection
    {
        return self::driver()->jobs();
    }

    /** False when the driver can only count jobs, not list them. */
    public static function listable(): bool
    {
        return self::driver()->listable();
    }

    /** @return array{waiting: int, delayed: int, processing: int} */
    public static function counts(): array
    {
        return self::driver()->counts();
    }

    public static function waitingCount(): int
    {
        $counts = self::counts();

        return $counts['waiting'] + $counts['delayed'];
    }

    public static function processingCount(): int
    {
        return self::counts()['processing'];
    }

    public static function find(string $id): ?array
    {
        return self::driver()->find($id);
    }

    public static function delete(string $id): void
    {
        self::driver()->delete($id);
    }

    /** Stops every waiting job. */
    public static function clear(): void
    {
        self::driver()->clear();
    }

    public static function runNow(string $id): bool
    {
        $job = self::find($id);
        if (!$job) {
            return false;
        }

        app()->call([unserialize($job['payload']['data']['command']), 'handle']);
        self::delete($id);

        return true;
    }

    /** Newest first: id, uuid, name, queue, connection, failed_at, exception. */
    public static function failed(): Collection
    {
        return collect(app('queue.failer')->all())->map(function (object $failed) {
            $payload = json_decode($failed->payload, true) ?: [];

            return [
                'id'         => (string) $failed->id,
                'uuid'       => $payload['uuid'] ?? (string) $failed->id,
                'name'       => $payload['displayName'] ?? '',
                'queue'      => $failed->queue,
                'connection' => $failed->connection,
                'failed_at'  => Carbon::parse($failed->failed_at),
                'exception'  => $failed->exception ?? '',
            ];
        })->sortByDesc(fn (array $job) => $job['failed_at']->getTimestamp())->values();
    }

    public static function failedCount(): int
    {
        $failer = app('queue.failer');

        return $failer instanceof CountableFailedJobProvider ? $failer->count() : count($failer->all());
    }

    public static function findFailed(string $id): ?array
    {
        return self::failed()->first(fn (array $job) => $job['id'] === $id || $job['uuid'] === $id);
    }

    public static function retry(string $id): void
    {
        Artisan::call('queue:retry', ['id' => [$id]]);
    }

    public static function retryAll(): void
    {
        self::retry('all');
    }

    public static function clearFailed(): void
    {
        app('queue.failer')->flush();
    }

    public static function driver(): JobsDriver
    {
        $name = config('queue.default');

        return match (config("queue.connections.$name.driver")) {
            'database' => new DatabaseJobsDriver(),
            'redis'    => new RedisJobsDriver(config("queue.connections.$name.connection", 'default')),
            default    => new CountingJobsDriver(self::countedQueues($name)),
        };
    }

    /** Drivers that cannot list their queues: the default one of the connection plus `boilerplate.jobs.queues`. */
    private static function countedQueues(string $connection): array
    {
        return array_values(array_unique([
            config("queue.connections.$connection.queue", 'default'),
            ...(array) config('boilerplate.jobs.queues', []),
        ]));
    }
}
