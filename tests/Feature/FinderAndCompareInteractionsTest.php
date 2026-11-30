<?php

namespace Tests\Feature;

use App\Livewire\CompareAlternatives;
use App\Livewire\OpenSourceFinder;
use App\Http\Controllers\Api\AlternativeApiController;
use App\Models\OpenSourceAlternative;
use App\Models\ProprietaryTool;
use App\Support\Installer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

class FinderAndCompareInteractionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Installer::lock();
    }

    protected function tearDown(): void
    {
        File::delete(Installer::lockPath());
        File::delete(storage_path('app/'.Installer::REOPEN_FILE));
        parent::tearDown();
    }

    public function test_finder_filters_published_alternatives_by_license_language_difficulty_and_tool(): void
    {
        $tool = ProprietaryTool::factory()->create([
            'name' => 'Finder Parent Tool',
            'slug' => 'finder-parent-tool',
        ]);

        $match = OpenSourceAlternative::factory()->create([
            'proprietary_tool_id' => $tool->id,
            'name' => 'Finder Regression Alternative',
            'slug' => 'finder-regression-alternative',
            'license_type' => 'MIT',
            'primary_language' => 'Rust',
            'self_host_difficulty' => 2,
            'is_published' => true,
            'is_sponsored' => false,
        ]);

        OpenSourceAlternative::factory()->create([
            'proprietary_tool_id' => $tool->id,
            'name' => 'Different Finder Alternative',
            'slug' => 'different-finder-alternative',
            'license_type' => 'Apache-2.0',
            'primary_language' => 'Python',
            'self_host_difficulty' => 4,
            'is_published' => true,
            'is_sponsored' => false,
        ]);

        Livewire::test(OpenSourceFinder::class)
            ->assertSee('Finder Regression Alternative')
            ->assertSee('Different Finder Alternative')
            ->set('licenses', ['MIT'])
            ->assertSee('Finder Regression Alternative')
            ->assertDontSee('Different Finder Alternative')
            ->set('languages', ['Rust'])
            ->assertSee('Finder Regression Alternative')
            ->assertSee('Self-hosting difficulty')
            ->assertSee('Very Easy')
            ->call('toggleDifficulty', 2)
            ->assertSet('difficulties', [2])
            ->assertSee('Finder Regression Alternative')
            ->set('toolSlug', $tool->slug)
            ->assertSee('Finder Regression Alternative')
            ->assertDontSee('Different Finder Alternative');

        $this->assertTrue($match->fresh()->is_published);
    }

    public function test_finder_search_paginates_beyond_the_previous_200_result_limit(): void
    {
        $tool = ProprietaryTool::factory()->create();

        for ($i = 1; $i <= 205; $i++) {
            OpenSourceAlternative::factory()->create([
                'proprietary_tool_id' => $tool->id,
                'name' => sprintf('Complete Catalog Marker %03d', $i),
                'slug' => sprintf('complete-catalog-marker-%03d', $i),
                'description' => 'Complete catalog pagination regression marker.',
                'is_published' => true,
                'is_sponsored' => false,
            ]);
        }

        Livewire::test(OpenSourceFinder::class)
            ->set('search', 'Complete Catalog Marker')
            ->set('sort', 'name')
            ->call('gotoPage', 18)
            ->assertSee('Complete Catalog Marker 205')
            ->assertViewHas('alternatives', fn ($paginator) => $paginator->total() === 205);
    }

    public function test_sponsored_records_do_not_override_the_selected_health_sort(): void
    {
        $sponsored = OpenSourceAlternative::factory()->create([
            'name' => 'Lower-ranked sponsored option',
            'slug' => 'lower-ranked-sponsored-option',
            'is_published' => true,
            'is_sponsored' => true,
            'sponsored_until' => now()->addDay(),
            'overall_health_score' => 12,
        ]);

        $organic = OpenSourceAlternative::factory()->create([
            'name' => 'Higher-ranked organic option',
            'slug' => 'higher-ranked-organic-option',
            'is_published' => true,
            'is_sponsored' => false,
            'overall_health_score' => 91,
        ]);

        Livewire::test(OpenSourceFinder::class)
            ->set('sort', 'health')
            ->assertViewHas('alternatives', function ($paginator) use ($organic, $sponsored) {
                $first = $paginator->getCollection()->first();

                return $first?->id === $organic->id
                    && $paginator->getCollection()->contains('id', $sponsored->id);
            });
    }

    public function test_compare_page_supports_multiple_replacements_and_does_not_score_missing_metrics_as_zero(): void
    {
        $tool = ProprietaryTool::factory()->create(['name' => 'Compare Primary Tool']);
        $secondaryTool = ProprietaryTool::factory()->create(['name' => 'Compare Secondary Tool']);

        $left = OpenSourceAlternative::factory()->create([
            'proprietary_tool_id' => $tool->id,
            'name' => 'Compare Alpha',
            'slug' => 'compare-alpha',
            'is_published' => true,
            'overall_health_score' => 90,
        ]);
        $left->proprietaryTools()->attach($secondaryTool->id);

        $left->repoMetric()->create([
            'github_stars' => 150,
            'github_forks' => 20,
            'open_issues' => 5,
            'synced_at' => now(),
        ]);

        $right = OpenSourceAlternative::factory()->create([
            'proprietary_tool_id' => $tool->id,
            'name' => 'Compare Beta',
            'slug' => 'compare-beta',
            'is_published' => true,
            'overall_health_score' => 75,
        ]);

        Livewire::test(CompareAlternatives::class)
            ->set('leftSlug', $left->slug)
            ->set('rightSlug', $right->slug)
            ->assertSee('Compare Alpha')
            ->assertSee('Compare Beta')
            ->assertSee('Health score')
            ->assertSee('Share this comparison')
            ->assertViewHas('rows', function ($rows) {
                $rows = collect($rows);
                $replaces = $rows->firstWhere('label', 'Replaces');
                $stars = $rows->firstWhere('label', 'GitHub stars');

                return $replaces['values'][0] === 'Compare Primary Tool, Compare Secondary Tool'
                    && $stars['values'][1] === 'Not synced'
                    && $stars['winners'][1] === false;
            })
            ->call('swap')
            ->assertSet('leftSlug', $right->slug)
            ->assertSet('rightSlug', $left->slug);

        $alternative = $left->fresh()->load(['proprietaryTool', 'proprietaryTools', 'repoMetric', 'tags']);
        $transform = new \ReflectionMethod(AlternativeApiController::class, 'transform');
        $transform->setAccessible(true);
        $payload = $transform->invoke(app(AlternativeApiController::class), $alternative);

        $this->assertSame(
            ['Compare Primary Tool', 'Compare Secondary Tool'],
            array_column($payload['proprietary_tools'], 'name')
        );
    }
}
