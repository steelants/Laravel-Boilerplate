<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use SteelAnts\LaravelBoilerplate\Http\Controllers\SharedLogController;
use SteelAnts\LaravelBoilerplate\Services\LogService;

// Prefab classes the application gets from install:boilerplate.
if (!class_exists(\App\Http\Controllers\Controller::class)) {
    eval('namespace App\Http\Controllers; abstract class Controller extends \Illuminate\Routing\Controller {}');
}
require_once dirname(__DIR__, 2) . '/prefabs/app/Http/Controllers/BaseController.php';
require_once dirname(__DIR__, 2) . '/prefabs/app/Http/Controllers/System/LogController.php';
require_once dirname(__DIR__, 2) . '/prefabs/app/Http/Middleware/IsSystemAdmin.php';

beforeEach(function () {
    config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
    config()->set('logging.channels', []);
    config()->set('boilerplate.features.log_share.enabled', true);

    $this->storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'boilerplate-shared-log-' . uniqid();
    File::ensureDirectoryExists($this->storage . DIRECTORY_SEPARATOR . 'logs');
    app()->useStoragePath($this->storage);

    // Same as stubs/routes.stub
    Route::post('/system/log/share', [\App\Http\Controllers\System\LogController::class, 'share'])
        ->middleware(['web', 'auth', \App\Http\Middleware\IsSystemAdmin::class])
        ->name('system.log.share');
    Route::get('/log-shared', SharedLogController::class)
        ->middleware(['web', 'signed', 'throttle:30,1'])
        ->withoutMiddleware([\Illuminate\Session\Middleware\StartSession::class, \Illuminate\View\Middleware\ShareErrorsFromSession::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])
        ->name('log.shared');
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function () {
    File::deleteDirectory($this->storage);
});

function writeLog(string $content, string $file = 'laravel.log'): void
{
    File::put(storage_path('logs' . DIRECTORY_SEPARATOR . $file), $content);
}

function logEntry(string $time, string $message, int $traceLines = 0): string
{
    $entry = "[{$time}] testing.ERROR: {$message}\n";
    if ($traceLines > 0) {
        $entry .= "[stacktrace]\n";
        for ($i = 0; $i < $traceLines; $i++) {
            $entry .= "#{$i} /app/File{$i}.php(1): call{$i}()\n";
        }
        $entry .= "\"} \n";
    }

    return $entry;
}

function systemAdmin(bool $isAdmin = true): User
{
    return (new User())->forceFill(['id' => 1, 'is_system_admin' => $isAdmin]);
}

it('is disabled by default', function () {
    $config = require dirname(__DIR__, 2) . '/config/boilerplate.php';

    expect($config['features']['log_share']['enabled'])->toBeFalse();
});

describe('LogService::sharedText', function () {
    it('returns the end of the newest log and skips the debug log', function () {
        writeLog(logEntry('2026-12-01 10:00:00', 'older') . logEntry('2026-12-03 10:00:00', 'newest'));
        writeLog(logEntry('2026-12-03 11:00:00', 'debug noise'), 'debug-2026-12-03.log');
        touch(storage_path('logs/debug-2026-12-03.log'), time() + 60);

        $text = LogService::sharedText();

        expect($text)->toContain('older')->toContain('newest')->not->toContain('debug noise');
    });

    it('limits the number of lines', function () {
        $content = '';
        for ($i = 0; $i < 400; $i++) {
            $content .= logEntry('2026-12-03 10:00:00', "entry {$i}");
        }
        writeLog($content);

        $text = LogService::sharedText(300);

        expect(substr_count($text, '] testing.ERROR:'))->toBe(300)
            ->and($text)->toContain('entry 399')
            ->not->toContain('entry 99 ');
    });

    it('masks secrets in the message and trace', function () {
        writeLog(logEntry(
            '2026-12-03 10:00:00',
            'Login {"password":"hunter 2 x","api_key":"ak-123","user":"john","nested":"{\"token\":\"tk 9\"}"} Authorization: Bearer abc.def.ghi client_secret=cs-777',
        ) . "#0 /app/Http.php(1): call('password=pw-555')\n"
          . "array ('Authorization' => 'Bearer arr.tok', 'name' => 'Joe')\n"
          . "Array ( [password] => pr-pass [email] => joe@example.com )\n");

        $text = LogService::sharedText();

        expect($text)->not->toContain('hunter')
            ->not->toContain(' 2 x')
            ->not->toContain('ak-123')
            ->not->toContain('tk 9')
            ->not->toContain('abc.def.ghi')
            ->not->toContain('cs-777')
            ->not->toContain('pw-555')
            ->not->toContain('arr.tok')
            ->not->toContain('pr-pass')
            ->toContain('"user":"john"')
            ->toContain("'name' => 'Joe'")
            ->toContain('[email] => joe@example.com');
    });

    it('says there are no entries for an empty log', function () {
        expect(LogService::sharedText())->toBe("No log entries.\n");
    });
});

describe('shared log route', function () {
    it('returns the latest entries as plain text for a valid signed link', function () {
        writeLog(logEntry('2026-12-03 10:00:00', 'last error'));

        $this->get(URL::temporarySignedRoute('log.shared', now()->addMinutes(15)))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('last error')
            ->assertCookieMissing(config('session.cookie'));
    });

    it('rejects a link without signature or with a changed one', function () {
        $url = URL::temporarySignedRoute('log.shared', now()->addMinutes(15));

        $this->get('/log-shared')->assertForbidden();
        $this->get($url . 'x')->assertForbidden();
    });

    it('rejects an expired link', function () {
        $url = URL::temporarySignedRoute('log.shared', now()->addMinutes(15));

        $this->travel(16)->minutes();

        $this->get($url)->assertForbidden();
    });

    it('returns 404 when the feature is disabled', function () {
        config()->set('boilerplate.features.log_share.enabled', false);

        $this->get(URL::temporarySignedRoute('log.shared', now()->addMinutes(15)))->assertNotFound();
    });
});

describe('generating the shared link', function () {
    it('requires login and a system admin', function () {
        $this->postJson('/system/log/share')->assertUnauthorized();
        $this->actingAs(systemAdmin(false))->postJson('/system/log/share')->assertForbidden();
    });

    it('returns a signed link valid for the configured time', function () {
        config()->set('boilerplate.features.log_share.minutes', 5);
        writeLog(logEntry('2026-12-03 10:00:00', 'shared error'));

        $url = $this->actingAs(systemAdmin())->postJson('/system/log/share')->assertOk()->json('url');
        auth()->logout();

        $this->get($url)->assertOk()->assertSee('shared error');

        $this->travel(6)->minutes();
        $this->get($url)->assertForbidden();
    });

    it('returns 404 when the feature is disabled', function () {
        config()->set('boilerplate.features.log_share.enabled', false);

        $this->actingAs(systemAdmin())->postJson('/system/log/share')->assertNotFound();
    });
});
