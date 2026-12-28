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

it('refuses to unwind a batch whose bar another batch\'s cut was moved onto', function () {
    [, $user, $a] = nestedBatch([[2500, 5]]);
    $bar = Bar::query()->where('batch_id', $a->id)->first();
    $b = App\Models\Batch::create(['user_id' => $user->id]);
    Cut::create(['piece_id' => App\Models\Piece::first()->id, 'batch_id' => $b->id, 'bar_id' => $bar->id, 'length' => 100]);

    $this->actingAs($user)->delete(route('batches.destroy', $a))->assertForbidden();

    expect(Cut::query()->where('batch_id', $b->id)->count())->toBe(1)
        ->and(App\Models\Batch::find($a->id))->not->toBeNull();
});

it('refuses to unwind a batch whose offcut another batch\'s cut was moved onto', function () {
    [, $user, $a] = nestedBatch([[2500, 5]]);
    $offcut = App\Models\Offcut::query()->where('batch_from_id', $a->id)->whereNull('batch_to_id')->first();
    $b = App\Models\Batch::create(['user_id' => $user->id]);
    Cut::create(['piece_id' => App\Models\Piece::first()->id, 'batch_id' => $b->id, 'offcut_id' => $offcut->id, 'length' => 100]);

    $this->actingAs($user)->delete(route('batches.destroy', $a))->assertForbidden();

    expect(Cut::query()->where('batch_id', $b->id)->count())->toBe(1);
});

it('does not let bulk delete take the rows of a batch that has been marked cut', function () {
    [, $user, $batch] = nestedBatch([[2500, 5], [1500, 2]]);
    $batch->update(['cut_at' => now(), 'cut_by_user_id' => $user->id]);
    $before = Cut::count();

    $this->actingAs($user)->post(route('raw.material.quote.bulk.destroy'), [
        'selectedRawMaterialQuoteIds' => App\Models\RawMaterialQuote::query()->pluck('id')->all(),
    ]);

    expect(Cut::count())->toBe($before)->and(App\Models\Batch::find($batch->id))->not->toBeNull();
});

it('does not sweep a marked batch even once its pieces are gone', function () {
    [$business, $user, $batch] = nestedBatch([[2500, 5]]);
    $batch->update(['delivered_at' => now()]);
    App\Models\Piece::query()->where('batch_id', $batch->id)->update(['batch_id' => null]);
    App\Models\Quote::query()->where('batch_id', $batch->id)->delete();

    App\Actions\Batch\DeleteBatchesWithoutPieces::run($business);

    expect(App\Models\Batch::find($batch->id))->not->toBeNull();
});

it('refuses to move a cut onto an offcut another batch has consumed, and claims a free one', function () {
    [, $user, $a] = nestedBatch([[2500, 5]]);
    $cut = Cut::query()->where('batch_id', $a->id)->first();
    $other = App\Models\Batch::create(['user_id' => $user->id]);
    $offcut = App\Models\Offcut::query()->where('batch_from_id', $a->id)->first();

    $offcut->update(['batch_to_id' => $other->id]);
    $this->actingAs($user)->post(route('cut.deviate', $cut), ['offcut_id' => $offcut->id, 'reason' => 'took the offcut'])
        ->assertSessionHasErrors('offcut_id');
    expect($cut->fresh()->offcut_id)->not->toBe($offcut->id);

    $offcut->update(['batch_to_id' => null]);
    $this->actingAs($user)->post(route('cut.deviate', $cut), ['offcut_id' => $offcut->id, 'reason' => 'took the offcut']);
    expect($cut->fresh()->offcut_id)->toBe($offcut->id)
        ->and($offcut->fresh()->batch_to_id)->toBe($a->id);
});

it('would be a disaster if another business could move a cut on your batch', function () {
    [, , $batch] = nestedBatch([[2500, 5], [1500, 2]]);
    $cut = Cut::query()->where('batch_id', $batch->id)->first();
    $bar = Bar::query()->where('batch_id', $batch->id)->where('id', '!=', $cut->bar_id)->first();
    $planned = $cut->bar_id;

    $stranger = createUser(9, createBusiness('stranger'), false, true);

    $this->actingAs($stranger)
        ->post(route('cut.deviate', $cut), ['bar_id' => $bar->id, 'reason' => 'Not your batch'])
        ->assertForbidden();

    expect($cut->fresh()->bar_id)->toBe($planned)
        ->and(DB::table('cut_deviation_events')->where('cut_id', $cut->id)->count())->toBe(0);
});

it('would be a disaster if a deviation was accepted with no reason or no steel named', function () {
    [, $user, $batch] = nestedBatch([[2500, 5], [1500, 2]]);
    $cut = Cut::query()->where('batch_id', $batch->id)->first();
    $other = Bar::query()->where('batch_id', $batch->id)->where('id', '!=', $cut->bar_id)->first();

    //No reason, a throwaway reason, neither bar nor offcut, and both at once
    $this->actingAs($user)->post(route('cut.deviate', $cut), ['bar_id' => $other->id])
        ->assertSessionHasErrors('reason');
    $this->actingAs($user)->post(route('cut.deviate', $cut), ['bar_id' => $other->id, 'reason' => 'no'])
        ->assertSessionHasErrors('reason');
    $this->actingAs($user)->post(route('cut.deviate', $cut), ['reason' => 'A perfectly good reason'])
        ->assertSessionHasErrors(['bar_id', 'offcut_id']);
    $this->actingAs($user)->post(route('cut.deviate', $cut), ['bar_id' => $other->id, 'offcut_id' => 1, 'reason' => 'A perfectly good reason'])
        ->assertSessionHasErrors();

    expect(DB::table('cut_deviation_events')->where('cut_id', $cut->id)->count())->toBe(0);
});
