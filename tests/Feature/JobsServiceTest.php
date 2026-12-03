<?php

use Illuminate\Support\Facades\DB;
use SteelAnts\LaravelBoilerplate\Services\JobsService;
use SteelAnts\LaravelBoilerplate\Services\Jobs\CountingJobsDriver;
use SteelAnts\LaravelBoilerplate\Services\Jobs\DatabaseJobsDriver;
use SteelAnts\LaravelBoilerplate\Services\Jobs\RedisJobsDriver;

beforeEach(function () {
    DB::beginTransaction();
    config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database']);
});

afterEach(function () {
    DB::rollBack();
});

function queueJob(array $overrides = []): int
{
    return DB::table('jobs')->insertGetId(array_merge([
        'queue'        => 'default',
        'payload'      => json_encode(['uuid' => 'uuid-' . uniqid(), 'displayName' => 'App\\Jobs\\Example']),
        'attempts'     => 0,
        'reserved_at'  => null,
        'available_at' => now()->getTimestamp(),
        'created_at'   => now()->getTimestamp(),
    ], $overrides));
}

describe('JobsService driver selection', function () {
    it('picks the driver of the default queue connection', function () {
        expect(JobsService::driver())->toBeInstanceOf(DatabaseJobsDriver::class);

        config(['queue.default' => 'redis', 'queue.connections.redis.driver' => 'redis']);
        expect(JobsService::driver())->toBeInstanceOf(RedisJobsDriver::class);

        config(['queue.default' => 'sync', 'queue.connections.sync.driver' => 'sync']);
        expect(JobsService::driver())->toBeInstanceOf(CountingJobsDriver::class)
            ->and(JobsService::listable())->toBeFalse()
            ->and(JobsService::jobs())->toBeEmpty();
    });
});

describe('JobsService with the database driver', function () {
    it('counts waiting, delayed and processing jobs', function () {
        queueJob();
        queueJob(['available_at' => now()->addHour()->getTimestamp()]);
        queueJob(['reserved_at' => now()->getTimestamp()]);

        expect(JobsService::counts())->toBe(['waiting' => 1, 'delayed' => 1, 'processing' => 1])
            ->and(JobsService::waitingCount())->toBe(2)
            ->and(JobsService::processingCount())->toBe(1);
    });

    it('lists jobs with a status, finds and deletes one', function () {
        $id = queueJob();
        queueJob(['reserved_at' => now()->getTimestamp()]);

        $jobs = JobsService::jobs();
        expect($jobs)->toHaveCount(2)
            ->and($jobs->pluck('status')->all())->toBe(['waiting', 'processing'])
            ->and(JobsService::find((string) $id)['name'])->toBe('App\\Jobs\\Example');

        JobsService::delete((string) $id);
        expect(JobsService::find((string) $id))->toBeNull();
    });

    it('clear removes waiting jobs and keeps the ones a worker runs', function () {
        queueJob();
        queueJob(['reserved_at' => now()->getTimestamp()]);

        JobsService::clear();

        expect(JobsService::counts())->toBe(['waiting' => 0, 'delayed' => 0, 'processing' => 1]);
    });
});

describe('JobsService failed jobs', function () {
    it('lists, finds, counts and clears them through the failed job provider', function () {
        app('queue.failer')->log('database', 'default', json_encode(['uuid' => 'failed-1', 'displayName' => 'App\\Jobs\\Broken']), new RuntimeException('boom'));

        expect(JobsService::failedCount())->toBe(1)
            ->and(JobsService::failed()->first()['name'])->toBe('App\\Jobs\\Broken')
            ->and(JobsService::findFailed('failed-1')['exception'])->toContain('boom');

        JobsService::clearFailed();
        expect(JobsService::failedCount())->toBe(0);
    });
});
