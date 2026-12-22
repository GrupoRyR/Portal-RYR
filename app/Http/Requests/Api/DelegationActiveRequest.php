<?php

namespace App\Http\Requests\Api;

use App\Delegations\Account;
use App\Models\Delegation;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query of `GET /api/v1/delegations/active` (docs/contrato-suplencias.md §6):
 * the account (`tenant_id`, `oid`), its role (`as`) and the optional moment
 * (`at`, ISO 8601 with a time zone, like `due_at` in the tasks contract
 * §3.2). Anything else answers 422 naming the parameter (§10).
 */
class DelegationActiveRequest extends FormRequest
{
    /** ISO 8601 date and time with a time zone, seconds optional. */
    private const DATE_TIME = '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(?:Z|[+-](\d{2}):(\d{2}))\z/';

    /**
     * The `delegations:read` ability is checked by the route middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tenant_id' => ['bail', 'required', 'string', 'uuid'],
            'oid' => ['bail', 'required', 'string', 'uuid'],
            'as' => ['bail', 'required', 'string', Rule::in([Delegation::AS_PRINCIPAL, Delegation::AS_SUBSTITUTE])],
            'at' => ['bail', 'nullable', $this->dateTimeWithZone(...)],
        ];
    }

    public function account(): Account
    {
        return new Account($this->validated('tenant_id'), $this->validated('oid'));
    }

    /**
     * @return Delegation::AS_PRINCIPAL|Delegation::AS_SUBSTITUTE
     */
    public function role(): string
    {
        return $this->validated('as');
    }

    /**
     * The moment asked about, now by default.
     */
    public function moment(): CarbonImmutable
    {
        $at = $this->validated('at');

        return $at === null ? CarbonImmutable::now() : CarbonImmutable::parse($at);
    }

    private function dateTimeWithZone(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isDateTimeWithZone($value)) {
            $fail("The {$attribute} field must be an ISO 8601 date and time with a time zone.");
        }
    }

    private static function isDateTimeWithZone(string $value): bool
    {
        if (preg_match(self::DATE_TIME, $value, $part) !== 1) {
            return false;
        }

        [, $year, $month, $day, $hour, $minute] = $part;
        $second = $part[6] ?? '';
        $offsetHours = $part[7] ?? '';
        $offsetMinutes = $part[8] ?? '';

        return checkdate((int) $month, (int) $day, (int) $year)
            && (int) $hour <= 23 && (int) $minute <= 59 && (int) ($second ?: 0) <= 59
            && (int) ($offsetHours ?: 0) <= 14 && (int) ($offsetMinutes ?: 0) <= 59;
    }
}
