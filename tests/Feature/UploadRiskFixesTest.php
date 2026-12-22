<?php

use App\Models\MaterialListFile;
use App\Models\Project;
use App\Services\AnthropicBudget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

it('stops spending model calls for a business once its day is used up', function () {
    Cache::flush();
    config(['anthropic.daily_calls_per_business' => 2]);

    expect(AnthropicBudget::spend(7))->toBeTrue()
        ->and(AnthropicBudget::spend(7))->toBeTrue()
        ->and(AnthropicBudget::spend(7))->toBeFalse()
        ->and(AnthropicBudget::spend(8))->toBeTrue();
});

it('does not meter a call with no business behind it', function () {
    config(['anthropic.daily_calls_per_business' => 1]);

    expect(AnthropicBudget::spend(null))->toBeTrue()->and(AnthropicBudget::spend(null))->toBeTrue();
});

it('turns every metered call off when the allowance is zero', function () {
    config(['anthropic.daily_calls_per_business' => 0]);

    expect(AnthropicBudget::spend(7))->toBeFalse();
});

it('removes the stored spreadsheet when its project is deleted', function () {
    Storage::fake(MaterialListFile::DISK);

    $project = Project::factory()->create();
    Storage::disk(MaterialListFile::DISK)->put('material-list-files/9.xlsx', 'x');
    MaterialListFile::factory()->create(['project_id' => $project->id, 'path' => 'material-list-files/9.xlsx']);

    $project->delete();

    Storage::disk(MaterialListFile::DISK)->assertMissing('material-list-files/9.xlsx');
});
