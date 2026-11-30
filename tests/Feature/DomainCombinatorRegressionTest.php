<?php

namespace Tests\Feature;

use App\Livewire\DomainCombinator;
use App\Services\DomainCombinatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DomainCombinatorRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_syllable_estimator_is_available_for_generation_filters(): void
    {
        $service = new DomainCombinatorService();

        $this->assertSame(1, $service->estimateSyllables('sun'));
        $this->assertSame(3, $service->estimateSyllables('watermelon'));
    }

    public function test_generator_applies_the_selected_maximum_syllable_limit(): void
    {
        $component = Livewire::test(DomainCombinator::class)
            ->set('keywords', ['sun', 'watermelon'])
            ->set('prefixes', [])
            ->set('suffixes', [])
            ->set('selectedTlds', ['com'])
            ->set('maxLength', 30)
            ->set('maxSyllables', 1)
            ->set('minBrandability', 0)
            ->call('generate')
            ->assertHasNoErrors();

        $results = $component->get('results');

        $this->assertNotEmpty($results);
        foreach ($results as $result) {
            $name = explode('.', $result['domain'])[0];
            $this->assertLessThanOrEqual(1, app(DomainCombinatorService::class)->estimateSyllables($name));
        }

        $this->assertSame(['sun.com'], array_column($results, 'domain'));
    }

    public function test_maximum_syllable_value_is_clamped_to_supported_range(): void
    {
        $component = Livewire::test(DomainCombinator::class)
            ->set('keywords', ['sun'])
            ->set('prefixes', [])
            ->set('suffixes', [])
            ->set('selectedTlds', ['com'])
            ->set('maxSyllables', 99)
            ->set('minBrandability', 0)
            ->call('generate');

        $this->assertSame(6, $component->get('maxSyllables'));
    }
}
