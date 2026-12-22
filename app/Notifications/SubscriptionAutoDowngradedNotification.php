<?php

namespace App\Notifications;

use App\Models\ParentUser;
use App\Models\Student;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

class SubscriptionAutoDowngradedNotification extends Notification implements ShouldBroadcast, ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        public readonly ParentUser $parent,
        public readonly Student $student,
        public readonly string $schoolMonth,
        public readonly int $year,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'student_id' => $this->student->id,
            'student_name' => $this->student->full_name,
            'school_month' => $this->schoolMonth,
            'year' => $this->year,
            'note' => "Your child's subscription was changed to wallet-only because the ".ucfirst($this->schoolMonth)." {$this->year} payment was not marked paid.",
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }

    /** @return array<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("parents.{$this->parent->id}")];
    }

    public function broadcastAs(): string
    {
        return 'SubscriptionAutoDowngradedNotification';
    }
}
