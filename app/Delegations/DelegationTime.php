<?php

namespace App\Delegations;

use App\Models\Delegation;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * The dates of the delegation forms: a `datetime-local` field holds Bogotá's
 * wall clock time (docs/contrato-suplencias.md §5.3), the writer stores the
 * instant in UTC. Also the short Spanish date of the lists.
 */
final class DelegationTime
{
    /** What a `datetime-local` field sends, with or without seconds. */
    private const FORMATS = ['Y-m-d\TH:i', 'Y-m-d\TH:i:s'];

    /**
     * The instant of a form value in Bogotá, or null when it is not one.
     */
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || strlen($value) > 19) {
            return null;
        }

        foreach (self::FORMATS as $format) {
            try {
                $instant = CarbonImmutable::createFromFormat('!'.$format, $value, DelegationActions::TIMEZONE);
            } catch (Throwable) {
                continue;
            }

            // createFromFormat rolls «2026-02-31» over to March: refuse it.
            if ($instant instanceof CarbonImmutable && $instant->format($format) === $value) {
                return $instant;
            }
        }

        return null;
    }

    /**
     * The value of a `datetime-local` field: «2026-12-20T08:00».
     */
    public static function input(CarbonImmutable $instant): string
    {
        return $instant->setTimezone(DelegationActions::TIMEZONE)->format('Y-m-d\TH:i');
    }

    /**
     * «20 dic 2026, 08:00», in Bogotá.
     */
    public static function short(CarbonImmutable $instant): string
    {
        return str_replace('.', '', $instant->setTimezone(DelegationActions::TIMEZONE)->locale('es')->isoFormat('D MMM YYYY, HH:mm'));
    }

    /**
     * The state a person reads (§5.3: «vencida» is not a status of the
     * data, but the screen says it): `revoked`, `scheduled`, `in_force` or
     * `ended`.
     */
    public static function state(Delegation $delegation, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();

        return match (true) {
            $delegation->isRevoked() => 'revoked',
            $now->lt($delegation->starts_at) => 'scheduled',
            $now->lt($delegation->ends_at) => 'in_force',
            default => 'ended',
        };
    }

    /**
     * Label, icon and pill tone of each state: always icon + word.
     *
     * @return array{label: string, icon: string, tone: string}
     */
    public static function badge(string $state): array
    {
        return match ($state) {
            'revoked' => ['label' => 'Revocada', 'icon' => 'warning', 'tone' => 'warn'],
            'scheduled' => ['label' => 'Programada', 'icon' => 'calendar', 'tone' => ''],
            'in_force' => ['label' => 'Vigente', 'icon' => 'check', 'tone' => 'good'],
            default => ['label' => 'Vencida', 'icon' => 'lock', 'tone' => ''],
        };
    }
}
