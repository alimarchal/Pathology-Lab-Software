<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\NotificationRequest;
use App\Models\Platform\DatabaseNotification;
use App\Services\Lab\NotificationInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class NotificationController extends LabController
{
    public function __construct(private NotificationInbox $inbox) {}

    public function index(Request $request): Response|JsonResponse
    {
        $list = QueryBuilder::for(DatabaseNotification::query()->where('notifiable_id', $request->user()->getKey()))
            ->allowedFilters(
                AllowedFilter::callback('unread', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNull('read_at') : $q),
                AllowedFilter::callback('event', fn ($q, $v) => $q->whereRaw("data ->> 'event' = ?", [(string) $v])),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('created_at', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('created_at', '<', Carbon::parse($v)->addDay()->startOfDay())),
            )
            ->allowedSorts('created_at', 'read_at')->defaultSort('-created_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Notifications/Index', ['notifications' => $list, 'unread' => $this->inbox->unread($request->user())['unread'], 'filters' => $request->query('filter', [])]);
    }

    /** Cheap poll (every 20-30 s) for the bell badge; the stored notifications work without any websocket. */
    public function unread(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->inbox->unread($request->user()) + ['realtime' => (bool) config('lab.realtime')]]);
    }

    public function read(NotificationRequest $request): JsonResponse
    {
        $ids = $request->validated('ids');

        return response()->json(['data' => ['marked' => $ids === null ? $this->inbox->markAllRead($request->user()) : $this->inbox->markRead($request->user(), $ids)]]);
    }

    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->inbox->preferences($request->user())]);
    }

    public function savePreferences(NotificationRequest $request): JsonResponse
    {
        $this->inbox->savePreferences($request->user(), $request->validated('preferences') ?? []);

        return response()->json(['data' => $this->inbox->preferences($request->user())]);
    }
}
