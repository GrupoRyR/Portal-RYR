<?php

namespace App\Delegations;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * An instant stored as its UTC wall clock time, to the second
 * (docs/contrato-suplencias.md §5.3: «el portal guarda en UTC»), and read
 * back as the same instant in the app time zone. The rest of the portal
 * keeps Bogotá's wall clock time; delegations do not.
 *
 * Only date objects are accepted: a bare string has no zone to trust.
 *
 * @implements CastsAttributes<CarbonImmutable, DateTimeInterface>
 */
final class UtcDateTime implements CastsAttributes
{
    public const FORMAT = 'Y-m-d H:i:s';

    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->setTimezone(config('app.timezone'));
    }

    /**
     * @return array<string, string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value !== null && ! $value instanceof DateTimeInterface) {
            throw new InvalidArgumentException("The {$key} of a delegation must be a date object.");
        }

        return [$key => $value === null ? null : self::toStorage($value)];
    }

    /**
     * The stored form of an instant, also for comparing in queries.
     */
    public static function toStorage(DateTimeInterface $instant): string
    {
        return CarbonImmutable::instance($instant)->utc()->format(self::FORMAT);
    }
}
