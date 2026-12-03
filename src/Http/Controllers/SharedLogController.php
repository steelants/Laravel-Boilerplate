<?php

namespace SteelAnts\LaravelBoilerplate\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use SteelAnts\LaravelBoilerplate\Services\LogService;

/**
 * Temporary shared link to the latest log entries for troubleshooting (route log.shared).
 * Access is granted only by the signature and expiry of the URL from LogController::share(),
 * the route must use the "signed" middleware.
 */
class SharedLogController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $text = LogService::sharedText($request->query('level'), $request->query('search'));

        return response($text, 200, [
            'Content-Type'            => 'text/plain; charset=UTF-8',
            'Cache-Control'           => 'no-store, private',
            'X-Robots-Tag'            => 'noindex, nofollow',
            'X-Content-Type-Options'  => 'nosniff',
            'Referrer-Policy'         => 'no-referrer',
        ]);
    }
}
