<?php

namespace App\Support;

/**
 * Starter messages (connected template library T6): ready-written templates for events the Dot platforms send
 * (config/notify_events.php). Each one belongs to one catalogued event and uses only that event's data keys, so every
 * slot is filled when a rule sends it. Choosing a starter fills the template form; nothing is saved until the person saves.
 */
final class StarterMessages
{
    /** The InfoDot processes these messages serve (connected template library standard). */
    public const PROCESSES = ['approving-and-recording-leave', 'hiring-and-onboarding-an-employee', 'automating-a-repeated-task'];

    /**
     * @return array<string, array{name: string, platform: string, event: string, subject: string, body: string}>
     */
    public static function all(): array
    {
        return [
            'task-reminder' => [
                'name' => 'Friendly task reminder',
                'platform' => 'tasks', 'event' => 'task.due_soon',
                'subject' => 'Reminder: {{ task_title }} is due {{ due_date }}',
                'body' => "Hi,\n\nA quick reminder that {{ task_title }} on {{ board_name }} is due {{ due_date }}.\n\nIf something is in the way, say so on the task and we will sort it out together.\n\nOpen the task: {{ url }}",
            ],
            'task-escalated' => [
                'name' => 'Overdue task, escalated to you',
                'platform' => 'tasks', 'event' => 'task.escalated',
                'subject' => 'Needs your attention: {{ task_title }}',
                'body' => "{{ task_title }} on {{ board_name }} is overdue and has been escalated to you.\n\nIt was with: {{ owner_name }}\n\nPlease decide the next step today: reassign it, move the date, or close it.\n\nOpen the task: {{ url }}",
            ],
            'task-welcome' => [
                'name' => 'New task, with the date up front',
                'platform' => 'tasks', 'event' => 'task.assigned',
                'subject' => '{{ task_title }}, due {{ due_date }}',
                'body' => "{{ assigned_by }} has given you a task on {{ board_name }}.\n\nTask: {{ task_title }}\nDue: {{ due_date }}\n\nEverything you need is on the task: {{ url }}",
            ],
            'process-step-assigned' => [
                'name' => 'Your step in a business process',
                'platform' => 'infodot', 'event' => 'process.step_assigned',
                'subject' => 'Your step: {{ step_title }}',
                'body' => "{{ assigned_by }} needs you for a step in {{ process_name }} ({{ run_label }}).\n\nStep: {{ step_title }}\nDue: {{ due_date }}\n\nThe step and what it needs are here: {{ url }}",
            ],
            'process-step-overdue' => [
                'name' => 'Process step overdue',
                'platform' => 'infodot', 'event' => 'process.step_overdue',
                'subject' => 'Overdue: {{ step_title }} in {{ process_name }}',
                'body' => "The step {{ step_title }} in {{ process_name }} ({{ run_label }}) was due {{ due_date }} and is not done yet.\n\nWith: {{ assignee_name }}\n\nThe rest of the process waits on it. Open the step: {{ url }}",
            ],
            'leave-to-approve' => [
                'name' => 'Leave request to approve',
                'platform' => 'hr', 'event' => 'leave.requested',
                'subject' => '{{ employee_name }} asks for {{ days }} days of {{ leave_type }}',
                'body' => "{{ employee_name }} has asked for {{ leave_type }}.\n\nFrom: {{ start_date }}\nTo: {{ end_date }}\nDays: {{ days }}\n\nPlease approve or decline it soon, so they can plan: {{ url }}",
            ],
            'leave-decided' => [
                'name' => 'Leave decision',
                'platform' => 'hr', 'event' => 'leave.decided',
                'subject' => 'Your {{ leave_type }}: {{ decision }}',
                'body' => "Your {{ leave_type }} from {{ start_date }} to {{ end_date }} has been {{ decision }} by {{ decided_by }}.\n\nThe details are here: {{ url }}",
            ],
            'application-received' => [
                'name' => 'New job application',
                'platform' => 'hr', 'event' => 'application.received',
                'subject' => 'New application for {{ role_title }}',
                'body' => "A new application has come in for {{ role_title }} (reference {{ reference }}).\n\nApplicants hear back sooner when someone reads it this week: {{ url }}",
            ],
            'application-update' => [
                'name' => 'Update for an applicant',
                'platform' => 'hr', 'event' => 'application.updated',
                'subject' => 'Your application for {{ role_title }}',
                'body' => "Thank you for applying for {{ role_title }} at {{ business_name }}.\n\n{{ update }}\n\nYou can see where your application stands here: {{ url }}",
            ],
            'auction-ending' => [
                'name' => 'Auction ending soon',
                'platform' => 'auction', 'event' => 'auction.ending_soon',
                'subject' => 'Ends {{ ends_at }}: {{ auction_title }}',
                'body' => "{{ auction_title }} ends {{ ends_at }}.\n\nThe price now: {{ currency }} {{ current_price }}\n\nTake a last look before it closes: {{ url }}",
            ],
            'auction-won' => [
                'name' => 'You won the auction',
                'platform' => 'auction', 'event' => 'auction.won',
                'subject' => 'You won {{ auction_title }}',
                'body' => "Congratulations: you won {{ auction_title }} for {{ currency }} {{ final_price }}.\n\nThe next steps, payment and collection, are here: {{ url }}",
            ],
            'ride-accepted' => [
                'name' => 'Your driver is on the way',
                'platform' => 'ehail', 'event' => 'ride.accepted',
                'subject' => '{{ driver_name }} is on the way',
                'body' => "{{ driver_name }} has accepted your ride and is on the way.\n\nVehicle: {{ vehicle }}\n\nFollow the ride: {{ url }}",
            ],
        ];
    }

    /** @return array{name: string, platform: string, event: string, subject: string, body: string}|null */
    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** @return list<string> the {{ slot }} names a text uses */
    public static function slots(string $text): array
    {
        preg_match_all('/\{\{\s*([a-z0-9_]+)\s*\}\}/', $text, $m);

        return array_values(array_unique($m[1]));
    }
}
