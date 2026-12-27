<?php

use App\Actions\Bar\CreateBarsAndOffcuts;
use App\Enums\OffcutRemovalEnums;
use App\Exceptions\UnorderableNestException;
use App\Models\Batch;
use App\Models\Offcut;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function planConsuming(Offcut $o): array
{
    return ['METERAGE' => collect([(object) [
        'product_category' => $o->product_category, 'material' => $o->material, 'grade' => $o->grade,
        'surface' => $o->surface, 'product_derived_label' => '200PFC',
        'nested' => [
            'utilisedBars' => [],
            'bestResultOffcuts' => ['utilisedOffcutBars' => [[
                'sourceOffcut' => ['offcutId' => $o->id, 'cuts' => []],
                'offcutFromOffcut' => ['reusableLength' => 0],
            ]]],
        ],
    ]])];
}

it('refuses a nest that plans on an offcut another batch already claimed', function () {
    $user = offcutsIndexUser();
    $a = Batch::factory()->forUser($user->id)->create();
    $b = Batch::factory()->forUser($user->id)->create();
    $o = create_offcut_200PFC(3000, batchWithDeliveredOrder($user)->id);

    CreateBarsAndOffcuts::run(planConsuming($o), $a);

    expect(fn () => CreateBarsAndOffcuts::run(planConsuming($o), $b))
        ->toThrow(UnorderableNestException::class);
    expect($o->fresh()->batch_to_id)->toBe($a->id);
});

it('refuses to unwind a batch that has been cut', function () {
    $user = offcutsIndexUser();
    $this->actingAs($user);
    $source = create_offcut_200PFC(3000, batchWithDeliveredOrder($user)->id);
    $batch = Batch::factory()->forUser($user->id)->create();
    pieceOnBatch(createProject($user), $batch);
    $source->update(['batch_to_id' => $batch->id]);
    $batch->update(['cut_at' => now(), 'cut_by_user_id' => $user->id]);

    $this->delete(route('batches.destroy', $batch))->assertForbidden();

    expect(Batch::find($batch->id))->not->toBeNull()
        ->and($source->fresh()->batch_to_id)->toBe($batch->id);
});

it('refuses to unwind a batch whose offcut was removed by hand', function () {
    $user = offcutsIndexUser();
    $this->actingAs($user);
    $batch = Batch::factory()->forUser($user->id)->create();
    pieceOnBatch(createProject($user), $batch);
    $o = create_offcut_200PFC(1500, $batch->id);
    $o->removeFromInventory($user, OffcutRemovalEnums::TAKEN, 'Dave');

    $this->delete(route('batches.destroy', $batch))->assertForbidden();

    expect(Offcut::find($o->id))->not->toBeNull();
});

it('keeps a log of a removal after the offcut is restored', function () {
    $user = offcutsIndexUser();
    $o = create_offcut_200PFC(2400, batchWithDeliveredOrder($user)->id);
    $o->removeFromInventory($user, OffcutRemovalEnums::MISSING, 'Not on the rack');

    $this->actingAs($user)->post(route('offcuts.restore', $o->id))->assertRedirect();

    $events = DB::table('offcut_removal_events')->where('offcut_id', $o->id)->orderBy('id')->get();
    expect($events->pluck('action')->all())->toBe(['removed', 'restored'])
        ->and($events[0]->reason)->toBe('MISSING')
        ->and($events[1]->user_id)->toBe($user->id)
        ->and($o->fresh()->isRemoved())->toBeFalse();
});

it('holds back offcuts from a faulty delivery until the hold is released', function () {
    $user = offcutsIndexUser();
    $batch = batchWithDeliveredOrder($user);
    $o = create_offcut_200PFC(2400, $batch->id);
    $order = Order::where('batch_id', $batch->id)->first();

    $order->update(['receipt_nonconformance' => 'WRONG_GRADE']);
    expect($user->business->availableOffcuts()->pluck('id')->all())->toBe([]);

    $this->actingAs($user)->post(route('order.release.hold', $order))->assertRedirect();
    expect($user->business->availableOffcuts()->pluck('id')->all())->toBe([$o->id]);
});

it('does not hold back offcuts for missing paperwork', function () {
    $user = offcutsIndexUser();
    $batch = batchWithDeliveredOrder($user);
    $o = create_offcut_200PFC(2400, $batch->id);
    Order::where('batch_id', $batch->id)->update(['receipt_nonconformance' => 'CERTIFICATE_MISSING']);

    expect($user->business->availableOffcuts()->pluck('id')->all())->toBe([$o->id]);
});

it('releases the offcuts a batch consumed when it is unwound', function () {
    $user = offcutsIndexUser();
    $this->actingAs($user);
    $source = create_offcut_200PFC(3000, batchWithDeliveredOrder($user)->id);
    $batch = Batch::factory()->forUser($user->id)->create();
    pieceOnBatch(createProject($user), $batch);
    $source->update(['batch_to_id' => $batch->id]);

    $this->delete(route('batches.destroy', $batch))->assertRedirect();

    expect($source->fresh()->batch_to_id)->toBeNull()
        ->and($user->business->availableOffcuts()->pluck('id')->all())->toBe([$source->id]);
});

it('detaches a child offcut rather than leaving it pointing at a deleted source', function () {
    $user = offcutsIndexUser();
    $parent = create_offcut_200PFC(3000, batchWithDeliveredOrder($user)->id);
    $child = create_offcut_200PFC(1000, $parent->batch_from_id);
    $child->update(['offcut_from_id' => $parent->id]);

    $parent->delete();

    expect($child->fresh()->offcut_from_id)->toBeNull();
});

it('tells the order list which delivery is holding offcuts, and clears it on release', function () {
    $user = offcutsIndexUser();
    $batch = batchWithDeliveredOrder($user);
    $order = Order::where('batch_id', $batch->id)->first();

    expect($order->holdsOffcuts())->toBeFalse();

    $order->update(['receipt_nonconformance' => 'DAMAGED']);
    expect($order->fresh()->holdsOffcuts())->toBeTrue();

    $this->actingAs($user)->post(route('order.release.hold', $order))->assertRedirect();
    $released = $order->fresh();

    expect($released->holdsOffcuts())->toBeFalse()
        ->and($released->receipt_hold_released_by_user_id)->toBe($user->id);
});
