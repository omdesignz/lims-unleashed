<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ReportDecisionRule;
use App\Support\SampleDecisionRuleAgreement;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SampleDecisionRuleAgreementTest extends TestCase
{
    use DatabaseTransactions;

    public function test_capture_binds_evidence_to_the_authenticated_recorder_and_original_identities(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $identity = ['lab_id' => 19, 'customer_id' => 22, 'warehouse_id' => 25, 'proposal_id' => 31, 'customer_request_id' => 37];
        $info = $this->agreement();
        $info['decision_rule_agreement'] = ['recorded_by_id' => 999, 'lab_id' => 999];
        $prepared = app(SampleDecisionRuleAgreement::class)->prepare($info, $identity);
        $evidence = $prepared['decision_rule_agreement'];
        $this->assertSame($user->id, $evidence['recorded_by_id']);
        $this->assertSame('staff_recorded', $evidence['source']);
        foreach ($identity as $key => $value) {
            $this->assertSame($value, $evidence[$key]);
        }
        $this->assertSame('Pedido QA-2026', $evidence['reference']);
        $this->assertSame(ReportDecisionRule::GUARD_BAND, $evidence['rule']);
        $this->assertArrayNotHasKey('decision_rule_confirmed', $prepared);
        $this->assertNotEmpty($evidence['recorded_at']);
    }

    #[DataProvider('invalidAgreements')]
    public function test_incomplete_or_unsupported_agreement_never_becomes_evidence(string $field, mixed $value): void
    {
        $this->actingAs(User::factory()->create());
        $info = array_replace($this->agreement(), [$field => $value]);
        $this->expectException(ValidationException::class);
        app(SampleDecisionRuleAgreement::class)->prepare($info, []);
    }

    public static function invalidAgreements(): array
    {
        return [
            ['decision_rule_confirmed', false], ['decision_rule_reference', ''], ['decision_rule_agreed_with', ''],
            ['decision_rule_agreed_on', '2099-01-01'], ['decision_rule_agreed_on', '2026-02-30'],
            ['decision_rule', 'A different custom rule'],
        ];
    }

    public function test_results_only_does_not_fabricate_agreement_or_a_conformity_assessment(): void
    {
        $prepared = app(SampleDecisionRuleAgreement::class)->prepare([], []);
        $this->assertSame(ReportDecisionRule::RESULTS_ONLY, $prepared['decision_rule']);
        $this->assertArrayNotHasKey('decision_rule_agreement', $prepared);
        $this->assertNull(ReportDecisionRule::assess(['value' => '5', 'maximum' => '10'], ReportDecisionRule::RESULTS_ONLY));
    }

    private function agreement(): array
    {
        return ['decision_rule' => ReportDecisionRule::GUARD_BAND, 'decision_rule_reference' => 'Pedido QA-2026',
            'decision_rule_agreed_with' => 'Cliente de demonstração', 'decision_rule_agreed_on' => today()->toDateString(), 'decision_rule_confirmed' => true];
    }
}
