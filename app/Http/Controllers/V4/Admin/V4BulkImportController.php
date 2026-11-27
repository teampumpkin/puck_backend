<?php

namespace App\Http\Controllers\V4\Admin;

use App\Http\Controllers\Controller;
use App\Services\BulkImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class V4BulkImportController extends Controller
{
    /** CSV import, one chunk of rows per request. Admin-gated by the route group's `admin` middleware. */
    public function import(Request $request, string $type, BulkImportService $service): JsonResponse
    {
        $request->validate([
            'rows' => 'required|array|min:1|max:25',
            'rows.*' => 'array',
            'dry_run' => 'required|boolean',
        ]);

        // Contact lookups take no row lock, so two overlapping chunks (a retry after a gateway
        // timeout) could both create the same player. One chunk per type at a time.
        $lock = Cache::lock("bulk-import:{$type}", 900);
        if (!$lock->get()) {
            return response()->json([
                'success' => false,
                'message' => "Another import of {$type} is still running. Wait a minute and try again.",
            ], 409);
        }

        try {
            return response()->json([
                'success' => true,
                'results' => $service->run($type, $request->input('rows'), $request->boolean('dry_run')),
            ]);
        } finally {
            $lock->release();
        }
    }
}
