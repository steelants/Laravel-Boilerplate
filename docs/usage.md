# Usage

SteelAnts Laravel-Boilerplate provides a ready to use application skeleton.

After installation your application contains:

- A responsive Bootstrap template with light and dark theme
- Authentication pages (provided by steelants/laravel-auth)
- System management pages (users, jobs, cache, backups, logs, settings, audit)
- Base controllers, Livewire components and views in the `App` namespace for customization


## System Pages

The installer publishes system controllers under `App\Http\Controllers\System`:

- Users
- Jobs
- Cache
- Backups
- Logs
- Settings
- Audit
- API tokens

System pages are protected by the `IsSystemAdmin` middleware.

System administrators are defined by user ID in the configuration:

```env
APP_SYSTEM_ADMINS=1,2
```

### Shared log link

For troubleshooting, a system admin can send someone the latest log entries without giving them an
account. The **Share link (15 min)** button on the Logs page (`system.log.share`) creates a signed URL
to the `log.shared` route:

- valid for 15 minutes, no login or session, max 30 requests per minute,
- plain text with the latest 150 entries over all log files, newest first,
- every entry has its time, level, message (shortened to 2000 characters) and at most 10 trace lines,
- passwords, tokens, API keys, secrets, cookies and `Authorization` values are replaced with `***`,
- optional `level` and `search` filters are part of the signature, so they cannot be changed,
- a changed, unsigned or expired URL returns 403.

The URL is only returned to the browser, it is never logged or stored. Anyone with the URL can read the
logs until it expires, so share it only with the person who needs it.

To turn the feature off, remove the `log.shared` and `system.log.share` routes from `routes/web.php`;
the button hides when the route is missing.


## Navigation

Menus are registered in the published `App\Http\Middleware\GenerateMenus` middleware.

For more information see:

[Menu Builder documentation](menu.md)


## Alerts

Notifications are dispatched using the `Alert` facade:

```php
Alert::add(type: 'success', text: 'Record saved.');
```

For more information see:

[Alerts documentation](alerts.md)


## CRUD Resources

Generate a complete CRUD resource for an existing model:

```bash
php artisan make:crud Post
```

The command generates a controller, Livewire DataTable, Livewire Form, routes and optionally tests.

For more information see:

[CRUD Generation documentation](crud.md)


## Model Traits

The package provides traits for common model functionality:

| Trait | Description |
|---|---|
| `Auditable` | Automatic activity logging |
| `Fileable` | File attachments |
| `HasSettings` | Per-model key/value settings |
| `SupportSystemAdmins` | System admin flag from config |

For the full list see:

[Model Traits documentation](traits.md)


## UI Components

Blade components are available under the `boilerplate::` prefix:

```blade
<x-boilerplate::breadcrumb :items="['Home' => route('home')]" />
```

For the full list see:

[Components documentation](components.md)


## Next Steps

Continue with:

- [Configuration](configuration.md)
- [Menu Builder](menu.md)
- [Alerts](alerts.md)
- [CRUD Generation](crud.md)
