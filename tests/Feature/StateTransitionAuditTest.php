<?php

use App\Models\Batch;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * The state-transition audit of 2026-12-27: the places where one press could undo, overwrite or
 * contradict another.
 */

it('would be a disaster if a batch marked delivered by hand could be unwound', function () {
    $user = createUser(1, createBusiness('biz'), false, true);
    $batch = Batch::factory()->forUser($user->id)->create(['delivered_at' => now()]);
    pieceOnBatch(createProject($user), $batch);

    $this->actingAs($user)->delete(route('batches.destroy', $batch))->assertForbidden();

    expect(Batch::find($batch->id))->not->toBeNull();
});

it('would be a disaster if a real order could be sent on a batch already marked bought', function () {
    $user = createUser(1, createBusiness('biz'), false, true);
    $batch = Batch::factory()->forUser($user->id)->create(['ordered_at' => now()]);
    [, $order] = quoteAndOrder($user, $batch);

    $this->actingAs($user)->post(route('order.sent', $batch), ['order_id' => $order->id])->assertForbidden();

    expect($order->fresh()->order_sent)->toBeFalse();
});

it('treats a second press of order sent as a click, not a second order', function () {
    $user = createUser(1, createBusiness('biz'), false, true);
    $batch = Batch::factory()->forUser($user->id)->create();
    [, $order] = quoteAndOrder($user, $batch);

    $this->actingAs($user);
    $this->post(route('order.sent', $batch), ['order_id' => $order->id])->assertRedirect();
    $sentAt = $order->fresh()->order_sent_at;

    $this->travel(5)->minutes();
    $this->post(route('order.sent', $batch), ['order_id' => $order->id])->assertRedirect();

    expect($order->fresh()->order_sent)->toBeTrue()
        ->and($order->fresh()->order_sent_at->equalTo($sentAt))->toBeTrue();
});

it('keeps the first time and name when a milestone is pressed twice', function () {
    $user = createUser(1, createBusiness('biz'), false, true);
    $batch = Batch::factory()->forUser($user->id)->create(['ordered_at' => null]);
    pieceOnBatch(createProject($user), $batch);

    $this->actingAs($user)->post(route('batch.all.ordered', $batch));
    $first = $batch->fresh()->ordered_at;

    //The gate refuses the replay; the lock covers the press that was already past it
    $this->travel(5)->minutes();
    $this->post(route('batch.all.ordered', $batch));

    expect($batch->fresh()->ordered_at->equalTo($first))->toBeTrue();
});

it('records both merchants when two group marks are pressed one after the other', function () {
    $user = createUser(1, createBusiness('biz'), false, true);
    $batch = Batch::factory()->forUser($user->id)->create();
    pieceOnBatch(createProject($user), $batch);

    $groups = array_keys((new \App\Formatters\SupplierFormatter)->supplierGroups($user->business));
    expect(count($groups))->toBeGreaterThan(1);

    $this->actingAs($user);
    $this->post(route('batch.group.ordered', $batch), ['supplier_group' => $groups[0]])->assertRedirect();
    $this->post(route('batch.group.ordered', $batch), ['supplier_group' => $groups[1]])->assertRedirect();
    $this->post(route('batch.group.quoted', $batch), ['supplier_group' => $groups[0]])->assertRedirect();

    expect($batch->fresh()->ordered_supplier_groups)->toBe([$groups[0], $groups[1]])
        ->and($batch->fresh()->quoted_supplier_groups)->toBe([$groups[0]]);
});

it('does not flip a project back when the same done request is replayed', function () {
    $user = createUser(1, createBusiness('gmail'), false, true);
    $project = createProject($user);

    $this->actingAs($user);
    $this->delete(route('projects.destroy', $project->id).'?done=1');
    $this->delete(route('projects.destroy', $project->id).'?done=1');

    expect($project->fresh()->done)->toBeTruthy();

    $this->delete(route('projects.destroy', $project->id).'?done=0');
    $this->delete(route('projects.destroy', $project->id).'?done=0');

    expect($project->fresh()->done)->toBeFalsy();
});
