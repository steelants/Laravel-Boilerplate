<?php

namespace SteelAnts\LaravelBoilerplate\Observers;

use Illuminate\Database\Eloquent\Model;
use SteelAnts\LaravelBoilerplate\Models\Activity;

class ActivityObserver
{
    /**
     * Handle the Activity "created" event.
     */
    public function creating(Activity|Model $activity): void
    {
        if (!app()->runningInConsole()) {
            // Forwarding headers count only from proxies trusted via trustProxies(), so the IP cannot be spoofed.
            $activity->ip = request()->ip();
            if (empty($activity->actor_id) && auth()->check()) {
                $activity->actor()->associate(auth()->user());
            }
        } else {
            $activity->ip = 'localhost';
        }
    }
}
