<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Query of `GET /api/v1/delegations/changes` (docs/contrato-suplencias.md
 * §7.2): the cursor `after` (the last `next_cursor`, 0 for the first load)
 * and the page size `limit`, 1 to 500, 100 by default. Anything else answers
 * 422 naming the parameter (§10).
 */
class DelegationChangesRequest extends FormRequest
{
    public const DEFAULT_LIMIT = 100;

    public const MAX_LIMIT = 500;

    /** 0 or a positive integer that fits in a signed 64-bit `seq`. */
    private const CURSOR = '/\A\d{1,18}\z/';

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
            'after' => ['bail', 'required', 'string', 'regex:'.self::CURSOR],
            'limit' => ['bail', 'nullable', 'string', 'regex:/\A\d{1,3}\z/', 'integer', 'between:1,'.self::MAX_LIMIT],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'after.regex' => 'The after field must be 0 or the next_cursor of a previous answer.',
            'limit.regex' => 'The limit field must be an integer between 1 and '.self::MAX_LIMIT.'.',
            'limit.integer' => 'The limit field must be an integer between 1 and '.self::MAX_LIMIT.'.',
            'limit.between' => 'The limit field must be an integer between 1 and '.self::MAX_LIMIT.'.',
        ];
    }

    /**
     * Not named after(): FormRequest calls an after() method as a validation
     * hook.
     */
    public function cursor(): int
    {
        return (int) $this->validated('after');
    }

    public function pageSize(): int
    {
        $limit = $this->validated('limit');

        return $limit === null ? self::DEFAULT_LIMIT : (int) $limit;
    }
}
