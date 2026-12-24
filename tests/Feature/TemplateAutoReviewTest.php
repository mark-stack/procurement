<?php

use App\Models\TemplateRowReview;
use App\Services\TemplateAutoReview;
use Tests\Support\FakeAnthropic;

function autoReviewPayload(): array
{
    $parsed = fn ($label) => [['id' => 1, 'description' => '310UB40', 'matched' => 'matched', 'matched_label' => $label, 'product_category' => 'UB', 'material' => 'Steel', 'grade' => '300', 'sub_qty' => 2, 'length_required' => 6000]];

    return [
        'file' => 'bom.xlsx',
        'heading_row' => 1,
        'columns' => [
            ['index' => 0, 'label' => 'Description', 'used_for' => ['Description'], 'verdict' => null, 'comment' => null],
            ['index' => 1, 'label' => 'Notes', 'used_for' => [], 'verdict' => 'correct', 'comment' => null],
        ],
        'sheet' => [
            ['n' => 1, 'cells' => ['Description', 'Notes'], 'parsed' => [], 'skipped' => false, 'verdict' => null],
            ['n' => 2, 'cells' => ['310UB40', ''], 'parsed' => $parsed('310UB40 Steel 300'), 'skipped' => false, 'verdict' => null],
            ['n' => 3, 'cells' => ['360UB51', ''], 'parsed' => $parsed('360UB51 Steel 300'), 'skipped' => false, 'verdict' => 'correct'],
            ['n' => 4, 'cells' => ['Total', ''], 'parsed' => [['id' => 'skipped', 'description' => 'Total', 'matched' => 'none', 'matched_label' => null, 'skip_reason' => 'Not recognised as a material']],
                'skipped' => true, 'skip_verdict' => null, 'match_verdict' => 'correct', 'verdict' => null],
        ],
    ];
}

it('asks only about units that have no verdict', function () {
    $units = collect((new TemplateAutoReview(FakeAnthropic::expectingNoCalls()))->units(autoReviewPayload()));

    expect($units->pluck('id')->all())->toBe(['2', '4s', 'c0'])
        ->and($units->pluck('column_index')->all())->toBe([-1, -2, 0]);
});

it('returns verdicts keyed to what was asked and ignores the rest', function () {
    $fake = FakeAnthropic::always(['verdicts' => [
        ['id' => '2', 'verdict' => 'incorrect', 'comment' => 'Should be 310UB46'],
        ['id' => '4s', 'verdict' => 'correct', 'comment' => 'ignored'],
        ['id' => 'c0', 'verdict' => 'maybe', 'comment' => null],
        ['id' => '3', 'verdict' => 'correct', 'comment' => null],
    ]]);

    $result = (new TemplateAutoReview($fake))->review(autoReviewPayload());

    expect($result['error'])->toBeNull()
        ->and($result['verdicts'])->toHaveCount(2)
        ->and($result['verdicts'][0])->toMatchArray(['sheet_row' => 2, 'column_index' => -1, 'verdict' => TemplateRowReview::INCORRECT, 'comment' => 'Should be 310UB46'])
        ->and($result['verdicts'][1])->toMatchArray(['sheet_row' => 4, 'column_index' => -2, 'comment' => null])
        ->and($result['remaining'])->toBe(1)
        ->and($fake->calls)->toHaveCount(1);
});

it('reports a failure rather than throwing', function () {
    $fake = FakeAnthropic::always(new RuntimeException('Anthropic could not be reached'));

    $result = (new TemplateAutoReview($fake))->review(autoReviewPayload());

    expect($result['verdicts'])->toBe([])->and($result['error'])->toContain('could not be reached');
});

it('does not call Anthropic when there is no key', function () {
    $fake = FakeAnthropic::expectingNoCalls();
    config(['anthropic.key' => null]);

    expect((new TemplateAutoReview($fake))->review(autoReviewPayload())['error'])->toContain('ANTHROPIC_API_KEY');
});

it('redoes its own verdicts, after the gaps, and never a person\'s', function () {
    $payload = autoReviewPayload();
    $payload['sheet'][1]['verdict'] = 'incorrect';
    $payload['sheet'][1]['ai_row'] = true;
    $payload['sheet'][2]['verdict'] = 'correct';

    $ids = collect((new TemplateAutoReview(FakeAnthropic::expectingNoCalls()))->units($payload))->pluck('id')->all();

    expect($ids)->toBe(['4s', 'c0', '2']);
});

it('answers a row skipped for being outside the plan itself, without asking the model', function () {
    $payload = autoReviewPayload();
    $payload['sheet'][3]['parsed'][0]['skip_reason'] = App\Http\Controllers\AdminTemplateImportedRowsController::OUTSIDE_PLAN;
    $payload['sheet'][3]['match_verdict'] = 'correct';
    $payload['sheet'][1]['verdict'] = 'correct';
    $payload['columns'][0]['verdict'] = 'correct';

    $result = (new TemplateAutoReview(FakeAnthropic::expectingNoCalls()))->review($payload);

    expect($result['verdicts'])->toHaveCount(1)
        ->and($result['verdicts'][0]['column_index'])->toBe(-2)
        ->and($result['verdicts'][0]['verdict'])->toBe('correct')
        ->and($result['remaining'])->toBe(0);
});
