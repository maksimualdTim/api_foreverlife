<?php

declare(strict_types=1);

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use App\Services\Tree\LinearTreeService;
use App\Services\Tree\PlacementService;
use App\Services\Tree\TreeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TreeController extends Controller
{
    public function available(Request $request, PlacementService $placement): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'], 'page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $page = $placement->available($request->user(), $data['q'] ?? '', (int) ($data['per_page'] ?? 30));

        return response()->json(['items' => collect($page->items())->map(fn ($user): array => ['publicId' => $user->public_id, 'firstName' => $user->first_name, 'lastName' => $user->last_name]), 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
    }

    public function place(Request $request, PlacementService $placement): JsonResponse
    {
        $data = $request->validate(['partner_public_id' => ['required', 'string', 'max:8'], 'parent_public_id' => ['required', 'string', 'max:8'], 'side' => ['required', 'in:left,right']]);
        $partner = $placement->place($request->user(), $data['partner_public_id'], $data['parent_public_id'], $data['side']);

        return response()->json(['tree' => $this->treeService->getTree($request->user()->id, $partner->public_id, 1)]);
    }

    /** The linear (sponsorship) tree from the viewer or one of their downline, a few levels at a time, with pool bonus progress. */
    public function linear(Request $request, LinearTreeService $linear): JsonResponse
    {
        $data = $request->validate(['public_id' => ['nullable', 'string', 'max:8'], 'depth' => ['nullable', 'integer', 'min:1', 'max:'.LinearTreeService::MAX_DEPTH]]);

        return response()->json($linear->getTree($request->user(), $data['public_id'] ?? null, (int) ($data['depth'] ?? LinearTreeService::DEFAULT_DEPTH)));
    }

    public function __construct(
        private readonly TreeService $treeService,
    ) {}

    public function subtree(
        Request $request,
    ): JsonResponse {
        $validated =
            $request->validate([
                'public_id' => [
                    'required',
                    'string',
                    'max:8',
                ],

                'depth' => [
                    'nullable',
                    'integer',
                    'min:0',
                    'max:5',
                ],
            ]);

        return response()->json([
            'tree' => $this->treeService
                ->getTree(
                    currentUserId: $request
                        ->user()
                        ->id,

                    publicId: $validated[
                            'public_id'
                        ],

                    depth: (int) (
                        $validated[
                            'depth'
                        ] ?? 2
                    ),
                ),
        ]);
    }

    public function search(
        Request $request,
    ): JsonResponse {
        $validated =
            $request->validate([
                'q' => [
                    'required',
                    'string',
                    'max:100',
                ],

                'limit' => [
                    'nullable',
                    'integer',
                    'min:1',
                    'max:50',
                ],
            ]);

        return response()->json([
            'items' => $this->treeService
                ->search(
                    currentUserId: $request
                        ->user()
                        ->id,

                    query: $validated['q'],

                    limit: (int) (
                        $validated[
                            'limit'
                        ] ?? 10
                    ),
                ),
        ]);
    }
}
