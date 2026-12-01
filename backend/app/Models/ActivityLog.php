<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ActivityLog extends Model
{
    use HasFactory;

    const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'action',
        'description',
        'ip_address',
        'user_agent',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    /**
     * Record a human-readable user interaction event with Title and Description.
     * Never exposes internal API endpoints or system configuration details.
     *
     * @param array<string, mixed> $metadata
     */
    public static function record(
        User|int|null $actor,
        string $action,
        string $title,
        string $description,
        ?Request $request = null,
        array $metadata = []
    ): void {
        try {
            $userId = $actor instanceof User ? $actor->id : $actor;
            self::create([
                'user_id' => $userId,
                'action' => $action,
                'description' => $description,
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent(),
                'metadata' => array_merge($metadata, ['title' => $title]),
            ]);
        } catch (\Throwable $e) {
            Log::warning('ActivityLog::record skipped: ' . $e->getMessage());
        }
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
