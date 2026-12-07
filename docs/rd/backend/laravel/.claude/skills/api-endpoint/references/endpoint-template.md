# Endpoint File Templates

Placeholders: `<Name>` (Studly), `<plural>` (plural snake/kebab), `<kebab>` (module kebab), `<snake>` (module snake).

## Modules/<Name>/routes/api.php addition

```php
use Modules\<Name>\Http\Controllers\<Name>Controller;

Route::middleware(['auth:sanctum'])->prefix('v1/<kebab>')->group(function (): void {
    Route::apiResource('<plural>', <Name>Controller::class)
        ->names('<kebab>.<plural>');
});
```

## Modules/<Name>/app/Http/Requests/Store<Name>Request.php

```php
<?php

namespace Modules\<Name>\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class Store<Name>Request extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gate/policy check goes here
    }

    /**
     * @return array<string, array<int|string, mixed>>
     */
    public function rules(): array
    {
        return [
            // 'title' => ['required', 'string', 'max:255'],
        ];
    }
}
```

## Modules/<Name>/app/Http/Controllers/<Name>Controller.php

```php
<?php

namespace Modules\<Name>\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controllers\HasMiddleware;
use Modules\<Name>\Http\Requests\Store<Name>Request;
use Modules\<Name>\Http\Resources\<Name>Resource;
use Modules\<Name>\Models\<Name>;
use Modules\<Name>\Services\<Name>Service;

class <Name>Controller implements HasMiddleware
{
    public function __construct(private readonly <Name>Service $service)
    {
    }

    /** @return array<class-string> */
    public static function middleware(): array
    {
        return []; // e.g. ['can:viewAny,<Name>'] once policies exist
    }

    public function index(): AnonymousResourceCollection
    {
        return <Name>Resource::collection(
            <Name>::query()->latest()->paginate()
        );
    }

    public function store(Store<Name>Request $request): JsonResponse
    {
        $model = $this->service->create($request->validated());

        return <Name>Resource::make($model)->response()->setStatusCode(201);
    }

    public function show(<Name> $<snake>): <Name>Resource
    {
        return <Name>Resource::make($<snake>);
    }
}
```

## Modules/<Name>/app/Services/<Name>Service.php

```php
<?php

namespace Modules\<Name>\Services;

use Illuminate\Support\Facades\DB;
use Modules\<Name>\Models\<Name>;

class <Name>Service
{
    public function create(array $data): <Name>
    {
        return DB::connection('mod_<snake>')->transaction(
            fn (): <Name> => <Name>::create($data)
        );
    }
}
```

## Modules/<Name>/app/Http/Resources/<Name>Resource.php

```php
<?php

namespace Modules\<Name>\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \Modules\<Name>\Models\<Name> */
class <Name>Resource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // 'title' => $this->title,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
```

## Modules/<Name>/database/factories/<Name>Factory.php

```php
<?php

namespace Modules\<Name>\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\<Name>\Models\<Name>;

/** @extends Factory<<Name>> */
class <Name>Factory extends Factory
{
    protected $model = <Name>::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            // 'title' => fake()->sentence(),
        ];
    }
}
```

The model must resolve it (module factories don't match the default `Database\Factories\...` guess):

```php
// Modules/<Name>/app/Models/<Name>.php
protected static function newFactory(): <Name>Factory
{
    return <Name>Factory::new();
}
```
