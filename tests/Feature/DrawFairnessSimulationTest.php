<?php

use App\Actions\DrawWinnerAction;
use App\Enums\ParticipantSource;
use App\Models\Draw;
use App\Models\Participant;
use App\Models\Prize;
use App\Models\User;
use App\Support\FairDrawSelector;
use Illuminate\Support\Collection;

test('ten draw rounds produce a fair winner distribution across the sorted pool', function () {
    $rounds = 10;
    $winnersPerRound = 10;
    $totalDraws = $rounds * $winnersPerRound;
    $poolSize = 200;

    $operator = User::factory()->create();
    $prize = Prize::factory()->minor()->create([
        'name' => 'Fairness Simulation Prize',
        'quantity' => $totalDraws,
        'remaining' => $totalDraws,
    ]);

    seedSequentialEligiblePool($poolSize);

    $selector = new FairDrawSelector;
    $drawWinner = app(DrawWinnerAction::class);

    $indexRatios = [];
    $roundSummaries = [];
    $winnerEmployeeNumbers = [];

    for ($round = 1; $round <= $rounds; $round++) {
        $eligibleBefore = Participant::query()->eligible()->orderBy('employee_number')->get();
        $poolBefore = $selector->describePool($eligibleBefore);
        $roundWinners = [];

        for ($slot = 1; $slot <= $winnersPerRound; $slot++) {
            $draw = $drawWinner->handle($operator, $prize);

            expect($draw->selected_index)->toBeGreaterThanOrEqual(0)
                ->and($draw->selected_index)->toBeLessThan($draw->pool_count)
                ->and($draw->algorithm)->toBe(FairDrawSelector::ALGORITHM)
                ->and($draw->pool_hash)->not->toBeEmpty();

            $ratio = $draw->pool_count > 1
                ? $draw->selected_index / ($draw->pool_count - 1)
                : 0.0;

            $indexRatios[] = $ratio;
            $winnerEmployeeNumbers[] = $draw->participant->employee_number;
            $roundWinners[] = [
                'slot' => $slot,
                'employee_number' => $draw->participant->employee_number,
                'selected_index' => $draw->selected_index,
                'pool_count' => $draw->pool_count,
                'index_ratio' => round($ratio, 4),
            ];
        }

        $roundSummaries[] = [
            'round' => $round,
            'pool_count_start' => $poolBefore['pool_count'],
            'avg_index_ratio' => round((float) collect($roundWinners)->avg('index_ratio'), 4),
            'winners' => $roundWinners,
        ];
    }

    $ratioMean = array_sum($indexRatios) / count($indexRatios);
    $ratioVariance = 0.0;

    foreach ($indexRatios as $ratio) {
        $ratioVariance += ($ratio - $ratioMean) ** 2;
    }

    $ratioStd = sqrt($ratioVariance / count($indexRatios));

    $lowThird = count(array_filter($indexRatios, fn (float $ratio): bool => $ratio < 1 / 3));
    $midThird = count(array_filter($indexRatios, fn (float $ratio): bool => $ratio >= 1 / 3 && $ratio < 2 / 3));
    $highThird = count(array_filter($indexRatios, fn (float $ratio): bool => $ratio >= 2 / 3));

    $sortedEmpNumbers = Collection::make($winnerEmployeeNumbers)
        ->map(fn (string $number): int => (int) $number)
        ->sort()
        ->values();

    $report = [
        'algorithm' => FairDrawSelector::ALGORITHM,
        'config' => [
            'rounds' => $rounds,
            'winners_per_round' => $winnersPerRound,
            'total_draws' => $totalDraws,
            'starting_pool' => $poolSize,
        ],
        'remaining_eligible' => Participant::query()->eligible()->count(),
        'unique_winners' => count(array_unique($winnerEmployeeNumbers)),
        'mean_index_ratio' => round($ratioMean, 4),
        'std_dev_index_ratio' => round($ratioStd, 4),
        'thirds' => [
            'low' => ['count' => $lowThird, 'pct' => round(100 * $lowThird / $totalDraws, 1)],
            'mid' => ['count' => $midThird, 'pct' => round(100 * $midThird / $totalDraws, 1)],
            'high' => ['count' => $highThird, 'pct' => round(100 * $highThird / $totalDraws, 1)],
        ],
        'emp_no_range' => [
            'earliest' => str_pad((string) $sortedEmpNumbers->first(), 4, '0', STR_PAD_LEFT),
            'median' => str_pad((string) $sortedEmpNumbers->get((int) floor(($sortedEmpNumbers->count() - 1) / 2)), 4, '0', STR_PAD_LEFT),
            'latest' => str_pad((string) $sortedEmpNumbers->last(), 4, '0', STR_PAD_LEFT),
        ],
        'fair_expectation' => 'mean index ratio ≈ 0.50; each third ≈ 33%',
        'round_summaries' => $roundSummaries,
    ];

    dump($report);

    expect(Draw::query()->count())->toBe($totalDraws)
        ->and(count(array_unique($winnerEmployeeNumbers)))->toBe($totalDraws)
        ->and(Participant::query()->eligible()->count())->toBe($poolSize - $totalDraws)
        ->and($prize->fresh()->remaining)->toBe(0)
        ->and($ratioMean)->toBeGreaterThan(0.25)
        ->and($ratioMean)->toBeLessThan(0.75)
        ->and($lowThird / $totalDraws)->toBeGreaterThan(0.15)
        ->and($midThird / $totalDraws)->toBeGreaterThan(0.15)
        ->and($highThird / $totalDraws)->toBeGreaterThan(0.15);
});

function seedSequentialEligiblePool(int $count): void
{
    $rows = [];
    $now = now();

    for ($number = 1; $number <= $count; $number++) {
        $rows[] = [
            'full_name' => 'Employee '.$number,
            'employee_number' => str_pad((string) $number, 4, '0', STR_PAD_LEFT),
            'privacy_agreed' => true,
            'source' => ParticipantSource::Import->value,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        Participant::query()->insert($chunk);
    }
}
