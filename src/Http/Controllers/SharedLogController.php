<?php

namespace SteelAnts\LaravelBoilerplate\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use SteelAnts\LaravelBoilerplate\Services\LogService;

/**
 * Shared link to the latest logs (route log.shared). Access only by the signature and expiry
 * of the URL from LogController::share(), the route must use the "signed" middleware.
 */
class SharedLogController extends Controller
{
    public function __invoke(): Response
    {
        abort_unless(config('boilerplate.features.log_share.enabled'), 404);

        return response(LogService::sharedText(), 200, [
            'Content-Type'  => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag'  => 'noindex, nofollow',
        ]);
    }
}
