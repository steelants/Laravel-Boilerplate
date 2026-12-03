<?php

namespace App\Livewire\Job;

use Livewire\Component;
use SteelAnts\LaravelBoilerplate\Attributes\AllowInModal;
use SteelAnts\LaravelBoilerplate\Services\JobsService;

#[AllowInModal(ability: 'is-system-admin')]
class Trace extends Component
{
    public $exception = '';

    public function mount($job_uuid)
    {
        $this->exception = JobsService::findFailed($job_uuid)['exception'] ?? __('Exception is no longer available.');
    }

    public function render()
    {
        return <<<'blade'
            <pre>{{ $exception }}</pre>
        blade;
    }
}
