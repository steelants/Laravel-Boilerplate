<?php

namespace App\Livewire\Job;

use Illuminate\Support\Facades\Gate;
use SteelAnts\DataTable\Livewire\DataTableComponent;
use SteelAnts\LaravelBoilerplate\RenderCasts\FormatDateTime;
use SteelAnts\LaravelBoilerplate\Services\JobsService;

/**
 * Waiting and failed jobs. The rows come from JobsService (the same for every queue driver),
 * so the table uses the array dataset of DataTableComponent: search, sorting and paging run
 * over the rows in PHP.
 */
class DataTable extends DataTableComponent
{
    public bool $failed = false;

    public $listeners = [
        'jobAdded'   => '$refresh',
        'closeModal' => '$refresh',
    ];

    public function dataset(): array
    {
        return ($this->failed ? JobsService::failed() : JobsService::jobs())->all();
    }

    public function row(array $row): array
    {
        if ($this->failed) {
            return [
                'id'        => $row['id'],
                'uuid'      => $row['uuid'],
                'name'      => $row['name'],
                'queue'     => '[' . $row['connection'] . '] ' . $row['queue'],
                'failed_at' => $row['failed_at'],
            ];
        }

        return [
            'id'           => $row['id'],
            'uuid'         => $row['uuid'],
            'name'         => $row['name'],
            'queue'        => $row['queue'],
            'status'       => $row['status'],
            'available_at' => $row['available_at'],
        ];
    }

    public function headers(): array
    {
        if ($this->failed) {
            return [
                'uuid'      => __('UUID'),
                'queue'     => __('Queue'),
                'name'      => __('Name'),
                'failed_at' => __('Failed At'),
            ];
        }

        return [
            'uuid'         => __('UUID'),
            'queue'        => __('Queue'),
            'name'         => __('Name'),
            'status'       => __('Status'),
            'available_at' => __('Available At'),
        ];
    }

    /**
     * Tells apart a job a worker already picked up from one that is only sitting in the
     * queue, and from one scheduled for later.
     */
    public function renderColumnStatus($value, $row): string
    {
        $badges = [
            'processing' => ['text-bg-primary', __('Processing')],
            'delayed'    => ['text-bg-info', __('Delayed')],
            'waiting'    => ['text-bg-secondary', __('Waiting')],
        ];

        [$class, $label] = $badges[$value] ?? $badges['waiting'];

        return '<span class="badge ' . $class . '">' . e($label) . '</span>';
    }

    public function renderCasts(): array
    {
        return [
            'failed_at'    => FormatDateTime::class,
            'available_at' => FormatDateTime::class,
        ];
    }

    public function actions($item): array
    {
        if ($this->failed) {
            return [
                [
                    'type'        => 'livewire',
                    'action'      => 'trace',
                    'parameters'  => $item['uuid'],
                    'text'        => __('Trace'),
                    'actionClass' => '',
                    'iconClass'   => 'fa-solid fa-bug',
                ],
                [
                    'type'        => 'livewire',
                    'action'      => 'retry',
                    'parameters'  => $item['uuid'],
                    'text'        => __('Retry'),
                    'actionClass' => '',
                    'iconClass'   => 'fa-solid fa-sync',
                ],
            ];
        }

        return [
            [
                'type'        => 'livewire',
                'action'      => 'runNow',
                'parameters'  => $item['id'],
                'text'        => __('Run now'),
                'actionClass' => '',
                'iconClass'   => 'fa-solid fa-play',
            ],
            [
                'type'        => 'livewire',
                'action'      => 'stop',
                'parameters'  => $item['id'],
                'text'        => __('Delete'),
                'actionClass' => '',
                'iconClass'   => 'fa-solid fa-trash',
            ],
        ];
    }

    public function runNow(string $jobId): void
    {
        Gate::authorize('is-system-admin');
        if (JobsService::runNow($jobId)) {
            alert()->success(__('Job executed'))->now();
        }
    }

    public function stop(string $job_id)
    {
        Gate::authorize('is-system-admin');
        JobsService::delete($job_id);
        alert()->success(__('Job deleted'))->now();
    }

    public function trace($job_uuid)
    {
        Gate::authorize('is-system-admin');
        $this->dispatch('openModal', 'job.trace', __('Trace'), ['job_uuid' => $job_uuid]);
    }

    public function retry($job_uuid)
    {
        Gate::authorize('is-system-admin');
        JobsService::retry($job_uuid);
        alert()->success(__('Job queued for retry'))->now();
    }
}
