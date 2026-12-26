<?php

use App\Actions\Bar\AttachBarsToOrder;
use App\Exceptions\CutTrailIncompleteException;
use App\Models\Bar;
use App\Models\Cut;
use App\Services\CutTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('reports a complete trail when every planned part has a cut', function () {
    [, , $batch] = nestedBatch([[2500, 5], [1500, 2]]);

    expect((new CutTrail)->status($batch))->toBe(CutTrail::COMPLETE)
        ->and((new CutTrail)->discrepancies($batch))->toBe([]);
});

it('would be a disaster if a missing cut went unnoticed', function () {
    [, , $batch] = nestedBatch([[2500, 5], [1500, 2]]);

    $missing = Cut::query()->where('batch_id', $batch->id)->first();
    $missing->delete();

    $trail = new CutTrail;

    expect($trail->status($batch))->toBe(CutTrail::PARTIAL)
        ->and($trail->discrepancies($batch)[$missing->piece_id])->toBe(['expected' => $missing->piece->actual_qty ? (int) $missing->piece->actual_qty : 1, 'recorded' => (int) $missing->piece->actual_qty - 1])
        ->and(fn () => $trail->reconcile($batch))->toThrow(CutTrailIncompleteException::class);
});

it('says so when a batch was nested before cuts were recorded', function () {
    [, , $batch] = nestedBatch([[2500, 5]]);

    Cut::query()->where('batch_id', $batch->id)->delete();

    expect((new CutTrail)->status($batch))->toBe(CutTrail::NOT_RECORDED);
});

it('names the order, and stops honestly where a bar has none', function () {
    [, $user, $batch] = nestedBatch([[2500, 5], [1500, 2]]);

    $rows = (new CutTrail)->partTrail($batch);

    expect($rows)->toHaveCount(7)
        ->and($rows[0]['precision'])->toBe('none')
        ->and($rows[0]['gap'])->not->toBeNull();

    [, $order] = quoteAndOrder($user, $batch, quoteSent: true, orderSent: true);
    AttachBarsToOrder::run($batch, $order);

    foreach ((new CutTrail)->partTrail($batch) as $row) {
        expect($row['precision'])->toBe('order')->and($row['order_id'])->toBe($order->id);
    }

    //A heat number, where one was recorded, is the sharper answer
    Bar::query()->where('batch_id', $batch->id)->update(['heat_number' => 'H-77']);

    expect((new CutTrail)->partTrail($batch)[0]['precision'])->toBe('heat')
        ->and((new CutTrail)->partTrail($batch)[0]['heat_number'])->toBe('H-77');
});

it('keeps the plan and logs every move when a cut comes off different steel', function () {
    [, $user, $batch] = nestedBatch([[2500, 5], [1500, 2]]);

    $cut = Cut::query()->where('batch_id', $batch->id)->first();
    $planned = $cut->bar_id;
    $other = Bar::query()->where('batch_id', $batch->id)->where('id', '!=', $planned)->first();

    expect(fn () => $cut->deviate($user, $other, null, '  '))->toThrow(InvalidArgumentException::class);

    $cut->deviate($user, $other, null, 'Saw operator took it off the second bar');
    $cut->fresh()->deviate($user, Bar::find($planned), null, 'Put back');

    $cut = $cut->fresh();

    expect($cut->bar_id)->toBe($planned)
        ->and($cut->planned_bar_id)->toBe($planned)
        ->and($cut->deviation_reason)->toBe('Put back')
        ->and(DB::table('cut_deviation_events')->where('cut_id', $cut->id)->count())->toBe(2);

    expect((new CutTrail)->partTrail($batch)[0]['moved_from_plan'])->toBeTrue();
});

it('refuses a deviation onto another business\'s bar', function () {
    [, $user, $batch] = nestedBatch([[2500, 5]]);
    $cut = Cut::query()->where('batch_id', $batch->id)->first();

    $foreign = Bar::factory()->create();

    $this->actingAs($user)
        ->post(route('cut.deviate', $cut), ['bar_id' => $foreign->id, 'reason' => 'Wrong bar'])
        ->assertNotFound();

    expect($cut->fresh()->bar_id)->not->toBe($foreign->id);
});
