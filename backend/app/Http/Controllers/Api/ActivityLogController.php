<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\ActivityLogPresenter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ActivityLog::with('user:id,name,role,department');

        // Never expose raw HTTP polling, API-connection dumps, or system configuration internals
        ActivityLogPresenter::applyCleanVisibilityScope($query);

        $department = $this->scopedDepartment($request);
        if ($department !== null) {
            $query->whereHas('user', fn ($q) => $q->where('department', $department));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->input('user_id'));
        }

        $searchTerm = trim((string) ($request->input('search') ?? $request->input('action') ?? ''));
        if ($searchTerm !== '') {
            $escaped = addcslashes($searchTerm, '%_\\');
            $query->where(function ($q) use ($escaped): void {
                $q->where('action', 'like', "%{$escaped}%")
                    ->orWhere('description', 'like', "%{$escaped}%")
                    ->orWhere('metadata', 'like', "%{$escaped}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$escaped}%"));
            });
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            try {
                $start = Carbon::parse((string) $request->input('start_date'))->startOfDay();
                $end = Carbon::parse((string) $request->input('end_date'))->endOfDay();
                $query->whereBetween('created_at', [$start, $end]);
            } catch (\Throwable) {
                // Ignore invalid date filter strings gracefully
            }
        }

        $perPage = max(10, min(50, (int) ($request->input('per_page', 30))));
        $paginated = $query->latest()->paginate($perPage);
        $paginated->setCollection(
            $paginated->getCollection()->map(fn (ActivityLog $log): array => ActivityLogPresenter::present($log))
        );

        return response()->json([
            'status' => 'success',
            'data' => $paginated,
        ]);
    }
}
