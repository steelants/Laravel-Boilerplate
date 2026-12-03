# Upgrade Guide

## v3.3.0 -> v3.3.1

### Activity log IP can no longer be spoofed

`ActivityObserver` stored the first public IP it found in the `Client-IP`, `X-Forwarded-For`,
`Forwarded` ... headers. A client could send any of them and choose the IP written to the activity log.
The IP now comes from `request()->ip()`, which reads forwarding headers only from proxies trusted via
Laravel's `trustProxies()`.

No code change is needed. When the application runs behind a reverse proxy and does not configure
`trustProxies()` in `bootstrap/app.php`, the activity log now contains the proxy address instead of the
client. Configure the trusted proxies there to log the client IP again.

### Shared log link

The Logs page can show a new **Share link** button that creates a signed URL with the latest log
entries, readable without login for 15 minutes. It is off by default; turn it on with
`BOILERPLATE_LOG_SHARE=true` and change the validity with `BOILERPLATE_LOG_SHARE_MINUTES`.
See [Shared log link](../usage.md#shared-log-link).

The routes, the `LogController::share()` action and the button are part of the published scaffolding.
Run the installer to get them:

```bash
php artisan install:boilerplate
```

It replaces the `BOILERPLATE routes` block in `routes/web.php` and asks before overwriting a customized
`app/Http/Controllers/System/LogController.php` or `resources/views/system/log/index.blade.php`.
If you keep your own versions, add the `share()` action and the button from the package prefabs by hand.
Without the `system.log.share` route the button stays hidden.
