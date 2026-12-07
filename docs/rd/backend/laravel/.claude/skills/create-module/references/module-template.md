# Module File Templates (nwidart/laravel-modules)

`module:make <Name> --api` generates the skeleton; these templates show the post-generation normalization and the files you add by hand. Placeholders: `<Name>` (Studly, e.g. `Order`), `<kebab>` (`order`), `<snake>` (`order`), `<plural>` (`orders`).

## Modules/<Name>/routes/api.php (normalized)

The RouteServiceProvider already mounts this file under `Route::middleware('api')->prefix('api')` — only add auth + the module prefix here:

```php
<?php

use Illuminate\Support\Facades\Route;
use Modules\<Name>\Http\Controllers\<Name>Controller;

Route::middleware(['auth:sanctum'])->prefix('v1/<kebab>')->group(function (): void {
    Route::get('/ping', [<Name>Controller::class, 'ping'])->name('<kebab>.ping');
    // Resource routes follow the api-endpoint skill:
    // Route::apiResource('<plural>', <Name>Controller::class)->names('<kebab>.<plural>');
});
```

Final URLs: `/api/v1/<kebab>/...`; route names come out as `api.<kebab>.*`.

## Generated provider (leave as generated) — Modules/<Name>/app/Providers/<Name>ServiceProvider.php

```php
<?php

namespace Modules\<Name>\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Nwidart\Modules\Support\ModuleServiceProvider;

class <Name>ServiceProvider extends ModuleServiceProvider
{
    protected string $name = '<Name>';

    protected string $nameLower = '<snake>';

    /** @var string[] */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];
}
```

`ModuleServiceProvider::boot()` auto-loads `Modules/<Name>/database/migrations` — every migration must still declare its `$connection` (see multi-database rules).

## Modules/<Name>/app/Models/<Name>.php

```php
<?php

namespace Modules\<Name>\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Modules\<Name>\Database\Factories\<Name>Factory;

class <Name> extends Model
{
    use HasFactory;

    protected $connection = 'mod_<snake>';

    protected $guarded = [];

    protected static function newFactory(): <Name>Factory
    {
        return <Name>Factory::new();
    }
}
```

## First module migration — Modules/<Name>/database/migrations/…

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mod_<snake>';

    public function up(): void
    {
        // Schema::create('<plural>', ...);
    }

    public function down(): void
    {
        // Schema::dropIfExists('<plural>');
    }
};
```

Migrate the module DB explicitly:

```sh
php artisan module:migrate <Name> --database=mod_<snake> --no-interaction
```

## config/database.php — connections (append)

```php
'mod_<snake>' => [
    'driver' => env('MOD_<NAME>_DB_DRIVER', 'mysql'),
    'host' => env('MOD_<NAME>_DB_HOST', '127.0.0.1'),
    'port' => env('MOD_<NAME>_DB_PORT', '3306'),
    'database' => env('MOD_<NAME>_DB_DATABASE', 'new_laravel_<snake>'),
    'username' => env('MOD_<NAME>_DB_USERNAME', 'root'),
    'password' => env('MOD_<NAME>_DB_PASSWORD', ''),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    'strict' => true,
    'engine' => null,
],
```

## Notes

- `modules_statuses.json` (project root) tracks enabled/disabled state — commit it.
- Do not touch `bootstrap/providers.php` or the root `composer.json` autoload; nwidart + merge-plugin own both concerns.
- Delete `routes/web.php` if `module:make` generated it for an `--api` module.
