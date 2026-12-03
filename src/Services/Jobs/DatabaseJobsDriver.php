<?php

namespace SteelAnts\LaravelBoilerplate\Services\Jobs;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use SteelAnts\LaravelBoilerplate\Models\Job;

/** Queue driver `database`: the `jobs` table. */
class DatabaseJobsDriver implements JobsDriver
{
    public function jobs(): Collection
    {
        return Job::query()->orderBy('id')->get()->map(fn (Job $job) => $this->describe($job));
    }

    public function counts(): array
    {
        $processing = Job::whereNotNull('reserved_at')->count();
        $delayed = Job::whereNull('reserved_at')->where('available_at', '>', now()->getTimestamp())->count();

        return [
            'waiting'    => Job::whereNull('reserved_at')->count() - $delayed,
            'delayed'    => $delayed,
            'processing' => $processing,
        ];
    }

    public function find(string $id): ?array
    {
        $job = Job::find($id);

        return $job ? $this->describe($job) : null;
    }

    public function delete(string $id): void
    {
        DB::table('jobs')->where('id', $id)->delete();
    }

    public function clear(): void
    {
        DB::table('jobs')->whereNull('reserved_at')->delete();
    }

    public function listable(): bool
    {
        return true;
    }

    private function describe(Job $job): array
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
}
