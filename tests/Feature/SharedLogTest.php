<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use SteelAnts\LaravelBoilerplate\Http\Controllers\SharedLogController;
use SteelAnts\LaravelBoilerplate\Services\LogService;

// Prefab classes the application gets from boilerplate:install.
if (!class_exists(\App\Http\Controllers\Controller::class)) {
    eval('namespace App\Http\Controllers; abstract class Controller extends \Illuminate\Routing\Controller {}');
}
require_once dirname(__DIR__, 2) . '/prefabs/app/Http/Controllers/BaseController.php';
require_once dirname(__DIR__, 2) . '/prefabs/app/Http/Controllers/System/LogController.php';
require_once dirname(__DIR__, 2) . '/prefabs/app/Http/Middleware/IsSystemAdmin.php';

beforeEach(function () {
    config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
    config()->set('logging.channels', []);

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

function logEntry(string $time, string $level, string $message, int $traceLines = 0): string
{
    $entry = "[{$time}] testing.{$level}: {$message}\n";
    if ($traceLines > 0) {
        $entry .= "[stacktrace]\n";
        for ($i = 0; $i < $traceLines; $i++) {
            $entry .= "#{$i} /app/File{$i}.php(1): call{$i}()\n";
        }
        $entry .= "\"} \n";
    }

    return $entry;
}

describe('LogService shared text', function () {
    it('returns the latest entries newest first over all files', function () {
        writeLog(logEntry('2026-12-01 10:00:00', 'INFO', 'older') . logEntry('2026-12-03 10:00:00', 'ERROR', 'newest'));
        writeLog(logEntry('2026-12-02 10:00:00', 'WARNING', 'middle'), 'other.log');

        $messages = array_column(LogService::recentEntries(), 'message');

        expect($messages)->toBe(['newest', 'middle', 'older']);
    });

    it('limits the number of entries and trace lines', function () {
        $content = '';
        for ($i = 0; $i < LogService::SHARE_LIMIT + 20; $i++) {
            $content .= logEntry(sprintf('2026-12-03 10:%02d:%02d', intdiv($i, 60), $i % 60), 'ERROR', "entry {$i}", 15);
        }
        writeLog($content);

        $text = LogService::sharedText();

        expect(substr_count($text, '] ERROR:'))->toBe(LogService::SHARE_LIMIT)
            ->and($text)->toContain('#9 /app/File9.php')
            ->not->toContain('#10 /app/File10.php')
            ->toContain('5 more trace lines');
    });

    it('filters by level and search', function () {
        writeLog(logEntry('2026-12-03 10:00:00', 'ERROR', 'payment failed') . logEntry('2026-12-03 10:01:00', 'INFO', 'payment ok') . logEntry('2026-12-03 10:02:00', 'ERROR', 'mail failed'));

        expect(array_column(LogService::recentEntries(level: 'error', search: 'payment'), 'message'))->toBe(['payment failed']);
    });

    it('masks secrets in the message and trace', function () {
        writeLog(logEntry(
            '2026-12-03 10:00:00',
            'ERROR',
            'Login {"password":"hunter2","api_key":"ak-123","user":"john","nested":"{\"token\":\"tk-9\"}"} Authorization: Bearer abc.def.ghi client_secret=cs-777',
        ) . "#0 /app/Http.php(1): call('password=pw-555')\n");

        $text = LogService::sharedText();

        expect($text)->not->toContain('hunter2')
            ->not->toContain('ak-123')
            ->not->toContain('tk-9')
            ->not->toContain('abc.def.ghi')
            ->not->toContain('cs-777')
            ->not->toContain('pw-555')
            ->toContain('"user":"john"');
    });

    it('says there are no entries for an empty log', function () {
        expect(LogService::sharedText())->toBe("No log entries.\n");
    });
});

describe('shared log route', function () {
    it('returns the latest entries as plain text for a valid signed link', function () {
        writeLog(logEntry('2026-12-03 10:00:00', 'ERROR', 'last error'));

        $this->get(URL::temporarySignedRoute('log.shared', now()->addMinutes(15)))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('last error');
    });

    it('rejects a link without signature', function () {
        $this->get('/log-shared')->assertForbidden();
    });

    it('rejects a link with a changed parameter', function () {
        $url = URL::temporarySignedRoute('log.shared', now()->addMinutes(15), ['level' => 'ERROR']);

        $this->get(str_replace('level=ERROR', 'level=DEBUG', $url))->assertForbidden();
    });

    it('rejects an expired link', function () {
        $url = URL::temporarySignedRoute('log.shared', now()->addMinutes(15));

        $this->travel(16)->minutes();

        $this->get($url)->assertForbidden();
    });

    it('does not start a session', function () {
        $this->get(URL::temporarySignedRoute('log.shared', now()->addMinutes(15)))
            ->assertOk()
            ->assertCookieMissing(config('session.cookie'));
    });
});

describe('generating the shared link', function () {
    it('requires login', function () {
        $this->postJson('/system/log/share')->assertUnauthorized();
    });

    it('requires a system admin', function () {
        $user = (new User())->forceFill(['id' => 1, 'is_system_admin' => false]);

        $this->actingAs($user)->postJson('/system/log/share')->assertForbidden();
    });

    it('returns a signed link with the filters', function () {
        writeLog(logEntry('2026-12-03 10:00:00', 'ERROR', 'shared error') . logEntry('2026-12-03 10:01:00', 'INFO', 'shared info'));
        $user = (new User())->forceFill(['id' => 1, 'is_system_admin' => true]);

        $url = $this->actingAs($user)->postJson('/system/log/share', ['level' => 'ERROR'])->assertOk()->json('url');

        auth()->logout();

        $this->get($url)->assertOk()->assertSee('shared error')->assertDontSee('shared info');
    });

    it('rejects an unknown level', function () {
        $user = (new User())->forceFill(['id' => 1, 'is_system_admin' => true]);

        $this->actingAs($user)->postJson('/system/log/share', ['level' => 'FOO'])->assertUnprocessable();
    });
});
