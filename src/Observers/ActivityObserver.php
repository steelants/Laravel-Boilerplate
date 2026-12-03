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
            $activity->ip = $this->getIp();
            if (empty($activity->actor_id) && auth()->check()) {
                $activity->actor()->associate(auth()->user());
            }
        } else {
            $activity->ip = 'localhost';
        }
    }

    /**
     * Client IP as resolved by Laravel. Forwarding headers (X-Forwarded-For, ...)
     * are honoured only when the request comes from a proxy trusted via the
     * TrustProxies middleware, so clients cannot spoof the logged IP.
     */
    public function getIp(): ?string
    {
        return request()->ip();
    }
}
