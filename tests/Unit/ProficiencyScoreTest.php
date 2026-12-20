<?php

namespace Tests\Unit;

use App\Models\ProficiencyTest;
use App\Support\ProficiencyScore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProficiencyScoreTest extends TestCase
{
    /** @return iterable<string, array<string, mixed>> */
    public static function cases(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../Frontend/proficiency-score-cases.json'), true) as $index => $case) {
            yield "{$index} {$case['method']}" => $case;
        }
    }

    /**
     * The same cases the screen is tested with.
     *
     * @param  array<string, mixed>  $cell
     * @param  array<string, mixed>  $parameter
     */
    #[DataProvider('cases')]
    public function test_a_result_is_scored_by_the_method_of_the_round(string $method, array $cell, array $parameter, ?float $score, ?string $outcome): void
    {
        $found = ProficiencyScore::of($cell, $parameter, $method);

        $this->assertSame($score === null ? null : (float) $score, $found);
        $this->assertSame($outcome, $found === null ? null : ProficiencyScore::outcome($found, $method));
    }

    public function test_scores_are_filled_in_without_touching_the_ones_that_were_given(): void
    {
        $round = new ProficiencyTest([
            'scoring_method' => 'z',
            'participants' => [['code' => 'A'], ['code' => 'B']],
            'parameters' => [['code' => 'X', 'assigned_value' => 10, 'standard_deviation' => 0.5]],
            'participant_results' => [
                ['code' => 'A', 'results' => [['parameter_code' => 'X', 'value' => '11,6', 'outcome' => 'pending']]],
                ['code' => 'B', 'results' => [['parameter_code' => 'X', 'value' => '11.6', 'z_score' => 1.2, 'outcome' => 'satisfactory']]],
            ],
        ]);
        $round->fillScores();

        $this->assertSame([3.2, 'unsatisfactory'], [$round->participant_results[0]['results'][0]['z_score'], $round->participant_results[0]['results'][0]['outcome']]);
        $this->assertSame([1.2, 'satisfactory'], [$round->participant_results[1]['results'][0]['z_score'], $round->participant_results[1]['results'][0]['outcome']]);
    }
}
