<?php

namespace App\Console\Commands;

use App\Models\PersonalCalendarTask;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class SendPersonalCalendarReminders extends Command
{
    protected $signature = 'personal-calendar:remind';

    protected $description = 'Deliver in-app reminders to Admin users with personal calendar tasks';

    public function handle(): int
    {
        $now = now();
        $day = $now->toImmutable()->setTimezone(PersonalCalendarTask::TIMEZONE);
        $today = $day->toDateString();
        $tomorrow = $day->addDay()->toDateString();
        $yesterday = $day->subDay()->toDateString();

        $counts = PersonalCalendarTask::query()
            ->whereNull('completed_at')
            ->where('due_on', '<=', $tomorrow)
            ->select('user_id')
            ->selectRaw('SUM(CASE WHEN due_on = ? THEN 1 ELSE 0 END) AS due_today', [$today])
            ->selectRaw('SUM(CASE WHEN due_on = ? THEN 1 ELSE 0 END) AS due_tomorrow', [$tomorrow])
            ->selectRaw('SUM(CASE WHEN due_on < ? THEN 1 ELSE 0 END) AS overdue', [$today])
            ->selectRaw('SUM(CASE WHEN due_on = ? THEN 1 ELSE 0 END) AS newly_overdue', [$yesterday])
            ->groupBy('user_id');

        User::query()->joinSub($counts, 'calendar_counts', 'calendar_counts.user_id', '=', 'users.id')
            ->where('users.is_active', true)
            ->whereIn('users.role', [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN])
            ->select('users.id', 'calendar_counts.due_today', 'calendar_counts.due_tomorrow', 'calendar_counts.overdue', 'calendar_counts.newly_overdue')
            ->chunkById(200, function ($users) use ($now, $today, $tomorrow) {
                $notifications = [];
                foreach ($users as $user) {
                    $messages = [
                        'upcoming' => ['Tasks due tomorrow', "{$user->due_tomorrow} due tomorrow.", $user->due_tomorrow],
                        'today' => ["Today's tasks", "{$user->due_today} due today · {$user->overdue} overdue.", $user->due_today + $user->overdue],
                        'overdue' => ['Tasks now overdue', "{$user->newly_overdue} unfinished from yesterday.", $user->newly_overdue],
                    ];
                    foreach ($messages as $kind => [$title, $body, $count]) {
                        if ($count > 0) {
                            $link = $kind === 'upcoming' ? "/admin/my-task-calendar?day={$tomorrow}" : '/admin/my-task-calendar';
                            $notifications[] = [
                                // The primary key prevents duplicates even when workers overlap.
                                'id' => Uuid::uuid5(Uuid::NAMESPACE_URL, "luvep:personal-calendar:{$user->id}:{$today}:{$kind}")->toString(),
                                'type' => 'personal_calendar.'.$kind,
                                'notifiable_type' => $user->getMorphClass(),
                                'notifiable_id' => $user->id,
                                'data' => json_encode(['title' => $title, 'body' => $body, 'link' => $link], JSON_THROW_ON_ERROR),
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }
                }
                if ($notifications !== []) {
                    DB::table('notifications')->insertOrIgnore($notifications);
                }
            }, 'users.id', 'id');

        return self::SUCCESS;
    }
}
