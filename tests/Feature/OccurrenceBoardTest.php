<?php

namespace Tests\Feature;

use App\Models\Occurrence;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use App\Support\OccurrenceQuery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OccurrenceBoardTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-19 10:00:00'));
        $this->lab = VAPLab::factory()->create();
        $this->operator = $this->member('Edson Quiala', ['view_occurrences', 'add_occurrences', 'edit_occurrences']);
        Notification::fake();
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @param list<string> $permissions */
    private function member(string $name, array $permissions = []): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function occurrence(string $description, array $attributes = []): Occurrence
    {
        $occurrence = new Occurrence(['issue_description' => $description, 'date_reported' => '2026-12-01', ...$attributes]);
        $occurrence->forceFill(['lab_id' => $attributes['lab_id'] ?? $this->lab->id, 'occurrence_year' => '2026'])->save();

        return $occurrence;
    }

    public function test_the_stage_follows_what_was_recorded_and_the_database_agrees_with_the_model(): void
    {
        $occurrences = [
            'new' => $this->occurrence('Nada feito', ['corrective_action' => '   ']),
            'treating' => $this->occurrence('Com causa', ['cause_corrective_actions' => 'Sem luz']),
            'verify' => $this->occurrence('Resolvida', ['corrective_action' => 'Gerador', 'date_resolved' => '2026-12-10']),
            'closed' => $this->occurrence('Fechada', ['date_resolved' => '2026-12-10', 'date_closed' => '2026-12-12']),
        ];

        foreach ($occurrences as $stage => $occurrence) {
            $this->assertSame($stage, $occurrence->refresh()->stage());
            $this->assertSame([$occurrence->id], app(OccurrenceQuery::class)->query($this->lab->id, ['stage' => $stage])->pluck('id')->all());
        }
    }

    public function test_the_board_puts_the_nearest_deadline_first_and_counts_only_this_laboratory(): void
    {
        $this->occurrence('Sem prazo', ['corrective_action' => 'Formação']);
        $late = $this->occurrence('Vencida', ['implementation_date' => '2026-12-16', 'user_id' => $this->operator->id]);
        $this->occurrence('Resolvida fora do prazo', ['implementation_date' => '2026-12-01', 'date_resolved' => '2026-12-18']);
        $this->occurrence('Alheia', ['lab_id' => VAPLab::factory()->create()->id]);

        $this->get(route('occurrences.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('stats', ['total' => 3, 'new' => 0, 'treating' => 2, 'verify' => 1, 'closed' => 0, 'overdue' => 1])
            ->where('board.1.key', 'treating')->where('board.1.count', 2)
            ->where('board.1.records.0.title', 'Vencida')
            ->where('board.1.records.0.is_overdue', true)
            ->where('board.1.records.0.owner', 'Edson Quiala')
            ->where('board.2.records.0.is_overdue', false));

        $this->get(route('occurrences.index', ['stage' => 'overdue']))->assertInertia(fn (Assert $page) => $page
            ->has('record.data', 1)->where('record.data.0.id', $late->id)->where('record.data.0.stage', 'treating'));
        $this->get(route('occurrences.index', ['search' => 'VENCIDA']))->assertInertia(fn (Assert $page) => $page->has('record.data', 1));
        $this->get(route('occurrences.index', ['stage' => 'outra']))->assertSessionHasErrors('stage');
    }

    public function test_the_dossier_tells_who_moved_it_from_stage_to_stage(): void
    {
        $this->post(route('occurrences.store'), ['issue_description' => 'Autoclave parou', 'date_reported' => '2026-12-18'])->assertSessionHasNoErrors();
        $occurrence = Occurrence::query()->where('lab_id', $this->lab->id)->sole();
        $this->put(route('occurrences.update', $occurrence), [
            'issue_description' => 'Autoclave parou', 'date_reported' => '2026-12-18', 'corrective_action' => 'Ligar ao gerador',
        ])->assertSessionHasNoErrors();

        $this->get(route('occurrences.show', $occurrence))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('history', 2)
            ->where('history.0.from', 'new')->where('history.0.stage', 'treating')->where('history.0.actor', 'Edson Quiala')
            ->where('history.1.created', true)
            ->has('nonConformities', 0));
    }
}
