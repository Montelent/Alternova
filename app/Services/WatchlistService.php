<?php

namespace App\Services;

use App\Mail\HealthDropAlertMail;
use App\Models\OpenSourceAlternative;
use App\Models\User;
use App\Models\WatchedAlternative;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class WatchlistService
{
    public function ready(): bool
    {
        try {
            return Schema::hasTable('watched_alternatives');
        } catch (\Throwable) {
            return false;
        }
    }

    public function isWatching(OpenSourceAlternative $alt, ?User $user = null): bool
    {
        if (! $alt->is_published) {
            return false;
        }

        $user = $user ?: Auth::user();
        if (! $user || ! $this->ready()) {
            return false;
        }

        return WatchedAlternative::query()
            ->where('user_id', $user->id)
            ->where('open_source_alternative_id', $alt->id)
            ->exists();
    }

    public function toggle(OpenSourceAlternative $alt, ?User $user = null): bool
    {
        if (! $alt->is_published) {
            return false;
        }

        $user = $user ?: Auth::user();
        if (! $user || ! $this->ready()) {
            return false;
        }

        $existing = WatchedAlternative::query()
            ->where('user_id', $user->id)
            ->where('open_source_alternative_id', $alt->id)
            ->first();

        if ($existing) {
            $existing->delete();

            return false;
        }

        WatchedAlternative::create([
            'user_id' => $user->id,
            'open_source_alternative_id' => $alt->id,
            'notify_health_drop' => true,
            'last_notified_score' => $alt->overall_health_score,
        ]);

        return true;
    }

    /**
     * @return Collection<int, OpenSourceAlternative>
     */
    public function listFor(?User $user = null): Collection
    {
        $user = $user ?: Auth::user();
        if (! $user || ! $this->ready()) {
            return collect();
        }

        return OpenSourceAlternative::query()
            ->where('is_published', true)
            ->whereIn('id', WatchedAlternative::query()
                ->where('user_id', $user->id)
                ->pluck('open_source_alternative_id'))
            ->with(['proprietaryTool', 'repoMetric'])
            ->orderBy('name')
            ->get();
    }

    public function unwatch(int $alternativeId, ?User $user = null): void
    {
        $user = $user ?: Auth::user();
        if (! $user || ! $this->ready()) {
            return;
        }

        WatchedAlternative::query()
            ->where('user_id', $user->id)
            ->where('open_source_alternative_id', $alternativeId)
            ->delete();
    }

    public function notifyHealthDrop(OpenSourceAlternative $alt, float $previousScore, float $newScore, float $threshold = 5.0): void
    {
        if (! $this->ready() || ! $alt->is_published) {
            return;
        }

        $drop = $previousScore - $newScore;
        if ($drop < $threshold) {
            return;
        }

        $watches = WatchedAlternative::query()
            ->where('open_source_alternative_id', $alt->id)
            ->where('notify_health_drop', true)
            ->get();

        $url = url('/alternatives/'.$alt->slug);

        foreach ($watches as $watch) {
            try {
                // Lock the watch row and record the notification before sending
                // email. Repeated metric jobs therefore cannot create duplicate
                // in-app alerts when mail delivery is unavailable or fails.
                $user = DB::transaction(function () use (
                    $watch,
                    $alt,
                    $previousScore,
                    $newScore,
                    $drop,
                    $url
                ) {
                    $lockedWatch = WatchedAlternative::query()
                        ->whereKey($watch->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $lockedWatch || ! $lockedWatch->notify_health_drop) {
                        return null;
                    }

                    $alreadyNotified = $lockedWatch->last_notified_at
                        && $lockedWatch->last_notified_at->gt(now()->subDays(7))
                        && $lockedWatch->last_notified_score !== null
                        && abs((float) $lockedWatch->last_notified_score - $newScore) < 1;

                    if ($alreadyNotified) {
                        return null;
                    }

                    $user = $lockedWatch->user()->first();
                    if (! $user) {
                        return null;
                    }

                    app(UserNotificationService::class)->create(
                        $user,
                        'health_drop',
                        $alt->name.' health dropped',
                        'Score moved from '.number_format($previousScore, 1).' to '.number_format($newScore, 1).' (−'.number_format($drop, 1).').',
                        $url,
                        [
                            'alternative_id' => $alt->id,
                            'previous' => $previousScore,
                            'new' => $newScore,
                        ]
                    );

                    // Store deduplication state even when the user has no email
                    // address or the outbound email provider is unavailable.
                    $lockedWatch->forceFill([
                        'last_notified_score' => $newScore,
                        'last_notified_at' => now(),
                    ])->save();

                    return $user;
                });
            } catch (\\Throwable $e) {
                Log::warning('Health-drop notification record failed: '.$e->getMessage());
                continue;
            }

            if (! $user || ! $user->email) {
                continue;
            }

            try {
                Mail::to($user->email)->send(new HealthDropAlertMail(
                    userName: (string) $user->name,
                    alternative: $alt,
                    previousScore: $previousScore,
                    newScore: $newScore,
                ));
            } catch (\\Throwable $e) {
                // The in-app notification has already been recorded. Do not
                // create it again on the next metrics sync because email failed.
                Log::warning('Health drop alert email failed: '.$e->getMessage());
            }
        }
    }
}
