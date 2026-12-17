<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

class AppealConfigService
{
    public const int DEFAULT_DEADLINE_HOURS = 72;

    public const int MIN_DEADLINE_HOURS = 1;

    public const int MAX_DEADLINE_HOURS = 720;

    public const int MIN_DEMO_DEADLINE_MINUTES = 1;

    public const int MAX_DEMO_DEADLINE_MINUTES = 10080;

    public const int MAX_ATTEMPTS = 3;

    public const string CURRENT_TC_VERSION = 'v2-appeal-closure';

    public function hasAdequateTcVersion(?string $tcVersion): bool
    {
        return $tcVersion === self::CURRENT_TC_VERSION;
    }

    public function isEnabled(): bool
    {
        return (bool) config('klik.appeal.enabled', false);
    }

    public function isAutoCloseEnabled(): bool
    {
        return $this->isEnabled() && (bool) config('klik.appeal.auto_close_enabled', false);
    }

    public function maxAttempts(): int
    {
        return self::MAX_ATTEMPTS;
    }

    public function isDemoMode(): bool
    {
        $demoMinutes = config('klik.appeal.demo_deadline_minutes');

        if ($demoMinutes === null || $demoMinutes === '') {
            return false;
        }

        $this->parseBoundedInt(
            $demoMinutes,
            self::MIN_DEMO_DEADLINE_MINUTES,
            self::MAX_DEMO_DEADLINE_MINUTES,
            'KLIK_APPEAL_DEMO_DEADLINE_MINUTES'
        );

        return true;
    }

    public function deadlineSeconds(): int
    {
        $demoMinutes = config('klik.appeal.demo_deadline_minutes');

        if ($demoMinutes !== null && $demoMinutes !== '') {
            $minutes = $this->parseBoundedInt(
                $demoMinutes,
                self::MIN_DEMO_DEADLINE_MINUTES,
                self::MAX_DEMO_DEADLINE_MINUTES,
                'KLIK_APPEAL_DEMO_DEADLINE_MINUTES'
            );

            return $minutes * 60;
        }

        $hours = $this->parseBoundedInt(
            config('klik.appeal.deadline_hours', self::DEFAULT_DEADLINE_HOURS),
            self::MIN_DEADLINE_HOURS,
            self::MAX_DEADLINE_HOURS,
            'KLIK_APPEAL_DEADLINE_HOURS'
        );

        return $hours * 3600;
    }

    public function calculateDeadline(CarbonInterface $from): CarbonImmutable
    {
        return CarbonImmutable::instance($from)->addSeconds($this->deadlineSeconds());
    }

    public function isDeadlinePassed(CarbonInterface $now, CarbonInterface $deadline): bool
    {
        return $now->greaterThanOrEqualTo($deadline);
    }

    private function parseBoundedInt(mixed $value, int $min, int $max, string $key): int
    {
        if (is_bool($value) || is_array($value) || is_object($value)) {
            throw new InvalidArgumentException("Konfigurasi {$key} harus berupa bilangan bulat antara {$min} sampai {$max}.");
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        if ($parsed === false || $parsed < $min || $parsed > $max) {
            throw new InvalidArgumentException("Konfigurasi {$key} harus berupa bilangan bulat antara {$min} sampai {$max}.");
        }

        return $parsed;
    }
}
