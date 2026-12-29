<?php

namespace App\Support;

use App\Models\SettingRestaurant;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

class ReportWindow
{
    public const SETTING_KEY = 'report_cutoff_hour';
    public const CACHE_KEY = 'setting:report_cutoff_hour';
    public const CACHE_TTL_SECONDS = 300;

    public static function timezone(): string
    {
        return (string) config('app.timezone', 'Africa/Douala');
    }

    /**
     * Retourne [hour, minute] depuis SettingRestaurant (clé report_cutoff_hour, ex: "03:00" ou "3").
     *
     * @return array{0: int, 1: int}
     */
    public static function cutoffParts(): array
    {
        $raw = Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function () {
            return SettingRestaurant::query()
                ->where('key', self::SETTING_KEY)
                ->where('is_active', true)
                ->value('value') ?? '00:00';
        });

        $raw = trim((string) $raw);

        if (str_contains($raw, ':')) {
            [$hour, $minute] = array_pad(explode(':', $raw, 2), 2, 0);
        } else {
            $hour = $raw;
            $minute = 0;
        }

        return [
            max(0, min(23, (int) $hour)),
            max(0, min(59, (int) $minute)),
        ];
    }

    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public static function businessDateFor(?CarbonInterface $moment = null): string
    {
        $tz = self::timezone();
        [$hour, $minute] = self::cutoffParts();

        $dt = ($moment ? Carbon::instance($moment) : Carbon::now($tz))->setTimezone($tz);

        return $dt->copy()
            ->subHours($hour)
            ->subMinutes($minute)
            ->toDateString();
    }

    /**
     * Bornes d'une journée opérationnelle : [cutoff du jour, cutoff du lendemain - 1s].
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function boundsFor(?string $date = null): array
    {
        $tz = self::timezone();
        [$hour, $minute] = self::cutoffParts();
        $targetDate = $date ?: self::businessDateFor();

        $start = Carbon::createFromFormat('Y-m-d', $targetDate, $tz)
            ->setTime($hour, $minute, 0);

        $end = $start->copy()->addDay()->subSecond();

        return [$start, $end];
    }

    /**
     * Bornes d'une plage de journées opérationnelles (inclusives).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function rangeBounds(string $startDate, string $endDate): array
    {
        [$start] = self::boundsFor($startDate);
        [, $end] = self::boundsFor($endDate);

        return [$start, $end];
    }
}
