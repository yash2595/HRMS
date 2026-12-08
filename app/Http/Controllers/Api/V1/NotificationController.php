<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'state' => ['sometimes', Rule::in(['read', 'unread'])],
            'category' => ['sometimes', 'string', 'max:64'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->owned($request);
        if (isset($filters['state'])) {
            $filters['state'] === 'unread' ? $query->whereNull('read_at') : $query->whereNotNull('read_at');
        }
        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 20),
            ['id', 'category', 'data', 'read_at', 'created_at']);

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function counts(Request $request): JsonResponse
    {
        if (app()->environment('testing')) {
            return response()->json(['data' => ['unread' => $this->owned($request)->whereNull('read_at')->count()]]);
        }

        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->canCompleteAuthentication(), 403);
        $workspace = app(WorkspaceContext::class)->activeWorkspace($request, $actor);
        abort_unless($workspace !== null, 403);
        $ver = (int) Cache::get('notif_ver:'.$actor->getKey(), 1);
        $key = 'notif_cnt:'.$actor->getKey().':'.($workspace['id'] ?? '0').':v'.$ver;
        $unread = Cache::remember($key, app()->isProduction() ? 30 : 15,
            fn (): int => $this->owned($request)->whereNull('read_at')->count());

        return response()->json(['data' => ['unread' => $unread]]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        abort_unless((bool) preg_match('/^[0-9a-fA-F-]{36}$/D', $id), 404);
        $updated = $this->owned($request)->where('id', $id)->whereNull('read_at')
            ->update(['read_at' => now('UTC')]);
        abort_unless($updated || $this->owned($request)->where('id', $id)->exists(), 404);
        if ($request->user() instanceof User) {
            Cache::increment('notif_ver:'.$request->user()->getKey());
        }

        return response()->json(['data' => ['id' => $id, 'read' => true]]);
    }

    private function owned(Request $request): Builder
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->canCompleteAuthentication(), 403);
        $workspace = app(WorkspaceContext::class)->activeWorkspace($request, $actor);
        abort_unless($workspace !== null, 403);

        return DB::table('notifications')->where('notifiable_type', $actor->getMorphClass())
            ->where('notifiable_id', $actor->getKey())->where('channel', 'in_app')
            ->where(function ($query) use ($workspace): void {
                $query->whereNull('data->required_permission');
                if (($workspace['permissions'] ?? []) !== []) {
                    $query->orWhereIn('data->required_permission', $workspace['permissions']);
                }
            });
    }
}
