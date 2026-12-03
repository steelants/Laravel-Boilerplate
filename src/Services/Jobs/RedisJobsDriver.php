<?php

namespace SteelAnts\LaravelBoilerplate\Services\Jobs;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Redis;

/**
 * Queue driver `redis`. Laravel keeps a queue in three keys: `queues:{name}` (list, waiting),
 * `queues:{name}:delayed` (sorted set by the time the job is available) and
 * `queues:{name}:reserved` (sorted set of the jobs a worker runs). The id of a job is its uuid.
 * Every queue found under `queues:*` is read, none is configured.
 */
class RedisJobsDriver implements JobsDriver
{
    public function __construct(private string $connection)
    {
    }

    public function jobs(): Collection
    {
        $jobs = collect();
        foreach ($this->queues() as $queue) {
            foreach ($this->raw($queue) as $item) {
                $jobs->push($item['job']);
            }
        }

        return $jobs->sortBy(fn (array $job) => $job['available_at']?->getTimestamp() ?? 0)->values();
    }

    public function counts(): array
    {
        $counts = ['waiting' => 0, 'delayed' => 0, 'processing' => 0];
        foreach ($this->queues() as $queue) {
            $key = $this->key($queue);
            $counts['waiting'] += (int) $this->redis()->llen($key);
            $counts['delayed'] += (int) $this->redis()->zcard($key . ':delayed');
            $counts['processing'] += (int) $this->redis()->zcard($key . ':reserved');
        }

        return $counts;
    }

    public function find(string $id): ?array
    {
        foreach ($this->queues() as $queue) {
            foreach ($this->raw($queue) as $item) {
                if ($item['job']['id'] === $id) {
                    return $item['job'];
                }
            }
        }

        return null;
    }

    public function delete(string $id): void
    {
        foreach ($this->queues() as $queue) {
            foreach ($this->raw($queue) as $item) {
                if ($item['job']['id'] !== $id) {
                    continue;
                }
                if ($item['set'] === null) {
                    $this->redis()->lrem($this->key($queue), 0, $item['raw']);
                } else {
                    $this->redis()->zrem($this->key($queue) . ':' . $item['set'], $item['raw']);
                }

                return;
            }
        }
    }

    public function clear(): void
    {
        foreach ($this->queues() as $queue) {
            $key = $this->key($queue);
            $this->redis()->del([$key, $key . ':delayed']);
        }
    }

    public function listable(): bool
    {
        return true;
    }

    /** @return array<int, array{raw: string, set: ?string, job: array}> set is null for the list of waiting jobs */
    private function raw(string $queue): array
    {
        $key = $this->key($queue);
        $items = [];

        foreach ((array) $this->redis()->lrange($key, 0, -1) as $raw) {
            $items[] = $this->item($queue, (string) $raw, null, null);
        }
        foreach (['delayed', 'reserved'] as $set) {
            foreach ((array) $this->redis()->zrange($key . ':' . $set, 0, -1) as $raw) {
                $items[] = $this->item($queue, (string) $raw, $set, $this->redis()->zscore($key . ':' . $set, $raw));
            }
        }

        return $items;
    }

    private function item(string $queue, string $raw, ?string $set, mixed $score): array
    {
        $payload = json_decode($raw, true) ?: [];

        return [
            'raw' => $raw,
            'set' => $set,
            'job' => [
                'id'           => (string) ($payload['uuid'] ?? $payload['id'] ?? md5($raw)),
                'uuid'         => $payload['uuid'] ?? '',
                'name'         => $payload['displayName'] ?? '',
                'queue'        => $queue,
                'status'       => match ($set) {
                    'delayed'  => 'delayed',
                    'reserved' => 'processing',
                    default    => 'waiting',
                },
                'available_at' => $score ? Carbon::createFromTimestamp((int) $score) : null,
                'payload'      => $payload,
            ],
        ];
    }

    /** Names of all queues that have a key in Redis (a queue is its list, `:delayed`, `:reserved` or `:notify`). */
    private function queues(): array
    {
        $names = [];
        foreach ((array) $this->redis()->keys('queues:*') as $key) {
            // phpredis returns the keys with the connection prefix, predis without it.
            if (preg_match('/queues:(.+?)(?::(?:delayed|reserved|notify))?$/', (string) $key, $match)) {
                $names[$match[1]] = true;
            }
        }

        return array_keys($names);
    }

    private function key(string $queue): string
    {
        return 'queues:' . $queue;
    }

    private function redis()
    {
        return Redis::connection($this->connection);
    }
}
