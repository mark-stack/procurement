<?php

use App\Models\Batch;
use App\Models\MaterialCertificate;
use App\Models\MaterialListFile;
use App\Models\Order;
use App\Models\Project;
use App\Models\Quote;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * Isolation here is by convention - Project, Batch, Quote and Order carry no business id, and there is
 * no tenant global scope - so the thing most likely to break it is a new route that binds a model
 * and forgets to ask who owns it.
 *
 * This reads the controller behind every signed-in route that binds one of the tenant-owned models
 * and fails if its source never authorises. It is a tripwire, not a proof: it cannot tell a correct
 * check from a present one, which is what the behavioural tests in the rest of the suite are for.
 */
it('has an ownership check behind every route that binds a tenant-owned model', function () {
    $owned = [Batch::class, MaterialCertificate::class, MaterialListFile::class, Order::class, Project::class, Quote::class];

    $unguarded = [];
    $inspected = 0;

    foreach (Route::getRoutes() as $route) {
        /** @var LaravelRoute $route */
        if (str_starts_with($route->uri(), 'admin') || ! in_array('auth', $route->gatherMiddleware(), true)) {
            continue;
        }

        $action = $route->getAction('uses');

        if (! is_string($action) || ! str_contains($action, '\\')) {
            continue;
        }

        [$class, $method] = array_pad(explode('@', $action), 2, '__invoke');

        $bindsOwned = false;
        foreach ($route->signatureParameters(['subClass' => \Illuminate\Database\Eloquent\Model::class]) as $parameter) {
            $type = $parameter->getType()?->getName();
            if ($type !== null && in_array($type, $owned, true)) {
                $bindsOwned = true;
            }
        }

        if (! $bindsOwned) {
            continue;
        }

        $inspected++;

        $reflection = new ReflectionMethod($class, $method);
        $source = implode('', array_slice(
            file($reflection->getFileName()),
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1,
        ));

        //The method itself, its FormRequest (authorize() reads $user->can('owned')), or a policy gate
        $requests = collect($reflection->getParameters())
            ->map(fn ($parameter) => $parameter->getType()?->getName())
            ->filter(fn ($type) => $type !== null && is_subclass_of($type, \Illuminate\Foundation\Http\FormRequest::class))
            ->map(fn ($type) => file_get_contents((new ReflectionClass($type))->getFileName()))
            ->implode("\n");

        $guarded = str_contains($source.$requests, "'owned'")
            || str_contains($source, 'authorize(')
            || str_contains($source, '->can(');

        if (! $guarded) {
            $unguarded[] = $route->methods()[0].' /'.$route->uri().' -> '.$class.'@'.$method;
        }
    }

    //If the route walk silently stopped matching anything, an empty list would prove nothing
    expect($inspected)->toBeGreaterThan(15);

    expect($unguarded)->toBe([], 'These routes bind a tenant-owned model with no ownership check: '.implode('; ', $unguarded));
});

it('refuses, rather than errors, when a user with no business meets any ownership policy', function () {
    $stranger = \App\Models\User::factory()->create(['business_id' => null]);
    $owner = createUser(1, createBusiness('owner'), false, true);

    foreach ([
        new Project(['user_id' => $owner->id]),
        new Quote(['user_id' => $owner->id]),
        new Order(['user_id' => $owner->id]),
        new Batch(['user_id' => $owner->id]),
    ] as $model) {
        $model->setRelation('user', $owner);

        expect(Gate::forUser($stranger)->allows('owned', $model))->toBeFalse();
    }
});
