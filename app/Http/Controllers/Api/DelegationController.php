<?php

namespace App\Http\Controllers\Api;

use App\Delegations\DelegationSequence;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DelegationActiveRequest;
use App\Http\Requests\Api\DelegationChangesRequest;
use App\Http\Resources\DelegationResource;
use App\Models\Delegation;
use Illuminate\Http\JsonResponse;

/**
 * The two reads of the delegations (docs/contrato-suplencias.md, ability
 * `delegations:read`). Both only read: repeating them is always safe, and
 * neither writes an audit entry (they show in the «Último uso» of the
 * integration, like the work items).
 */
class DelegationController extends Controller
{
    /** Error code of a cursor older than a purge (§7.5). */
    public const CURSOR_EXPIRED = 'cursor_expired';

    /**
     * `GET /api/v1/delegations/active` (§6): the delegations in force at
     * `at` for one account in one role, in `seq` order. None is an empty
     * list, never 404. Only direct delegations: chains are never followed.
     */
    public function active(DelegationActiveRequest $request): JsonResponse
    {
        $items = Delegation::query()
            ->inForce($request->account(), $request->role(), $request->moment())
            ->orderBy('seq')
            ->get();

        return response()->json(['items' => DelegationResource::collection($items)->resolve($request)]);
    }

    /**
     * `GET /api/v1/delegations/changes` (§7): the rows whose `seq` is
     * greater than `after`, in `seq` order, each in its current state.
     * Writes commit in `seq` order (App\Delegations\DelegationSequence), so
     * a page never skips a row a later page would need.
     *
     * `after=0` is the full reload and always works; any other cursor
     * older than a purge answers 410 (§7.5). The portal does not purge in
     * 0.1.x.
     */
    public function changes(DelegationChangesRequest $request): JsonResponse
    {
        $after = $request->cursor();
        $limit = $request->pageSize();

        if ($after > 0 && $after < DelegationSequence::purgedThrough()) {
            return response()->json([
                'message' => 'The cursor is older than a purge. Delete the copy and reload from after=0.',
                'code' => self::CURSOR_EXPIRED,
            ], 410);
        }

        $rows = Delegation::query()
            ->where('seq', '>', $after)
            ->orderBy('seq')
            ->limit($limit + 1)
            ->get();

        $page = $rows->take($limit);

        return response()->json([
            'items' => DelegationResource::collection($page)->resolve($request),
            'next_cursor' => $page->last()?->seq ?? $after,
            'has_more' => $rows->count() > $limit,
        ]);
    }
}
