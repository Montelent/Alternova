<?php

namespace Tests\Feature;

use App\Mail\HealthDropAlertMail;
use App\Models\OpenSourceAlternative;
use App\Models\ProprietaryTool;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\WatchedAlternative;
use App\Services\WatchlistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WatchlistNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_health_drop_syncs_create_only_one_notification_and_email(): void
    {
        $user = $this->makeUser('watch-alert@example.test');
        $alternative = $this->makeAlternative();
        $this->watch($user, $alternative);

        Mail::fake();

        $service = app(WatchlistService::class);
        $service->notifyHealthDrop($alternative, 85, 70);
        $service->notifyHealthDrop($alternative, 85, 70);

        $this->assertSame(
            1,
            UserNotification::query()
                ->where('user_id', $user->id)
                ->where('type', 'health_drop')
                ->count()
        );
        Mail::assertSent(HealthDropAlertMail::class);
        Mail::assertSentCount(1);
    }

    public function test_deduplication_state_is_saved_even_when_the_user_has_no_email(): void
    {
        $user = $this->makeUser('no-email-watch-alert@example.test');
        $user->forceFill(['email' => ''])->save();

        $alternative = $this->makeAlternative();
        $watch = $this->watch($user, $alternative);

        $service = app(WatchlistService::class);
        $service->notifyHealthDrop($alternative, 85, 70);
        $service->notifyHealthDrop($alternative, 85, 70);

        $this->assertSame(
            1,
            UserNotification::query()
                ->where('user_id', $user->id)
                ->where('type', 'health_drop')
                ->count()
        );

        $watch->refresh();
        $this->assertSame(70.0, (float) $watch->last_notified_score);
        $this->assertNotNull($watch->last_notified_at);
    }

    public function test_email_failure_does_not_cause_the_same_in_app_alert_to_be_recreated(): void
    {
        $user = $this->makeUser('mail-failure-watch-alert@example.test');
        $alternative = $this->makeAlternative();
        $this->watch($user, $alternative);

        Mail::shouldReceive('to')
            ->once()
            ->with($user->email)
            ->andThrow(new \RuntimeException('SMTP unavailable'));

        $service = app(WatchlistService::class);
        $service->notifyHealthDrop($alternative, 85, 70);
        $service->notifyHealthDrop($alternative, 85, 70);

        $this->assertSame(
            1,
            UserNotification::query()
                ->where('user_id', $user->id)
                ->where('type', 'health_drop')
                ->count()
        );
    }

    private function makeUser(string $email): User
    {
        return User::query()->create([
            'name' => 'Watchlist Test User',
            'email' => $email,
            'password' => Hash::make('test-password'),
            'role' => User::ROLE_MEMBER,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function makeAlternative(): OpenSourceAlternative
    {
        $tool = ProprietaryTool::factory()->create();

        return OpenSourceAlternative::factory()->create([
            'proprietary_tool_id' => $tool->id,
            'name' => 'Watchlist Health Test Alternative',
            'slug' => 'watchlist-health-test-alternative',
            'is_published' => true,
            'overall_health_score' => 85,
        ]);
    }

    private function watch(User $user, OpenSourceAlternative $alternative): WatchedAlternative
    {
        return WatchedAlternative::query()->create([
            'user_id' => $user->id,
            'open_source_alternative_id' => $alternative->id,
            'notify_health_drop' => true,
            'last_notified_score' => 85,
        ]);
    }
}
