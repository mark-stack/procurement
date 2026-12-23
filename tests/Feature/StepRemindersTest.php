<?php

use App\Models\Batch;
use App\Models\Order;
use App\Models\Quote;
use App\Models\RawMaterialQuote;
use App\Models\User;
use App\Services\NotificationImplementations\NotificationCertificatesMissingImplementation;
use App\Services\NotificationImplementations\NotificationDeliveryLateImplementation;
use App\Services\NotificationImplementations\NotificationUnmatchedLinesImplementation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

//Windows counted in days, as in production - phpunit.xml's TEST_MODE counts them in minutes
beforeEach(fn () => config(['env.test_mode' => false]));

/**
 * A batch with one piece and a sent order on it, in the state the arguments describe.
 *
 * Named apart from the other files' helpers - pest loads every file into one process.
 *
 * @return array{0: Batch, 1: Order, 2: User}
 */
function stepBatch(array $order = [], array $batch = []): array
{
    $business = createBusiness('biz');
    $user = createUser(1, $business, false, true);

    $batch = Batch::factory()->forUser($user->id)->create(['done' => false] + $batch);
    $project = createProject($user);
    $piece = pieceOnBatch($project, $batch);

    $quote = Quote::create([
        'user_id' => $user->id,
        'batch_id' => $batch->id,
        'supplier_category' => 'STEEL_MERCHANT',
        'supplier_quote_reference' => null,
        'quote_sent' => true,
        'quoted_price' => null,
        'quoted_lead_time' => null,
    ]);

    $order = Order::create($order + [
        'user_id' => $user->id,
        'batch_id' => $batch->id,
        'quote_id' => $quote->id,
        'order_sent' => true,
        'is_delivered' => false,
    ]);

    $piece->order_id = $order->id;
    $piece->save();

    return [$batch, $order, $user];
}

it('stops chasing a project whose batch was marked ordered by hand', function () {
    //A shop that rings the merchant sends no order, so the sent-order count could never reach it
    [$batch, , $user] = stepBatch(['order_sent' => false]);
    $project = $user->projects()->first() ?? \App\Models\Project::query()->first();

    expect($project->everyOrderableRowOrdered())->toBeFalse();

    $batch->update(['ordered_at' => now(), 'ordered_by_user_id' => $user->id]);

    expect($project->fresh()->everyOrderableRowOrdered())->toBeTrue();
});

it('chases a delivery that should have arrived and clears once it is booked in', function () {
    [, $order, $user] = stepBatch(['order_sent_at' => now()->subDays(10)]);

    (new NotificationDeliveryLateImplementation)->hourlyCheck();

    expect($user->unreadNotifications()->count())->toBe(1);

    //Once a day, not once an hour
    (new NotificationDeliveryLateImplementation)->hourlyCheck();
    expect($user->notifications()->count())->toBe(1);

    $order->update(['is_delivered' => true, 'received_at' => now()]);
    (new NotificationDeliveryLateImplementation)->hourlyCheck();

    expect($user->fresh()->unreadNotifications()->count())->toBe(0);
});

it('leaves a delivery alone inside the business delivery time', function () {
    [, , $user] = stepBatch(['order_sent_at' => now()->subHour()]);

    (new NotificationDeliveryLateImplementation)->hourlyCheck();

    expect($user->notifications()->count())->toBe(0);
});

it('asks for certificates once the grace has passed, and not before', function () {
    [, $order, $user] = stepBatch([
        'is_delivered' => true,
        'received_at' => now()->subDay(),
        'material_cert_numbers' => null,
    ]);

    (new NotificationCertificatesMissingImplementation)->hourlyCheck();
    expect($user->notifications()->count())->toBe(0);

    $order->update(['received_at' => now()->subDays(5)]);
    (new NotificationCertificatesMissingImplementation)->hourlyCheck();
    expect($user->unreadNotifications()->count())->toBe(1);

    $order->update(['material_cert_numbers' => 'CERT-1']);
    (new NotificationCertificatesMissingImplementation)->hourlyCheck();
    expect($user->fresh()->unreadNotifications()->count())->toBe(0);
});

it('says why a fully ordered batch still cannot finish when a line never matched', function () {
    [, $order, $user] = stepBatch();
    $project = \App\Models\Project::query()->first();

    //A sent order for the one orderable row, plus a row with no piece
    RawMaterialQuote::query()->where('project_id', $project->id)->first()
        ->replicate()->fill(['project_id' => $project->id])->save();
    \App\Models\Piece::query()->where('project_id', $project->id)->update(['order_id' => $order->id]);
    $orphan = RawMaterialQuote::query()->where('project_id', $project->id)->doesntHave('piece')->first();

    expect($orphan)->not->toBeNull();

    (new NotificationUnmatchedLinesImplementation)->hourlyCheck();

    expect($user->unreadNotifications()->count())->toBe(1);
});
