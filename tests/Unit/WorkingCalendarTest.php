<?php

use App\Support\WorkingCalendar;
use Illuminate\Support\Carbon;

//Christmas 2026 is a Friday and Boxing Day a Saturday, so the substitute holiday is Monday the 28th

it('steps over weekends with no country, as it always did', function () {
    $calendar = new WorkingCalendar;

    expect($calendar->subDays(Carbon::parse('2026-12-28'), 1)->toDateString())->toBe('2026-12-25');
    expect($calendar->addDays(Carbon::parse('2026-12-24'), 1)->toDateString())->toBe('2026-12-25');
});

it('steps over a public holiday as well', function () {
    $calendar = new WorkingCalendar('au', 'vic');

    //Christmas Day is a Friday and a holiday, so one working day after Thursday the 24th is Monday or later
    expect($calendar->addDays(Carbon::parse('2026-12-24'), 1)->toDateString())->not->toBe('2026-12-25');
    expect($calendar->isHoliday(Carbon::parse('2026-12-25')))->toBeTrue();
    expect($calendar->isWorkingDay(Carbon::parse('2026-12-25')))->toBeFalse();
});

it('counts working days between two dates, skipping holidays', function () {
    $without = new WorkingCalendar;
    $with = new WorkingCalendar('gb-eng');

    $from = Carbon::parse('2026-12-23');
    $to = Carbon::parse('2026-12-29');

    expect($with->diffInDays($from, $to))->toBeLessThan($without->diffInDays($from, $to));
    expect($with->diffInDays($to, $from))->toBe(-$with->diffInDays($from, $to));
});

it('leaves a date alone for zero days', function () {
    expect((new WorkingCalendar('au'))->subDays(Carbon::parse('2026-12-25'), 0)->toDateString())->toBe('2026-12-25');
});

it('falls back to weekends only for an unknown country or region', function () {
    $calendar = new WorkingCalendar('zz', 'nope');

    expect($calendar->isHoliday(Carbon::parse('2026-12-25')))->toBeFalse();
    expect((new WorkingCalendar('au', 'nope'))->isHoliday(Carbon::parse('2026-12-25')))->toBeFalse();
});

it('lists countries with readable names, including the UK nations', function () {
    $countries = WorkingCalendar::countries();

    expect($countries['au']['name'])->toBe('Australia');
    expect($countries['au']['regions'])->toContain('vic');
    expect($countries['gb-eng']['name'])->toBe('England');
});
