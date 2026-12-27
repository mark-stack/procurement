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

    /**
     * The business's own idea of today, at the start of the day.
     *
     * The server clock is UTC, which for an Australian business is still yesterday until about
     * 10-11am: a deadline tomorrow was counted as two working days away. Every "days to go" and
     * "days behind" has to be counted from the day the person reading it is living in.
     *
     * The zone is read off the country (and state where one country spans several, as Australia
     * does). A country with more than one zone and no map here, or no country at all, keeps the
     * app's own clock, which is what this used to be.
     */
    public function today(): Carbon
    {
        $zone = $this->timezone();

        return ($zone ? Carbon::now($zone) : Carbon::now())->startOfDay();
    }

    private function timezone(): ?string
    {
        if ($this->country === null) {
            return null;
        }

        if (strtolower($this->country) === 'au') {
            return match (strtolower((string) $this->region)) {
                'nsw', 'act' => 'Australia/Sydney',
                'vic' => 'Australia/Melbourne',
                'qld' => 'Australia/Brisbane',
                'sa' => 'Australia/Adelaide',
                'wa' => 'Australia/Perth',
                'tas' => 'Australia/Hobart',
                'nt' => 'Australia/Darwin',
                default => 'Australia/Sydney',
            };
        }

        //Countries PHP lists more than one zone for, where one is where nearly everybody is
        $dominant = [
            'nz' => 'Pacific/Auckland',
            'de' => 'Europe/Berlin',
            'pt' => 'Europe/Lisbon',
            'es' => 'Europe/Madrid',
            'cl' => 'America/Santiago',
            'ec' => 'America/Guayaquil',
            'fm' => 'Pacific/Pohnpei',
        ];

        if (isset($dominant[strtolower(substr($this->country, 0, 2))])) {
            return $dominant[strtolower(substr($this->country, 0, 2))];
        }

        $zones = \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, strtoupper(substr($this->country, 0, 2)));

        return count($zones) === 1 ? $zones[0] : null;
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
