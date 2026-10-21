<?php

declare(strict_types=1);

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use App\Services\Tree\TreeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PersonalPartnersController extends Controller
{
    public function __construct(
        private readonly TreeService $treeService,
    ) {}

    public function index(
        Request $request,
    ): JsonResponse {
        $validated =
            $request->validate([
                'page' => [
                    'nullable',
                    'integer',
                    'min:1',
                ],

                'per_page' => [
                    'nullable',
                    'integer',
                    'min:1',
                    'max:100',
                ],

                'q' => [
                    'nullable',
                    'string',
                    'max:100',
                ],
            ]);

        return response()->json(
            $this->treeService
                ->getPersonalPartners(
                    userId: $request
                        ->user()
                        ->id,

                    page: (int) (
                        $validated[
                            'page'
                        ] ?? 1
                    ),

                    perPage: (int) (
                        $validated[
                            'per_page'
                        ] ?? 10
                    ),

                    query: $validated[
                            'q'
                        ] ?? '',
                ),
        );
    }
}
