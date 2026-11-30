<?php

namespace App\Livewire;

use App\Models\OpenSourceAlternative;
use App\Models\ProprietaryTool;
use App\Services\SeoManager;
use App\Support\QueryCache;
use App\Support\SchemaCache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class OpenSourceFinder extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public array $licenses = [];

    #[Url]
    public array $difficulties = [];

    #[Url]
    public array $categories = [];

    #[Url]
    public array $languages = [];

    #[Url(as: 'tool')]
    public string $toolSlug = '';

    #[Url]
    public string $sort = 'health';

    public int $perPage = 12;

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingLicenses(): void
    {
        $this->resetPage();
    }

    public function updatingDifficulties(): void
    {
        $this->resetPage();
    }

    public function updatingCategories(): void
    {
        $this->resetPage();
    }

    public function updatingLanguages(): void
    {
        $this->resetPage();
    }

    public function updatingToolSlug(): void
    {
        $this->resetPage();
    }

    public function toggleCategory(string $name): void
    {
        if (in_array($name, $this->categories, true)) {
            $this->categories = array_values(array_filter($this->categories, fn ($c) => $c !== $name));
        } else {
            $this->categories[] = $name;
        }
        $this->resetPage();
    }

    public function toggleLicense(string $name): void
    {
        if (in_array($name, $this->licenses, true)) {
            $this->licenses = array_values(array_filter($this->licenses, fn ($c) => $c !== $name));
        } else {
            $this->licenses[] = $name;
        }
        $this->resetPage();
    }

    public function toggleLanguage(string $name): void
    {
        if (in_array($name, $this->languages, true)) {
            $this->languages = array_values(array_filter($this->languages, fn ($c) => $c !== $name));
        } else {
            $this->languages[] = $name;
        }
        $this->resetPage();
    }

    public function toggleDifficulty(int $level): void
    {
        if (! in_array($level, [1, 2, 3, 4, 5], true)) {
            return;
        }

        if (in_array($level, $this->difficulties, true)) {
            $this->difficulties = array_values(array_filter(
                $this->difficulties,
                fn ($difficulty) => (int) $difficulty !== $level
            ));
        } else {
            $this->difficulties[] = $level;
            $this->difficulties = array_values(array_unique(array_map('intval', $this->difficulties)));
        }

        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'licenses', 'difficulties', 'categories', 'languages', 'toolSlug']);
        $this->sort = 'health';
        $this->resetPage();
    }

    #[Computed]
    public function alternatives()
    {
        $query = OpenSourceAlternative::query()
            ->with(['proprietaryTool', 'repoMetric', 'tags'])
            ->where('is_published', true);

        // Only load multi-tool relation when the pivot exists (cached schema check)
        if (SchemaCache::hasTable('alternative_proprietary_tool')) {
            $query->with('proprietaryTools');
        }

        $term = mb_strtolower(trim($this->search));
        $term = preg_replace('/[%_]/u', '', $term) ?? $term;
        $terms = array_values(array_filter(
            preg_split('/\\s+/u', $term) ?: [],
            fn ($part) => mb_strlen($part) > 0
        ));

        if (mb_strlen($term) >= 2 && $terms !== []) {
            // Match every search word across the catalog fields, while allowing
            // the words to appear in different fields or in a different order.
            // The database paginator sees the full result set (no 200-hit cap).
            $query->where(function ($outer) use ($terms) {
                foreach ($terms as $word) {
                    $like = '%'.$word.'%';

                    $outer->where(function ($q) use ($like) {
                        $q->whereRaw('LOWER(name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(description) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(primary_language) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(license_type) LIKE ?', [$like])
                            ->orWhereHas('proprietaryTool', fn ($tool) => $tool->whereRaw('LOWER(name) LIKE ?', [$like]))
                            ->orWhereHas('tags', fn ($tag) => $tag->whereRaw('LOWER(tags.name) LIKE ?', [$like]));

                        if (SchemaCache::hasTable('alternative_proprietary_tool')) {
                            $q->orWhereHas('proprietaryTools', fn ($tool) => $tool->whereRaw('LOWER(name) LIKE ?', [$like]));
                        }
                    });
                }
            });
        }

        if (! empty($this->licenses)) {
            $query->whereIn('license_type', $this->licenses);
        }

        if (! empty($this->languages)) {
            $query->whereIn('primary_language', $this->languages);
        }

        if (! empty($this->difficulties)) {
            $query->whereIn('self_host_difficulty', $this->difficulties);
        }

        if (! empty($this->categories)) {
            $query->withAnyTags($this->categories, 'category');
        }

        if ($this->toolSlug !== '') {
            $query->where(function ($q) {
                $q->whereHas('proprietaryTool', fn ($qq) => $qq->where('slug', $this->toolSlug));
                if (SchemaCache::hasTable('alternative_proprietary_tool')) {
                    $q->orWhereHas('proprietaryTools', fn ($qq) => $qq->where('slug', $this->toolSlug));
                }
            });
        }

        // Sponsorship is disclosed on each card, but never overrides the
        // visitor's selected organic ranking.

        $query = match ($this->sort) {
            'stars' => $query->leftJoin('repo_metrics', 'open_source_alternatives.id', '=', 'repo_metrics.open_source_alternative_id')
                ->orderByDesc('repo_metrics.github_stars')
                ->select('open_source_alternatives.*'),
            'votes' => $query->orderByDesc('votes_count')->orderByDesc('overall_health_score'),
            'newest' => $query->orderByDesc('created_at'),
            'name' => $query->orderBy('name'),
            default => $query->orderByDesc('overall_health_score'),
        };

        return $query->paginate($this->perPage);
    }

    public function render()
    {
        $tools = collect(QueryCache::toolsWithAlternatives())
            ->map(fn ($row) => (object) $row);

        $seo = app(SeoManager::class);

        return view('livewire.open-source-finder', [
            'alternatives' => $this->alternatives,
            'availableLicenses' => QueryCache::licenseNames(),
            'availableLanguages' => QueryCache::publishedLanguages(),
            'difficultyLabels' => [
                1 => 'Very Easy',
                2 => 'Easy',
                3 => 'Moderate',
                4 => 'Hard',
                5 => 'Expert',
            ],
            'chipCategories' => QueryCache::categoryNames(),
            'tools' => $tools,
        ])->layout('layouts.app', [
            'title' => $seo->pageTitle('finder', 'Open Source Alternatives Finder'),
            'description' => 'Discover high-quality, self-hostable open-source alternatives. Filter by category, language, and license.',
            'canonical' => route('finder'),
        ]);
    }
}
