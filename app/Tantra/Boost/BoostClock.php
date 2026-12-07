<?php

declare(strict_types=1);

namespace App\Tantra\Boost;

use App\Models\User;
use App\Support\Timezone;
use App\Tantra\Review\Models\WorkspaceSettings;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Throwable;

/**
 * tantra: when a teammate's boost action may go out (Adi 2026-12-08, after the
 * 30 Nov restrictions). Every teammate still engages on every post; safety comes
 * only from the timing looking human:
 *
 * - nothing in the first 10 minutes after go-live;
 * - each account starts at its own front-weighted moment (log-normal, median
 *   about 75 minutes, up to 36 hours), so most engagement still lands in the
 *   first few hours;
 * - an account acts only between 08:00 and 22:00 in its member's timezone; a
 *   moment outside moves to the next opening with fresh jitter.
 */
final class BoostClock
{
    public function __construct(private BoostRandom $random) {}

    /**
     * The member's own timezone, else the one on the workspace they review,
     * else the boost default (Asia/Kolkata). A user zone left at the app default
     * (UTC) counts as never set.
     */
    public static function timezoneFor(?User $user, ?string $workspaceId = null): string
    {
        if ($user !== null) {
            $own = (string) $user->timezone;
            if ($own !== '' && $own !== Timezone::DEFAULT && self::valid($own)) {
                return $own;
            }
            $zone = WorkspaceSettings::query()->where('review_owner_user_id', $user->id)->whereNotNull('timezone')->value('timezone');
        } else {
            $zone = $workspaceId !== null ? WorkspaceSettings::query()->whereKey($workspaceId)->value('timezone') : null;
        }

        return is_string($zone) && $zone !== '' && self::valid($zone) ? $zone : self::defaultZone();
    }

    public static function defaultZone(): string
    {
        $zone = (string) config('tantra.boost.timezone', 'Asia/Kolkata');

        return self::valid($zone) ? $zone : 'Asia/Kolkata';
    }

    /** Seconds after go-live an account's first touch lands: never under the first delay, rarely past a few hours, never past the spread cap. */
    public function engagementDelay(): int
    {
        $median = (float) config('tantra.boost.spread_median', 4500);
        $sigma = (float) config('tantra.boost.spread_sigma', 1.0);
        $seconds = (int) round($median * exp($sigma * self::inverseNormal($this->random->unit())));

        return max(self::firstDelay(), min((int) config('tantra.boost.spread_max', 129600), $seconds));
    }

    public static function firstDelay(): int
    {
        return (int) config('tantra.boost.first_delay', 600);
    }

    public function inHours(CarbonImmutable $at, string $zone): bool
    {
        [$open, $close] = self::hours();
        $local = $at->setTimezone($zone);
        $minute = $local->hour * 60 + $local->minute;

        return $minute >= $open * 60 && $minute < $close * 60;
    }

    /** $at when it is inside the account's hours, else the next opening plus fresh jitter. */
    public function fit(CarbonImmutable $at, string $zone): CarbonImmutable
    {
        if ($this->inHours($at, $zone)) {
            return $at;
        }

        [$open] = self::hours();
        $local = $at->setTimezone($zone);
        $day = $local->hour < $open ? $local : $local->addDay();
        [$min, $max] = (array) config('tantra.boost.opening_jitter', [180, 5400]);

        return $day->setTime($open, 0)->addSeconds($this->random->int((int) $min, (int) $max))->utc();
    }

    /** A moment in the account's next day window, spread over its first hours (a ceiling was hit today). */
    public function nextDay(CarbonImmutable $now, string $zone): CarbonImmutable
    {
        [$open] = self::hours();
        [$min, $max] = (array) config('tantra.boost.defer_spread', [300, 14400]);

        return $now->setTimezone($zone)->addDay()->setTime($open, 0)->addSeconds($this->random->int((int) $min, (int) $max))->utc();
    }

    /** The start of the account's local day, for its daily ceiling. */
    public static function startOfDay(CarbonImmutable $now, string $zone): CarbonImmutable
    {
        return $now->setTimezone($zone)->startOfDay()->utc();
    }

    /** @return array{0: int, 1: int} the local opening and closing hours */
    public static function hours(): array
    {
        $hours = array_values((array) config('tantra.boost.hours', [8, 22]));

        return [(int) ($hours[0] ?? 8), (int) ($hours[1] ?? 22)];
    }

    private static function valid(string $zone): bool
    {
        try {
            new DateTimeZone($zone);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** The standard normal quantile of $p in (0, 1) (Acklam's approximation, error under 1.2e-9). */
    public static function inverseNormal(float $p): float
    {
        $a = [-39.69683028665376, 220.9460984245205, -275.9285104469687, 138.3577518672690, -30.66479806614716, 2.506628277459239];
        $b = [-54.47609879822406, 161.5858368580409, -155.6989798598866, 66.80131188771972, -13.28068155288572];
        $c = [-0.007784894002430293, -0.3223964580411365, -2.400758277161838, -2.549732539343734, 4.374664141464968, 2.938163982698783];
        $d = [0.007784695709041462, 0.3224671290700398, 2.445134137142996, 3.754408661907416];
        $low = 0.02425;

        if ($p < $low) {
            $q = sqrt(-2 * log($p));

            return ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }
        if ($p > 1 - $low) {
            $q = sqrt(-2 * log(1 - $p));

            return -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }

        $q = $p - 0.5;
        $r = $q * $q;

        return ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q
            / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1);
    }
}
