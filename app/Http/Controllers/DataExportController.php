<?php

namespace App\Http\Controllers;

use App\Models\NotifyLog;
use App\Models\NotifyPreference;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * EA-3 (D-04, POPIA s23): a signed-in person downloads what Dot.Notify holds about them, as JSON: their profile,
 * their companies and roles, their preferences, their in-app notifications, and the delivery log of messages
 * addressed to them in the companies they belong to. Nothing about anyone else.
 */
class DataExportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $teamIds = $user->allTeams()->pluck('id');

        $export = [
            'exported_at' => now()->toIso8601String(),
            'profile' => ['name' => $user->name, 'email' => $user->email, 'created_at' => $user->created_at?->toIso8601String()],
            'companies' => $user->allTeams()->map(fn ($team) => [
                'name' => $team->name,
                'role' => $user->ownsTeam($team) ? 'owner' : data_get($user->teamRole($team), 'key'),
            ])->values(),
            'preferences' => NotifyPreference::where('user_id', $user->id)->get(['notification_type', 'channel_type', 'event', 'enabled']),
            'in_app_notifications' => DB::table('notifications')
                ->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)
                ->orderByDesc('created_at')->limit(5000)
                ->get(['data', 'read_at', 'created_at'])
                ->map(fn ($row) => ['data' => json_decode((string) $row->data, true), 'read_at' => $row->read_at, 'created_at' => $row->created_at]),
            'messages_addressed_to_you' => NotifyLog::withoutGlobalScopes()
                ->whereIn('team_id', $teamIds)
                ->whereRaw('lower(recipient) = ?', [mb_strtolower($user->email)])
                ->orderByDesc('id')->limit(5000)
                ->get()
                ->map(fn (NotifyLog $log) => [
                    'subject' => $log->subject, 'message' => $log->body_preview, 'status' => $log->status,
                    'event' => $log->event, 'created_at' => $log->created_at?->toIso8601String(), 'sent_at' => $log->sent_at?->toIso8601String(),
                ]),
        ];

        return response()->json($export, 200, [
            'Content-Disposition' => 'attachment; filename="dot-notify-my-data.json"',
            'Cache-Control' => 'no-store',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
