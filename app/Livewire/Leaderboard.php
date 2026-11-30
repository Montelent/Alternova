<?php

namespace App\Livewire;

use App\Models\OpenSourceAlternative;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;

class Leaderboard extends Component
{
    public string $tab = 'health';

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['health', 'votes', 'stars', 'rising'], true)) {
            $this->tab = $tab;
        }
    }

    public function render()
    {
        $base = OpenSourceAlternative::query()
            ->with(['proprietaryTool', 'repoMetric'])
            ->where('is_published', true);

        $rows = match ($this->tab) {
            'votes' => (clone $base)->orderByDesc('votes_count')->orderByDesc('overall_health_score')->limit(25)->get(),
            'stars' => (clone $base)
                ->leftJoin('repo_metrics', 'repo_metrics.open_source_alternative_id', '=', 'open_source_alternatives.id')
                ->orderByDesc('repo_metrics.github_stars')
                ->select('open_source_alternatives.*')
                ->limit(25)
                ->get(),
            'rising' => $this->rising($base),
            default => (clone $base)->orderByDesc('overall_health_score')->orderByDesc('votes_count')->limit(25)->get(),
        };

        return view('livewire.leaderboard', [
            'rows' => $rows,
        ])->layout('layouts.app', [
            'title' => 'Open-source leaderboards | Alternova',
            'description' => 'Rankings of the healthiest, most-voted, starriest, and rising open-source alternatives on Alternova.',
            'canonical' => route('leaderboard'),
        ]);
    }

    protected function rising($base)
    {
        try {
            if (! Schema::hasTable('health_score_snapshots')) {
                return collect();
            }

            $windowStart = now()->subDays(14);

            // Correlated first/last snapshot lookups use ordinary query-builder
            // operations and are supported by both MySQL and PostgreSQL.
            $scoreChanges = DB::table('health_score_snapshots as snapshot')
                ->select('snapshot.open_source_alternative_id')
                ->selectSub(function ($query) use ($windowStart) {
                    $query->from('health_score_snapshots as first_snapshot')
                        ->select('first_snapshot.score')
                        ->whereColumn(
                            'first_snapshot.open_source_alternative_id',
                            'snapshot.open_source_alternative_id'
                        )
                        ->where('first_snapshot.recorded_at', '>=', $windowStart)
                        ->orderBy('first_snapshot.recorded_at')
                        ->orderBy('first_snapshot.id')
                        ->limit(1);
                }, 'first_score')
                ->selectSub(function ($query) use ($windowStart) {
                    $query->from('health_score_snapshots as last_snapshot')
                        ->select('last_snapshot.score')
                        ->whereColumn(
                            'last_snapshot.open_source_alternative_id',
                            'snapshot.open_source_alternative_id'
                        )
                        ->where('last_snapshot.recorded_at', '>=', $windowStart)
                        ->orderByDesc('last_snapshot.recorded_at')
                        ->orderByDesc('last_snapshot.id')
                        ->limit(1);
                }, 'last_score')
                ->where('snapshot.recorded_at', '>=', $windowStart)
                ->groupBy('snapshot.open_source_alternative_id');

            $ids = DB::query()
                ->fromSub($scoreChanges, 'score_changes')
                ->whereColumn('last_score', '>', 'first_score')
                ->select('open_source_alternative_id')
                ->selectRaw('(last_score - first_score) as score_delta')
                ->orderByDesc('score_delta')
                ->limit(25)
                ->pluck('open_source_alternative_id');

            if ($ids->isEmpty()) {
                return collect();
            }

            $alternatives = OpenSourceAlternative::query()
                ->with(['proprietaryTool', 'repoMetric'])
                ->where('is_published', true)
                ->whereIn('id', $ids)
                ->get()
                ->keyBy('id');

            // Preserve the score-delta ordering from the subquery.
            return $ids->map(fn ($id) => $alternatives->get($id))->filter()->values();
        } catch (\\Throwable $e) {
            report($e);

            return collect();
        }
    }}
