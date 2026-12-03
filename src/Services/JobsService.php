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

/**
 * Jobs of the queue and the failed ones, the same for every queue driver. The controller and the
 * data table call only these methods; the queue driver (`database`, `redis`, other) is
 * resolved here, the failed jobs go through Laravel's failed job provider.
 */
class JobsService
{
    /** Waiting jobs, delayed ones and the ones a worker runs (see JobsDriver). */
    public static function jobs(): Collection
    {
        return self::driver()->jobs();
    }

    /** Whether jobs() lists the real jobs; with some drivers only the counts are known. */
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

    /** Runs a waiting job now, in this request, and removes it from the queue. */
    public static function runNow(string $id): bool
    {
        $job = self::find($id);
        if (!$job) {
            return false;
        }

        $command = unserialize($job['payload']['data']['command']);
        app()->call([$command, 'handle']);
        self::delete($id);

        return true;
    }

    /** Failed jobs, newest first: ['id', 'uuid', 'name', 'queue', 'connection', 'failed_at' (Carbon), 'exception']. */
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
        Artisan::call('queue:retry', ['id' => ['all']]);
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
            default    => new CountingJobsDriver(self::configuredQueues($name)),
        };
    }

    /**
     * Only for a backend that cannot list its queues (sqs, beanstalkd ...): the default queue of the
     * connection plus `boilerplate.jobs.queues`. `database` and `redis` find their queues themselves.
     */
    private static function configuredQueues(string $connection): array
    {
        return array_values(array_unique(array_merge(
            [config("queue.connections.$connection.queue", 'default')],
            (array) config('boilerplate.jobs.queues', []),
        )));
    }
}
