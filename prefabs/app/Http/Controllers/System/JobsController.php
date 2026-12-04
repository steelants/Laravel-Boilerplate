<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\BaseController;
use SteelAnts\LaravelBoilerplate\Helpers\JobHelper;
use SteelAnts\LaravelBoilerplate\Services\JobsService;

class JobsController extends BaseController
{
    public function index()
    {
        return view('system.job.index', [
            'layout'           => config('boilerplate.layouts.system'),
            'waiting_count'    => JobsService::waitingCount(),
            'processing_count' => JobsService::processingCount(),
            'failed_count'     => JobsService::failedCount(),
            'listable'         => JobsService::listable(),
            'clearable'        => JobsService::clearable(),
            'jobs_classes'     => JobHelper::getAllManuallyRunnableJobs(),
        ]);
    }

    public function clear()
    {
        JobsService::clearFailed();

        return redirect()->route('system.jobs.index')->with('success', __('Jobs cleared!'));
    }

    public function rerun()
    {
        JobsService::retryAll();

        return redirect()->route('system.jobs.index')->with('success', __('Failed jobs queued for retry!'));
    }

    public function stop()
    {
        JobsService::clear();

        return redirect()->route('system.jobs.index')->with('success', __('Waiting jobs stopped!'));
    }
}
