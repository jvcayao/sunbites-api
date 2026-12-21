<?php

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kitchen\StoreAnnouncementRequest;
use App\Models\Announcement;
use App\Models\ParentUser;
use App\Models\User;
use App\Notifications\AnnouncementNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnnouncementController extends Controller
{
    public function index(): JsonResponse
    {
        $announcements = Announcement::with('sender')
            ->latest()
            ->paginate(15);

        $readCounts = DB::table('notifications')
            ->selectRaw("json_extract(data, '$.announcement_id') AS announcement_id, COUNT(*) AS total")
            ->whereIn(DB::raw("json_extract(data, '$.announcement_id')"), $announcements->getCollection()->pluck('id')->all())
            ->whereNotNull('read_at')
            ->groupBy('announcement_id')
            ->pluck('total', 'announcement_id');

        $items = $announcements->getCollection()->map(fn (Announcement $announcement) => [
            'id' => $announcement->id,
            'title' => $announcement->title,
            'message_preview' => mb_substr($announcement->message, 0, 100),
            'sender_name' => $announcement->sender->full_name,
            'recipient_type' => $announcement->recipient_type,
            'recipient_count' => $announcement->recipient_count,
            'read_count' => (int) ($readCounts[$announcement->id] ?? 0),
            'created_at' => $announcement->created_at,
        ]);

        return response()->json([
            'data' => $items,
            'meta' => $this->paginationMeta($announcements),
        ]);
    }

    public function store(StoreAnnouncementRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $branch = app('active_branch');

        $announcement = DB::transaction(function () use ($validated, $request, $branch) {
            $announcement = Announcement::create([
                'title' => $validated['title'] ?? null,
                'message' => $validated['message'],
                'sender_id' => $request->user()->id,
                'branch_id' => $branch->id,
                'recipient_type' => $validated['recipient_type'],
                'recipient_count' => 0,
            ]);

            $recipientIds = $validated['recipient_ids'];

            if ($validated['recipient_type'] === 'parents') {
                $recipients = ParentUser::whereHas('students', function ($q) use ($branch) {
                    $q->where('branch_id', $branch->id)->whereNull('deleted_at');
                })->whereIn('id', $recipientIds)->get();
            } else {
                $recipients = User::whereHas('branches', function ($q) use ($branch) {
                    $q->where('branches.id', $branch->id);
                })->where('id', '!=', $request->user()->id)
                    ->whereIn('id', $recipientIds)
                    ->get();
            }

            foreach ($recipients as $recipient) {
                $recipient->notify(new AnnouncementNotification($announcement));
            }

            $announcement->update(['recipient_count' => $recipients->count()]);

            return $announcement;
        });

        return response()->json(['id' => $announcement->id], 201);
    }

    public function show(Request $request, Announcement $announcement): JsonResponse
    {
        abort_if($announcement->branch_id !== app('active_branch')->id, 404);

        $announcement->load('sender');

        $perPage = min(max($request->integer('per_page', 25), 1), 100);

        $notifications = DB::table('notifications')
            ->whereRaw("JSON_EXTRACT(data, '$.announcement_id') = ?", [$announcement->id])
            ->paginate($perPage);

        $model = $announcement->recipient_type === 'parents' ? ParentUser::class : User::class;
        $notifiables = $model::whereIn('id', $notifications->getCollection()->pluck('notifiable_id'))->get()->keyBy('id');

        $recipients = $notifications->getCollection()->map(function ($n) use ($notifiables) {
            $notifiable = $notifiables->get($n->notifiable_id);

            return [
                'id' => $n->id,
                'name' => $notifiable?->full_name ?? 'Unknown',
                'read_at' => $n->read_at,
            ];
        });

        return response()->json([
            'data' => [
                'id' => $announcement->id,
                'title' => $announcement->title,
                'message' => $announcement->message,
                'sender_name' => $announcement->sender->full_name,
                'recipient_type' => $announcement->recipient_type,
                'recipient_count' => $announcement->recipient_count,
                'created_at' => $announcement->created_at,
                'recipients' => [
                    'data' => $recipients,
                    'meta' => $this->paginationMeta($notifications),
                ],
            ],
        ]);
    }
}
