<?php

namespace SteelAnts\LaravelBoilerplate\Services;

use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use SteelAnts\LaravelBoilerplate\Models\Job;

/** Jobs and failed jobs for every queue driver; the controller and the data table call only this. */
class JobsService
{
    /** Waiting, delayed and processing jobs: id (opaque), uuid, name, queue, status, available_at, payload. */
    public static function jobs(): Collection
    {
        return match (self::driver()) {
            'database' => Job::query()->orderBy('id')->get()->map(fn (Job $job) => self::databaseJob($job)),
            'redis'    => collect(self::redisEntries())->pluck('job'),
            default    => collect(),
        };
    }

    /** False when the queue driver can only count jobs, not list them. */
    public static function listable(): bool
    {
        return in_array(self::driver(), ['database', 'redis'], true);
    }

    /** False when the queue driver cannot remove its waiting jobs (sync, beanstalkd ...). */
    public static function clearable(): bool
    {
        return self::listable() || method_exists(Queue::connection(), 'clear');
    }

    /** @return array{waiting: int, delayed: int, processing: int} */
    public static function counts(): array
    {
        if (self::driver() === 'database') {
            $delayed = Job::whereNull('reserved_at')->where('available_at', '>', now()->getTimestamp())->count();

            return [
                'waiting'    => Job::whereNull('reserved_at')->count() - $delayed,
                'delayed'    => $delayed,
                'processing' => Job::whereNotNull('reserved_at')->count(),
            ];
        }

        $counts = ['waiting' => 0, 'delayed' => 0, 'processing' => 0];
        foreach (self::queues() as $queue) {
            if (self::driver() === 'redis') {
                $counts['waiting'] += (int) self::redis()->llen("queues:$queue");
                $counts['delayed'] += (int) self::redis()->zcard("queues:$queue:delayed");
                $counts['processing'] += (int) self::redis()->zcard("queues:$queue:reserved");
            } else {
                $counts['waiting'] += self::size($queue);
            }
        }

        return $counts;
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
        return self::jobs()->firstWhere('id', $id);
    }

    public static function delete(string $id): void
    {
        if (self::driver() === 'database') {
            DB::table('jobs')->where('id', $id)->delete();

            return;
        }

        foreach (self::redisEntries() as $entry) {
            if ($entry['job']['id'] === $id) {
                $key = "queues:{$entry['job']['queue']}";
                $entry['set'] === null ? self::redis()->lrem($key, 0, $entry['raw']) : self::redis()->zrem("$key:{$entry['set']}", $entry['raw']);
            }
        }
    }

    /** Stops every waiting job (the ones a worker runs are left alone). */
    public static function clear(): void
    {
        match (self::driver()) {
            'database' => DB::table('jobs')->whereNull('reserved_at')->delete(),
            'redis'    => collect(self::queues())->each(fn ($queue) => self::redis()->del(["queues:$queue", "queues:$queue:delayed"])),
            default    => collect(self::queues())->each(fn ($queue) => self::clearable() && Queue::connection()->clear($queue)),
        };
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

    private static function driver(): ?string
    {
        return config('queue.connections.' . config('queue.default') . '.driver');
    }

    private static function redis()
    {
        return Redis::connection(config('queue.connections.' . config('queue.default') . '.connection', 'default'));
    }

    /**
     * database and redis find their queues themselves, any other driver cannot list them: the default
     * queue of the connection plus `boilerplate.jobs.queues`.
     */
    private static function queues(): array
    {
        if (self::driver() === 'database') {
            return DB::table('jobs')->distinct()->pluck('queue')->all();
        }

        if (self::driver() === 'redis') {
            $names = [];
            foreach ((array) self::redis()->keys('queues:*') as $key) {
                // phpredis returns the keys with the connection prefix, predis without it
                if (preg_match('/queues:(.+?)(?::(?:delayed|reserved|notify))?$/', (string) $key, $match)) {
                    $names[$match[1]] = true;
                }
            }

            return array_keys($names);
        }

        return array_values(array_unique([
            config('queue.connections.' . config('queue.default') . '.queue', 'default'),
            ...(array) config('boilerplate.jobs.queues', []),
        ]));
    }

    private static function size(string $queue): int
    {
        try {
            return (int) Queue::size($queue);
        } catch (\Throwable) {
            return 0; // sync has no queue to measure
        }
    }

    private static function databaseJob(Job $job): array
    {
        $payload = $job->payload?->toArray() ?? [];

        return [
            'id'           => (string) $job->id,
            'uuid'         => $payload['uuid'] ?? '',
            'name'         => $payload['displayName'] ?? '',
            'queue'        => $job->queue,
            'status'       => match (true) {
                $job->isReserved() => 'processing',
                $job->isDelayed()  => 'delayed',
                default            => 'waiting',
            },
            'available_at' => $job->available_at,
            'payload'      => $payload,
        ];
    }

    /**
     * Redis keeps a queue in `queues:{name}` (list, waiting), `:delayed` and `:reserved` (sorted sets by time).
     * The id of a job is its uuid.
     *
     * @return array<int, array{raw: string, set: ?string, job: array}> set is null for the waiting list
     */
    private static function redisEntries(): array
    {
        $entries = [];
        foreach (self::queues() as $queue) {
            $sets = ['waiting' => null, 'delayed' => ':delayed', 'reserved' => ':reserved'];
            foreach ($sets as $status => $suffix) {
                $key = "queues:$queue" . $suffix;
                $raws = $suffix === null ? self::redis()->lrange($key, 0, -1) : self::redis()->zrange($key, 0, -1);
                foreach ((array) $raws as $raw) {
                    $payload = json_decode((string) $raw, true) ?: [];
                    $score = $suffix === null ? null : self::redis()->zscore($key, $raw);
                    $entries[] = [
                        'raw' => (string) $raw,
                        'set' => $suffix === null ? null : ltrim($suffix, ':'),
                        'job' => [
                            'id'           => (string) ($payload['uuid'] ?? md5((string) $raw)),
                            'uuid'         => $payload['uuid'] ?? '',
                            'name'         => $payload['displayName'] ?? '',
                            'queue'        => $queue,
                            'status'       => $status === 'reserved' ? 'processing' : $status,
                            'available_at' => $score ? Carbon::createFromTimestamp((int) $score) : null,
                            'payload'      => $payload,
                        ],
                    ];
                }
            }
        }

        return $entries;
    }
}
