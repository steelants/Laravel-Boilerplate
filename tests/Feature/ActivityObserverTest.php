<?php

use Illuminate\Http\Request;
use SteelAnts\LaravelBoilerplate\Observers\ActivityObserver;

// Also mirrors the values into $_SERVER, because the previous implementation
// read forwarding headers straight from the superglobal.
function bindRequest(array $server): void
{
    $GLOBALS['__activityObserverServerBackup'] ??= $_SERVER;
    $_SERVER = array_merge($_SERVER, $server);

    app()->instance('request', Request::create('/', 'GET', server: $server));
}

afterEach(function () {
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

    if (isset($GLOBALS['__activityObserverServerBackup'])) {
        $_SERVER = $GLOBALS['__activityObserverServerBackup'];
        unset($GLOBALS['__activityObserverServerBackup']);
    }
});

describe('ActivityObserver IP resolution', function () {
    it('ignores spoofed forwarding headers from an untrusted client', function () {
        bindRequest([
            'REMOTE_ADDR'          => '203.0.113.10',
            'HTTP_X_FORWARDED_FOR' => '8.8.8.8',
            'HTTP_CLIENT_IP'       => '1.1.1.1',
        ]);

        expect((new ActivityObserver())->getIp())->toBe('203.0.113.10');
    });

    it('uses X-Forwarded-For when the request comes from a trusted proxy', function () {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);

        bindRequest([
            'REMOTE_ADDR'          => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
        ]);

        expect((new ActivityObserver())->getIp())->toBe('198.51.100.7');
    });
});
