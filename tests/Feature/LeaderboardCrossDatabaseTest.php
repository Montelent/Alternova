<?php

namespace Tests\Feature;

use App\Livewire\Leaderboard;
use App\Models\HealthScoreSnapshot;
use App\Models\OpenSourceAlternative;
use App\Models\ProprietaryTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LeaderboardCrossDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_rising_leaderboard_uses_health_score_changes_within_the_last_fourteen_days(): void
    {
        $tool = ProprietaryTool::factory()->create();

        $rising = OpenSourceAlternative::factory()->create([
            'proprietary_tool_id' => $tool->id,
            'name' => 'Rising Score Candidate',
            'slug' => 'rising-score-candidate',
            'is_published' => true,
        ]);

        $falling = OpenSourceAlternative::factory()->create([
            'proprietary_tool_id' => $tool->id,
            'name' => 'Declining Score Candidate',
            'slug' => 'declining-score-candidate',
            'is_published' => true,
        ]);

        $this->record($rising, 42, now()->subDays(7));
        $this->record($rising, 76, now());

        $this->record($falling, 91, now()->subDays(7));
        $this->record($falling, 70, now());

        Livewire::test(Leaderboard::class)
            ->set('tab', 'rising')
            ->assertSee('Rising Score Candidate')
            ->assertDontSee('Declining Score Candidate');
    }

    public function test_rising_leaderboard_does_not_label_new_records_as_rising_without_a_score_delta(): void
    {
        $tool = ProprietaryTool::factory()->create();

        $alternative = OpenSourceAlternative::factory()->create([
            'proprietary_tool_id' => $tool->id,
            'name' => 'Single Snapshot Candidate',
            'slug' => 'single-snapshot-candidate',
            'is_published' => true,
        ]);

        $this->record($alternative, 60, now());

        Livewire::test(Leaderboard::class)
            ->set('tab', 'rising')
            ->assertDontSee('Single Snapshot Candidate');
    }

    private function record(OpenSourceAlternative $alternative, float $score, \Illuminate\Support\Carbon $at): void
    {
        HealthScoreSnapshot::query()->create([
            'open_source_alternative_id' => $alternative->id,
            'score' => $score,
            'recorded_at' => $at,
        ]);
    }
}
