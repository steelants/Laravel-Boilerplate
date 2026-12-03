<?php

namespace SteelAnts\LaravelBoilerplate\Services\Jobs;

use Illuminate\Support\Collection;

/**
 * What the job management page needs from a queue backend. One implementation per queue
 * driver; callers (controller, data table) use JobsService and never know which one runs.
 *
 * A job is described by an array: id (opaque, only the driver reads it), uuid, name, queue,
 * status (waiting|delayed|processing), available_at (?Carbon), payload (array).
 */
interface JobsDriver
{
    /** Jobs sitting in the queue, delayed ones and the ones a worker picked up. */
    public function jobs(): Collection;

    /** Counts per status: ['waiting' => int, 'delayed' => int, 'processing' => int]. */
    public function counts(): array;

    public function find(string $id): ?array;

    public function delete(string $id): void;

    /** Removes every waiting job (a job a worker already runs is left alone). */
    public function clear(): void;

    /** Whether jobs() lists the real jobs (false when the backend can only count them). */
    public function listable(): bool;
}
