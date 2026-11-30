<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
use App\Models\OpenSourceAlternative;
use App\Models\Page;

class AdminDraft extends Model
{
    protected $fillable = [
        'user_id',
        'resource',
        'record_id',
        'payload',
    ];

    protected $casts = [
        'payload' => 'array',
        'record_id' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Determine whether a create backup actually belongs to an existing saved
     * record. This also identifies legacy record_id=0 rows written by older
     * autosave versions while editing an existing post/page.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function payloadMatchesExistingRecord(string $resource, array $payload): bool
    {
        $slug = trim((string) ($payload['slug'] ?? ''));

        if ($slug === '') {
            return false;
        }

        return match ($resource) {
            'PageResource' => Page::query()->where('slug', $slug)->exists(),
            'OpenSourceAlternativeResource' => OpenSourceAlternative::query()->where('slug', $slug)->exists(),
            default => false,
        };
    }

    /**
     * Unfinished create-form draft for the current user + resource.
     * Expired or already-persisted backups are deliberately not offered.
     */
    public static function unfinishedCreateFor(string $resource, ?int $userId = null): ?self
    {
        if (! Schema::hasTable('admin_drafts')) {
            return null;
        }

        $userId = $userId ?? auth()->id();
        if (! $userId) {
            return null;
        }

        $draft = static::query()
            ->where('user_id', $userId)
            ->where('resource', $resource)
            ->where('record_id', 0)
            ->where('updated_at', '>=', now()->subDays(7))
            ->latest('updated_at')
            ->first();

        if ($draft && self::payloadMatchesExistingRecord($resource, is_array($draft->payload) ? $draft->payload : [])) {
            $draft->delete();

            return null;
        }

        return $draft;
    }

    public function summaryLabel(): string
    {
        $payload = $this->payload ?? [];
        $name = $payload['name'] ?? $payload['title'] ?? null;

        if (is_string($name) && trim($name) !== '') {
            return trim($name);
        }

        return 'Unfinished form';
    }
}
