<?php

namespace App\Services;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ActivityLogPresenter
{
    /**
     * Exclude internal system configuration queries, read-only polling, and raw health/telemetry
     * API connections from Secretary & Dean Activity Logs while preserving real user events.
     */
    public static function applyCleanVisibilityScope(Builder $query): Builder
    {
        return $query
            ->where('action', 'not like', 'GET %')
            ->where('action', 'not like', 'HEAD %')
            ->where('action', 'not like', 'OPTIONS %')
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%system-settings%'])
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%settings%'])
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%/progress%'])
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%unread-count%'])
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%activity-logs%'])
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%security-logs%'])
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%integrity-events%'])
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%/violation%'])
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%/health%'])
            ->whereRaw('LOWER(action) NOT LIKE ?', ['%smtp%']);
    }

    /**
     * Convert an ActivityLog row into a clean user-facing payload with Title and Description,
     * never exposing raw API paths or internal configuration details.
     *
     * @return array<string, mixed>
     */
    public static function present(ActivityLog $log): array
    {
        $metadata = is_array($log->metadata) ? $log->metadata : [];
        $explicitTitle = isset($metadata['title']) && is_string($metadata['title']) ? trim($metadata['title']) : '';

        $rawAction = trim((string) $log->action);
        $rawDescription = trim((string) ($log->description ?? ''));

        $title = $explicitTitle !== '' ? $explicitTitle : self::resolveTitle($rawAction);
        $description = self::resolveDescription($rawAction, $rawDescription, $title);

        return [
            'id' => $log->id,
            'user_id' => $log->user_id,
            'action' => $title,
            'title' => $title,
            'description' => $description,
            'ip_address' => $log->ip_address,
            'created_at' => $log->created_at?->toIso8601String() ?? $log->created_at,
            'user' => $log->user ? [
                'id' => $log->user->id,
                'name' => $log->user->name,
                'role' => $log->user->role,
                'department' => $log->user->department,
            ] : null,
        ];
    }

    public static function resolveTitle(string $action): string
    {
        $key = strtolower(trim($action));

        $knownTitles = [
            'login' => 'Signed In to Portal',
            'logout' => 'Signed Out of Portal',
            'password_reset_completed' => 'Password Reset Completed',
            'update_profile' => 'Account Profile Updated',
            'create_quiz' => 'Quiz Created',
            'generate_quiz' => 'AI Quiz Questions Generated',
            'update_quiz' => 'Quiz Updated',
            'publish_quiz' => 'Quiz Published',
            'unpublish_quiz' => 'Quiz Unpublished',
            'duplicate_quiz' => 'Quiz Duplicated',
            'delete_quiz' => 'Quiz Moved to Deleted',
            'restore_quiz' => 'Quiz Restored from Deleted',
            'force_delete_quiz' => 'Quiz Permanently Deleted',
            'submit_quiz' => 'Quiz Attempt Submitted',
            'create_user' => 'User Account Created',
            'update_user' => 'User Account Updated',
            'update_user_status' => 'Account Status Updated',
            'create_section' => 'Class Section Created',
            'update_section' => 'Class Section Updated',
            'delete_section' => 'Class Section Removed',
            'create_subject' => 'Curriculum Subject Added',
            'delete_subject' => 'Curriculum Subject Removed',
            'create_announcement' => 'Announcement Posted',
            'update_announcement' => 'Announcement Updated',
            'delete_announcement' => 'Announcement Removed',
            'resolve_security_log' => 'Security Alert Resolved',
            'resolve_all_security_logs' => 'Security Alerts Batch-Resolved',
        ];

        if (isset($knownTitles[$key])) {
            return $knownTitles[$key];
        }

        // Convert legacy raw API-connection entries (e.g. "POST api/users") cleanly
        if (preg_match('/^(POST|PUT|PATCH|DELETE)\s+\S+$/i', $action)) {
            return self::mapLegacyApiActionToTitle($key);
        }

        // Fallback: Title Case any readable action string without exposing snake_case
        return Str::title(str_replace(['_', '-'], ' ', $action));
    }

    private static function mapLegacyApiActionToTitle(string $lowerAction): string
    {
        return match (true) {
            str_contains($lowerAction, 'login') => 'Signed In to Portal',
            str_contains($lowerAction, 'logout') => 'Signed Out of Portal',
            str_contains($lowerAction, 'profile') => 'Account Profile Updated',
            str_contains($lowerAction, 'restore') => 'Quiz Restored from Deleted',
            str_contains($lowerAction, 'duplicate') => 'Quiz Duplicated',
            str_contains($lowerAction, 'publish') => 'Quiz Publication Updated',
            str_contains($lowerAction, 'submit') => 'Quiz Attempt Submitted',
            str_contains($lowerAction, 'generate') => 'Quiz Questions Generated',
            str_contains($lowerAction, 'quizzes') && str_starts_with($lowerAction, 'delete') => 'Quiz Moved to Deleted',
            str_contains($lowerAction, 'quizzes') && str_starts_with($lowerAction, 'post') => 'Quiz Created',
            str_contains($lowerAction, 'quizzes') => 'Quiz Updated',
            str_contains($lowerAction, 'sections') && str_starts_with($lowerAction, 'post') => 'Class Section Created',
            str_contains($lowerAction, 'sections') && str_starts_with($lowerAction, 'delete') => 'Class Section Removed',
            str_contains($lowerAction, 'sections') => 'Class Section Updated',
            str_contains($lowerAction, 'subjects') && str_starts_with($lowerAction, 'post') => 'Curriculum Subject Added',
            str_contains($lowerAction, 'subjects') && str_starts_with($lowerAction, 'delete') => 'Curriculum Subject Removed',
            str_contains($lowerAction, 'announcements') && str_starts_with($lowerAction, 'post') => 'Announcement Posted',
            str_contains($lowerAction, 'announcements') && str_starts_with($lowerAction, 'delete') => 'Announcement Removed',
            str_contains($lowerAction, 'announcements') => 'Announcement Updated',
            str_contains($lowerAction, 'users') && str_contains($lowerAction, 'status') => 'Account Status Updated',
            str_contains($lowerAction, 'users') && str_starts_with($lowerAction, 'post') => 'User Account Created',
            str_contains($lowerAction, 'users') => 'User Account Updated',
            str_contains($lowerAction, 'resolve') => 'Security Alert Resolved',
            str_contains($lowerAction, 'notifications') => 'Notifications Marked Read',
            default => 'Portal Interaction',
        };
    }

    private static function resolveDescription(string $rawAction, string $rawDescription, string $title): string
    {
        $hasRawApiLeak = $rawDescription !== '' && (
            preg_match('/\b(GET|POST|PUT|PATCH|DELETE)\s+(?:on\s+)?\/?api\//i', $rawDescription) === 1
            || preg_match('/^Executed\s+(GET|POST|PUT|PATCH|DELETE)\s+on\s+/i', $rawDescription) === 1
        );

        // Sanitize any raw API URLs if present in old descriptions
        if ($rawDescription !== '' && ! $hasRawApiLeak) {
            return str_replace(' — ', ': ', $rawDescription);
        }

        if (preg_match('/^(POST|PUT|PATCH|DELETE)\s+(\S+)$/i', $rawAction, $m)) {
            $method = strtoupper($m[1]);
            $verb = match ($method) {
                'POST' => 'Submitted or created',
                'PUT', 'PATCH' => 'Updated',
                'DELETE' => 'Removed',
                default => 'Performed',
            };
            return "{$title}: {$verb} a record through the portal interface.";
        }

        return "{$title} recorded by user interaction.";
    }
}
