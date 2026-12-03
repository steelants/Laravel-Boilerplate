<?php

use Illuminate\Http\Request;
use SteelAnts\LaravelBoilerplate\Models\Activity;
use SteelAnts\LaravelBoilerplate\Observers\ActivityObserver;

// Resolves the IP like an HTTP request with the given server variables.
// They go to $_SERVER too, because the previous implementation read headers from it.
function activityIpFor(array $server): ?string
{
    $backup = $_SERVER;
    $_SERVER = array_merge($_SERVER, $server);
    app()->instance('request', Request::create('/', 'GET', server: $server));

    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $console->setValue(app(), false);

    try {
        $activity = new Activity();
        (new ActivityObserver())->creating($activity);

        return $activity->ip;
    } finally {
        $console->setValue(app(), null);
        $_SERVER = $backup;
    }
}

afterEach(function () {
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

describe('ActivityObserver IP', function () {
    it('ignores spoofed forwarding headers from an untrusted client', function () {
        expect(activityIpFor([
            'REMOTE_ADDR'          => '203.0.113.10',
            'HTTP_X_FORWARDED_FOR' => '8.8.8.8',
            'HTTP_CLIENT_IP'       => '1.1.1.1',
        ]))->toBe('203.0.113.10');
    });

    it('uses X-Forwarded-For when the request comes from a trusted proxy', function () {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);

        expect(activityIpFor([
            'REMOTE_ADDR'          => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
        ]))->toBe('198.51.100.7');
    });
});
