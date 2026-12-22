<?php

namespace App\Support;

use App\Models\Business;
use Illuminate\Support\Carbon;
use Spatie\Holidays\Contracts\HasRegions;
use Spatie\Holidays\CountryRegistry;
use Spatie\Holidays\Holidays;
use Throwable;

/**
 * What counts as a working day for one business: not a weekend, and not a public holiday where it is.
 *
 * Every lead time in the application is counted in working days, and until this existed that meant
 * Carbon's addWeekdays/subWeekdays - which step over Saturday and Sunday and know nothing else. A
 * Monday holiday was spent on the merchant's behalf, so a deadline counted back across Christmas or
 * Easter was a day or two optimistic and the card on the Nesting page said "on track" about a batch
 * that was not.
 *
 * The holidays are the business's country, and its state or region where the country has them
 * (Business::country, Business::region). A business with no country gets weekends only, which is
 * what everybody had before, so a business that never sets one sees no change.
 *
 * A country or region the holidays package does not know is treated as no holidays rather than as an
 * error: a deadline is a screen that has to draw, and a bad code in one row must not take the
 * Nesting page down with it.
 *
 * Zero days leaves the date alone, on whatever kind of day it is - the shop collecting off the rack
 * the morning it needs the steel - exactly as subWeekdays(0) did.
 */
class WorkingCalendar
{
    /** @var array<int, array<string, true>> holiday dates (Y-m-d) by year */
    private array $holidays = [];

    public function __construct(
        private readonly ?string $country = null,
        private readonly ?string $region = null,
    ) {}

    public static function for(?Business $business): self
    {
        return new self($business?->country, $business?->region);
    }

    public function isWorkingDay(Carbon $date): bool
    {
        return $date->isWeekday() && ! $this->isHoliday($date);
    }

    public function isHoliday(Carbon $date): bool
    {
        return isset($this->holidaysIn($date->year)[$date->toDateString()]);
    }

    public function addDays(Carbon $date, int $days): Carbon
    {
        return $this->step($date, $days);
    }

    public function subDays(Carbon $date, int $days): Carbon
    {
        return $this->step($date, -$days);
    }

    /**
     * Whole working days from $from to $to, negative when $to is earlier.
     *
     * Counts the days after $from up to and including $to, so Friday to Monday is one working day -
     * the same answer Carbon::diffInWeekdays gave.
     */
    public function diffInDays(Carbon $from, Carbon $to): int
    {
        $sign = $to->lessThan($from) ? -1 : 1;
        [$start, $end] = $sign === 1 ? [$from, $to] : [$to, $from];

        $cursor = $start->copy()->startOfDay();
        $last = $end->copy()->startOfDay();
        $count = 0;

        while ($cursor->lessThan($last)) {
            $cursor->addDay();

            if ($this->isWorkingDay($cursor)) {
                $count++;
            }
        }

        return $sign * $count;
    }

    private function step(Carbon $date, int $days): Carbon
    {
        $result = $date->copy();
        $direction = $days < 0 ? -1 : 1;
        $remaining = abs($days);

        while ($remaining > 0) {
            $result->addDays($direction);

            if ($this->isWorkingDay($result)) {
                $remaining--;
            }
        }

        return $result;
    }

    /**
     * @return array<string, true>
     */
    private function holidaysIn(int $year): array
    {
        if (isset($this->holidays[$year])) {
            return $this->holidays[$year];
        }

        $dates = [];

        if (filled($this->country)) {
            try {
                $region = filled($this->region) ? strtolower($this->region) : null;

                foreach (Holidays::for(strtolower($this->country), $year, null, $region)->get() as $holiday) {
                    $dates[$holiday->date->toDateString()] = true;
                }
            } catch (Throwable) {
                //Unknown country or region - weekends only, see the class comment
                $dates = [];
            }
        }

        return $this->holidays[$year] = $dates;
    }

    /**
     * Every country the holidays package knows, for the profile form: code => [name, regions].
     *
     * @return array<string, array{name: string, regions: array<int, string>}>
     */
    public static function countries(): array
    {
        $countries = [];

        foreach (CountryRegistry::all() as $code => $class) {
            $countries[$code] = [
                //Codes like gb-eng are not ISO regions, so the package's own class name is the label
                'name' => str_contains($code, '-')
                    ? trim(preg_replace('/(?<!^)[A-Z]/', ' $0', class_basename($class)))
                    : (\Locale::getDisplayRegion('-'.strtoupper($code), 'en') ?: strtoupper($code)),
                'regions' => is_subclass_of($class, HasRegions::class) ? $class::regions() : [],
            ];
        }

        uasort($countries, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $countries;
    }
}
