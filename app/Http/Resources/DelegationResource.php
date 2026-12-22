<?php

namespace App\Http\Resources;

use App\Models\Delegation;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A delegation as the apps read it (docs/contrato-suplencias.md §5.1, §5.2):
 * exactly these fields, no reason for the absence. Instants go in Bogotá
 * time with their offset (`2026-12-20T00:00:00-05:00`), as the contract says,
 * whatever the stored UTC value.
 *
 * @mixin Delegation
 */
class DelegationResource extends JsonResource
{
    /** The contract fixes Bogotá time (§5.3), not the app setting. */
    public const TIME_ZONE = 'America/Bogota';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'principal' => $this->principal()->toArray(),
            'substitute' => $this->substitute()->toArray(),
            'starts_at' => self::time($this->starts_at),
            'ends_at' => self::time($this->ends_at),
            'status' => $this->status,
            'created_by' => $this->createdBy()->toArray(),
            'created_at' => self::time($this->created_at),
            'revoked_by' => $this->revokedBy()?->toArray(),
            'revoked_at' => $this->revoked_at === null ? null : self::time($this->revoked_at),
            'revoked_via' => $this->revoked_via,
            'seq' => $this->seq,
        ];
    }

    private static function time(DateTimeInterface $instant): string
    {
        return (clone $instant)->setTimezone(new DateTimeZone(self::TIME_ZONE))->format(DATE_ATOM);
    }
}
