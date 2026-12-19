<?php

namespace Tests\Feature;

use App\Exports\ProficiencyTestResultsTemplateExport;
use App\Jobs\CheckProficiencyTestDeadlines;
use App\Models\ISOActivityLog;
use App\Models\ProficiencyTest;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Notifications\OperationalNotification;
use App\Support\ProficiencyTestNotifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class ProficiencyManagementTest extends TestCase
{
    use DatabaseTransactions;

    private function verifiedAdmin(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $admin->id]);
        $this->withSession(['active_lab_id' => $lab->id]);

        return $admin;
    }

    private function labIdFor(User $user): int
    {
        return (int) DB::table('lab_user')->where('user_id', $user->id)->value('lab_id');
    }

    private function programme(int $labId, string $name, string $status = 'planned'): ProficiencyTest
    {
        return ProficiencyTest::query()->create([
            'lab_id' => $labId,
            'name' => $name,
            'date' => now()->toDateString(),
            'provider_name' => 'Reference Network',
            'round_reference' => $name,
            'status' => $status,
            'results' => [],
        ]);
    }

    private function minimalPayload(string $name): array
    {
        return [
            'name' => $name,
            'scheme_type' => 'proficiency',
            'provider_name' => 'Reference Network',
            'round_reference' => $name,
            'status' => 'planned',
            'date' => now()->toDateString(),
        ];
    }

    public function test_admin_can_open_the_proficiency_management_index(): void
    {
        $this->actingAs($this->verifiedAdmin())
            ->get(route('proficiency_tests.index'))
            ->assertSuccessful();
    }

    public function test_admin_can_create_and_update_interlaboratory_programmes(): void
    {
        $user = $this->verifiedAdmin();
        Notification::fake();

        $payload = [
            'name' => 'Interlaboratory Wheat Round',
            'scheme_type' => 'interlaboratory',
            'provider_name' => 'Regional Reference Network',
            'round_reference' => 'ILC-2026-04',
            'status' => 'planned',
            'date' => now()->toDateString(),
            'scheduled_at' => now()->addWeek()->format('Y-m-d H:i:s'),
            'scope' => 'Mycotoxins and moisture in wheat flour',
            'outcome' => 'pending',
            'z_score' => null,
            'corrective_actions' => null,
            'notes' => 'Initial enrollment completed.',
            'results' => [],
        ];

        $this->actingAs($user)
            ->post(route('proficiency_tests.store'), $payload)
            ->assertRedirect();

        Notification::assertSentTo(
            $user,
            OperationalNotification::class,
            fn (OperationalNotification $notification): bool => $notification->payload['key'] === 'quality.proficiency_test.updated'
                && $notification->payload['context']['document_number'] === 'ILC-2026-04'
        );

        $programme = ProficiencyTest::query()->where('round_reference', 'ILC-2026-04')->first();

        $this->assertNotNull($programme, 'Expected the interlaboratory programme to be created.');
        $this->assertSame('interlaboratory', $programme->scheme_type);

        $this->actingAs($user)
            ->put(route('proficiency_tests.update', ['test' => $programme->id]), array_merge($payload, [
                'status' => 'reviewed',
                'outcome' => 'questionable',
                'z_score' => 2.75,
                'corrective_actions' => 'Repeat analyst review and check calibration records.',
            ]))
            ->assertRedirect();

        Notification::assertSentTo(
            $user,
            OperationalNotification::class,
            fn (OperationalNotification $notification): bool => $notification->payload['key'] === 'quality.proficiency_test.updated'
                && $notification->payload['context']['status'] === 'reviewed'
        );

        $programme->refresh();

        $this->assertSame('reviewed', $programme->status);
        $this->assertSame('questionable', $programme->outcome);
        $this->assertSame('2.75', (string) $programme->z_score);
    }

    public function test_admin_can_open_show_page_with_chart_data(): void
    {
        $user = $this->verifiedAdmin();
        $programme = ProficiencyTest::query()->create([
            'lab_id' => $this->labIdFor($user),
            'name' => 'Organizer Show Round',
            'scheme_type' => 'proficiency',
            'role' => 'organizer',
            'provider_name' => 'Internal Quality Unit',
            'organizer_name' => 'Reference Laboratory',
            'participants' => [
                ['code' => 'LAB-01', 'name' => 'Alpha Lab', 'status' => 'submitted'],
            ],
            'parameters' => [
                ['code' => 'PH', 'name' => 'pH', 'unit' => 'pH', 'assigned_value' => 7.1],
            ],
            'participant_results' => [
                [
                    'code' => 'LAB-01',
                    'name' => 'Alpha Lab',
                    'results' => [
                        ['parameter_code' => 'PH', 'parameter' => 'pH', 'value' => 7.2, 'unit' => 'pH', 'z_score' => 0.4, 'outcome' => 'satisfactory'],
                    ],
                ],
            ],
            'round_reference' => 'PT-SHOW-2026',
            'status' => 'in_progress',
            'date' => now()->toDateString(),
            'submission_deadline_at' => now()->addDays(10)->toDateString(),
            'outcome' => 'pending',
            'results' => [],
        ]);

        $programme->performance_summary = $programme->calculatePerformanceSummary();
        $programme->save();

        $this->actingAs($user)
            ->get(route('proficiency_tests.show', $programme))
            ->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProficiencyTest/Show')
                ->where('test.role', 'organizer')
                ->has('charts.z_scores.series.0.data.0')
                ->has('charts.performance.series')
                ->has('charts.participant_status.series')
            );
    }

    public function test_admin_can_register_organizer_results_and_performance_summary(): void
    {
        Notification::fake();

        $user = $this->verifiedAdmin();
        $programme = ProficiencyTest::query()->create([
            'lab_id' => $this->labIdFor($user),
            'name' => 'Organizer Results Round',
            'scheme_type' => 'interlaboratory',
            'role' => 'organizer',
            'provider_name' => 'Internal Quality Unit',
            'organizer_name' => 'Reference Laboratory',
            'round_reference' => 'PT-RESULTS-2026',
            'status' => 'in_progress',
            'date' => now()->toDateString(),
            'outcome' => 'pending',
            'results' => [],
        ]);

        $payload = [
            'participants' => [
                ['code' => 'LAB-01', 'name' => 'Alpha Lab', 'contact' => 'qa@example.test', 'status' => 'submitted'],
                ['code' => 'LAB-02', 'name' => 'Beta Lab', 'contact' => null, 'status' => 'requires_action'],
            ],
            'parameters' => [
                ['code' => 'ASH', 'name' => 'Ash', 'unit' => '%', 'assigned_value' => 1.2, 'standard_deviation' => 0.1],
            ],
            'participant_results' => [
                [
                    'code' => 'LAB-01',
                    'name' => 'Alpha Lab',
                    'results' => [
                        ['parameter_code' => 'ASH', 'parameter' => 'Ash', 'value' => 1.21, 'unit' => '%', 'assigned_value' => 1.2, 'z_score' => 0.1, 'outcome' => 'satisfactory'],
                    ],
                ],
                [
                    'code' => 'LAB-02',
                    'name' => 'Beta Lab',
                    'results' => [
                        ['parameter_code' => 'ASH', 'parameter' => 'Ash', 'value' => 1.65, 'unit' => '%', 'assigned_value' => 1.2, 'z_score' => 3.4, 'outcome' => 'unsatisfactory'],
                    ],
                ],
            ],
            'results' => [],
            'z_score' => 3.4,
            'outcome' => 'unsatisfactory',
            'corrective_actions' => 'Request investigation from LAB-02 and review assigned value evidence.',
            'notes' => 'Round reviewed by the quality manager.',
        ];

        $this->actingAs($user)
            ->put(route('proficiency_tests.results.update', $programme), $payload)
            ->assertRedirect(route('proficiency_tests.show', $programme));

        $programme->refresh();

        $this->assertCount(2, $programme->participants);
        $this->assertSame('requires_action', $programme->participants[1]['status']);
        $this->assertSame(1, $programme->parameterCount());
        $this->assertSame(2, $programme->resultCount());
        $this->assertSame(1, $programme->performance_summary['unsatisfactory']);
        $this->assertSame('unsatisfactory', $programme->outcome);

        Notification::assertSentTo(
            $user,
            OperationalNotification::class,
            fn (OperationalNotification $notification): bool => $notification->payload['key'] === 'quality.proficiency_test.updated'
                && $notification->payload['context']['outcome'] === 'unsatisfactory'
        );
    }

    public function test_template_uses_names_when_codes_are_blank_and_keeps_zero_values(): void
    {
        $programme = $this->programme($this->labIdFor($this->verifiedAdmin()), 'Exportar');
        $programme->participants = [['code' => '', 'name' => 'Alfa'], ['code' => '', 'name' => 'Beta']];
        $programme->parameters = [['code' => '', 'name' => 'X'], ['code' => '', 'name' => 'Y']];
        $programme->participant_results = [
            ['code' => '', 'name' => 'Beta', 'results' => [
                ['parameter_code' => '', 'parameter' => 'Y', 'value' => 0, 'z_score' => 0],
                ['parameter_code' => '', 'parameter' => 'X', 'value' => '2.5'],
            ]],
        ];
        $rows = (new ProficiencyTestResultsTemplateExport($programme))->collection();
        $this->assertSame(['', '', '2.5', 0], $rows->pluck('value')->all());
        $this->assertSame(0, $rows->last()['z_score']);
    }

    public function test_admin_can_download_and_import_results_spreadsheet(): void
    {
        Notification::fake();

        $user = $this->verifiedAdmin();
        $programme = ProficiencyTest::query()->create([
            'lab_id' => $this->labIdFor($user),
            'name' => 'Spreadsheet Organizer Round',
            'scheme_type' => 'proficiency',
            'role' => 'organizer',
            'provider_name' => 'Internal Quality Unit',
            'round_reference' => 'PT-SPREADSHEET-2026',
            'status' => 'in_progress',
            'date' => now()->toDateString(),
            'outcome' => 'pending',
            'participants' => [
                ['code' => 'LAB-01', 'name' => 'Alpha Lab', 'contact' => null],
            ],
            'parameters' => [
                ['code' => 'MOI', 'name' => 'Moisture', 'unit' => '%', 'assigned_value' => 12.5, 'standard_deviation' => 0.5],
            ],
            'results' => [],
        ]);

        $this->actingAs($user)
            ->get(route('proficiency_tests.results.template', $programme))
            ->assertSuccessful()
            ->assertHeader('content-disposition');

        $path = tempnam(sys_get_temp_dir(), 'pt-results-');
        file_put_contents($path, implode("\n", [
            'participant_code,participant_name,participant_contact,participant_status,parameter_code,parameter_name,unit,assigned_value,standard_deviation,value,z_score,outcome,notes',
            'LAB-01,Alpha Lab,qa@example.test,submitted,MOI,Moisture,%,12.5,0.5,13.8,2.6,,Check drying oven traceability',
        ]));

        $file = new UploadedFile($path, 'pt-results.csv', 'text/csv', null, true);

        $this->actingAs($user)
            ->post(route('proficiency_tests.results.import', $programme), [
                'file' => $file,
            ])
            ->assertRedirect(route('proficiency_tests.show', $programme));

        $programme->refresh();

        $this->assertSame('qa@example.test', $programme->participants[0]['contact']);
        $this->assertSame('submitted', $programme->participants[0]['status']);
        $this->assertSame(1, $programme->resultCount());
        $this->assertSame('questionable', $programme->participant_results[0]['results'][0]['outcome']);
        $this->assertSame(1, $programme->performance_summary['questionable']);

        @unlink($path);
    }

    public function test_invalid_or_stale_result_grids_do_not_erase_previous_evidence(): void
    {
        Notification::fake();
        $operator = $this->verifiedAdmin();
        $round = $this->programme($this->labIdFor($operator), 'Ronda A');
        $round->update(['notes' => 'Primeira versão', 'participants' => [['code' => 'A']], 'parameters' => [['code' => 'X']]]);
        $url = route('proficiency_tests.results.update', $round);
        $version = $round->refresh()->revision();
        $row = ['code' => 'A', 'results' => [['parameter_code' => 'X', 'value' => 0, 'z_score' => 0]]];
        $this->actingAs($operator);
        foreach ([
            ['participants' => [['name' => 'Alpha'], ['code' => 'alpha']]],
            ['parameters' => [[]]],
            ['participant_results' => [$row, $row]],
            ['participant_results' => [['code' => 'B', 'results' => []]]],
            ['participant_results' => [['code' => 'A', 'results' => [['parameter_code' => 'Y']]]]],
            ['participant_results' => [['code' => 'A', 'results' => [['parameter_code' => 'X', 'value' => []]]]]],
            ['participant_results' => [['code' => 'A', 'results' => [['parameter_code' => 'X', 'outcome' => 'invalid']]]]],
            ['participant_results' => 'not a list'],
            ['results' => 'bad json'],
        ] as $invalid) {
            $this->putJson($url, $invalid)->assertUnprocessable();
            $this->assertSame($version, $round->refresh()->revision());
        }
        $this->put($url, ['notes' => 'Sem versão'], ['X-Inertia' => 'true'])->assertSessionHasErrors('revision');
        $this->put($url, ['revision' => $version, 'participant_results' => [$row], 'z_score' => 0])->assertSessionHasNoErrors();
        $this->assertSame('Primeira versão', $round->refresh()->notes);
        $this->assertSame(0, $round->participant_results[0]['results'][0]['value']);
        $this->assertSame(1, $round->performance_summary['satisfactory']);
        $this->put($url, ['revision' => $version, 'participant_results' => []])->assertSessionHasErrors('revision');
        $this->put($url, ['notes' => null])->assertSessionHasNoErrors();
        $this->assertNull($round->refresh()->notes);
        $this->assertSame(1, $round->resultCount());
        $logs = ISOActivityLog::withoutGlobalScopes()->where('subject_type', $round->getMorphClass())
            ->where('subject_id', $round->id)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame('Primeira versão', $logs->first()->attribute_changes['old']['notes']);
        $this->assertSame($operator->id, $logs->last()->causer_id);
        $this->assertSame('results', $logs->last()->event);
        activity()->disableLogging();
        $this->put($url, ['notes' => 'Sem evidência'])->assertSessionHasErrors('history');
        $this->deleteJson(route('proficiency_tests.destroy'), ['recordIds' => [$round->id]])->assertMethodNotAllowed();
        $this->post(route('proficiency_tests.destroy'), ['recordIds' => [$round->id]])->assertSessionHasErrors('history');
        $this->assertFalse($round->refresh()->trashed());
        $this->assertNull($round->notes);
        activity()->enableLogging();
    }

    public function test_partial_import_preserves_other_results_and_legacy_codes_and_rejects_ambiguous_rows(): void
    {
        Notification::fake();
        $operator = $this->verifiedAdmin();
        $round = $this->programme($this->labIdFor($operator), 'Ronda B');
        $round->update([
            'participants' => [['code' => '01', 'name' => 'Alfa'], ['code' => 'B', 'name' => 'Beta']],
            'parameters' => [['code' => 'X'], ['code' => 'Y']],
            'participant_results' => [
                ['code' => '01', 'results' => [['parameter_code' => 'X', 'value' => '1', 'notes' => 'Conservar'], ['parameter_code' => 'Y', 'value' => 0]]],
                ['code' => 'B', 'results' => [['parameter_code' => 'X', 'value' => '2']]],
            ],
        ]);
        $version = $round->refresh()->revision();
        $url = route('proficiency_tests.results.import', $round);
        $csv = fn (string $text): UploadedFile => UploadedFile::fake()->createWithContent('ronda.csv', "participant_code,parameter_code,value,z_score\n".$text);
        $this->actingAs($operator);
        foreach (['', '01,,5,0', '01,X,5,texto', "01,X,5,0\n01,X,7,2"] as $invalid) {
            $this->post($url, ['file' => $csv($invalid)])->assertSessionHasErrors('file');
            $this->assertSame($version, $round->refresh()->revision());
        }
        Notification::assertNothingSent();
        $this->post($url, ['revision' => $version, 'file' => $csv('01,X,3,0')])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertCount(2, $round->refresh()->participants);
        $this->assertSame(3, $round->resultCount());
        $this->assertSame('01', $round->participants[0]['code']);
        $this->assertSame('Alfa', $round->participants[0]['name']);
        $this->assertSame('3', $round->participant_results[0]['results'][0]['value']);
        $this->assertSame('Conservar', $round->participant_results[0]['results'][0]['notes']);
        $this->assertSame(0, $round->participant_results[0]['results'][1]['value']);
        $this->assertSame('2', $round->participant_results[1]['results'][0]['value']);
        $this->post($url, ['revision' => $version, 'file' => $csv('01,X,4,0')])->assertSessionHasErrors('revision');
        $this->assertSame('3', $round->refresh()->participant_results[0]['results'][0]['value']);
    }

    public function test_an_exported_workbook_round_trip_keeps_sparse_results_zero_and_leading_zeroes(): void
    {
        Notification::fake();
        $admin = $this->verifiedAdmin();
        $round = $this->programme($this->labIdFor($admin), 'Ronda parcial');
        $round->update([
            'participants' => [['code' => '0001'], ['code' => '0002']],
            'parameters' => [['code' => '010', 'unit' => 'm', 'assigned_value' => 4], ['code' => '020']],
            'participant_results' => [[
                'code' => '0001',
                'results' => [[
                    'parameter_code' => '010', 'value' => 0, 'z_score' => 0,
                    'unit' => null, 'assigned_value' => null, 'notes' => 'Confirmado',
                ]],
            ]],
        ]);
        $binary = Excel::raw(new ProficiencyTestResultsTemplateExport($round), \Maatwebsite\Excel\Excel::XLSX);
        $this->actingAs($admin)->post(route('proficiency_tests.results.import', $round), [
            'file' => UploadedFile::fake()->createWithContent('programa.xlsx', $binary),
            'revision' => $round->refresh()->revision(),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, $round->refresh()->resultCount());
        $this->assertSame(['0001', '0002'], array_column($round->participants, 'code'));
        $this->assertSame(['010', '020'], array_column($round->parameters, 'code'));
        $result = $round->participant_results[0]['results'][0];
        $this->assertSame('010', $result['parameter_code']);
        $this->assertSame('0', $result['value']);
        $this->assertSame('0', $result['z_score']);
        $this->assertNull($result['assigned_value']);
        $this->assertNull($result['unit']);
        $this->assertSame('Confirmado', $result['notes']);
    }

    public function test_spreadsheet_rows_cannot_silently_change_identities_or_import_empty_results(): void
    {
        Notification::fake();
        $admin = $this->verifiedAdmin();
        $round = $this->programme($this->labIdFor($admin), 'Ronda com códigos');
        $version = $round->refresh()->revision();
        $url = route('proficiency_tests.results.import', $round);
        $this->actingAs($admin);
        foreach ([
            "participant_code,participant_name,parameter_code,value\n01,Alfa,X,1\n01,Beta,Y,2",
            "participant_code,parameter_code,parameter_name,value\n01,X,Altura,1\n02,X,Largura,2",
            "participant_code,parameter_code,outcome\n01,X,pending",
            "participant_code,parameter_code,valeu\n01,X,1",
        ] as $csv) {
            $this->post($url, ['file' => UploadedFile::fake()->createWithContent('programa.csv', $csv)])
                ->assertSessionHasErrors('file');
            $this->assertSame($version, $round->refresh()->revision());
        }
        Notification::assertNothingSent();
    }

    public function test_deadline_reminders_respect_submission_priority_including_the_whole_local_day(): void
    {
        Notification::fake();
        $this->travelTo(now()->setTime(23, 59, 59));
        $admin = $this->verifiedAdmin();
        $lab = $this->labIdFor($admin);

        foreach ([-1 => 'overdue', 0 => 'due_soon', 14 => 'due_soon', 15 => 'on_track'] as $days => $expected) {
            $round = $this->programme($lab, 'Prazo '.$days);
            $round->update([
                'scheduled_at' => today()->addDays($days === 15 ? -1 : 30),
                'submission_deadline_at' => today()->addDays($days),
            ]);
            $this->assertSame($expected, $round->refresh()->deadlineState());
        }
        $closed = $this->programme($lab, 'Concluída', 'closed');
        $this->assertSame('closed', $closed->deadlineState());
        app(CheckProficiencyTestDeadlines::class)->handle(app(ProficiencyTestNotifier::class));
        Notification::assertSentToTimes($admin, OperationalNotification::class, 3);
        foreach ([-1, 0, 14] as $days) {
            Notification::assertSentTo($admin, OperationalNotification::class,
                fn (OperationalNotification $notification): bool => $notification->payload['context']['document_number'] === 'Prazo '.$days
                    && str_contains($notification->payload['context']['detail'], $days < 0 ? 'ultrapassou' : 'até '.today()->addDays($days)->format('d/m/Y')));
        }
    }

    public function test_proficiency_deadline_job_sends_due_soon_and_overdue_reminders(): void
    {
        Notification::fake();

        $user = $this->verifiedAdmin();

        $dueSoon = ProficiencyTest::query()->create([
            'lab_id' => $this->labIdFor($user),
            'name' => 'PT Due Soon',
            'scheme_type' => 'proficiency',
            'provider_name' => 'External Provider',
            'round_reference' => 'PT-DUE-SOON',
            'status' => 'planned',
            'date' => now()->addDays(7)->toDateString(),
            'scheduled_at' => now()->addDays(7)->toDateString(),
            'outcome' => 'pending',
            'results' => [],
        ]);

        $overdue = ProficiencyTest::query()->create([
            'lab_id' => $this->labIdFor($user),
            'name' => 'PT Overdue',
            'scheme_type' => 'interlaboratory',
            'provider_name' => 'External Provider',
            'round_reference' => 'PT-OVERDUE',
            'status' => 'in_progress',
            'date' => now()->subDays(2)->toDateString(),
            'scheduled_at' => now()->subDays(2)->toDateString(),
            'outcome' => 'pending',
            'results' => [],
        ]);

        app(CheckProficiencyTestDeadlines::class)->handle(app(ProficiencyTestNotifier::class));

        Notification::assertSentTo(
            $user,
            OperationalNotification::class,
            fn (OperationalNotification $notification): bool => $notification->payload['key'] === 'quality.proficiency_test.updated'
                && $notification->payload['context']['document_number'] === $dueSoon->round_reference
        );

        Notification::assertSentTo(
            $user,
            OperationalNotification::class,
            fn (OperationalNotification $notification): bool => $notification->payload['key'] === 'quality.proficiency_test.updated'
                && $notification->payload['context']['document_number'] === $overdue->round_reference
        );
    }

    public function test_programme_links_open_the_requested_editor_and_selection_totals_span_all_pages(): void
    {
        $admin = $this->verifiedAdmin();
        $lab = $this->labIdFor($admin);
        $first = $this->programme($lab, 'Ronda 0');
        foreach (range(1, 11) as $number) {
            $this->programme($lab, 'Ronda '.$number);
        }
        $this->programme($lab, 'Final', 'closed');
        $this->actingAs($admin)
            ->get(route('proficiency_tests.index'))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 10)
                ->where('record.meta.total', 13)->where('charts.status.series.0', 12)
                ->where('summary.attention', 12)->where('summary.closed', 1)->where('editor', null));

        $this->get(route('proficiency_tests.index', ['search' => '0']))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 2)
                ->where('charts.status.series.0', 2)->where('summary.closed', 0)->where('summary.attention', 2));
        $this->get(route('proficiency_tests.index', ['status' => 'closed']))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 1)
                ->where('charts.status.series.0', 0)->where('charts.status.series.4', 1)
                ->where('summary.closed', 1)->where('summary.attention', 0));
        $this->get(route('proficiency_tests.create'))
            ->assertInertia(fn (Assert $page) => $page->where('editor.id', null));
        $this->get(route('proficiency_tests.edit', $first))
            ->assertInertia(fn (Assert $page) => $page->where('editor.id', $first->id)
                ->where('editor.revision', $first->refresh()->revision())->has('record.data', 10));
    }

    public function test_proficiency_listing_charts_and_record_routes_are_lab_private(): void
    {
        $admin = $this->verifiedAdmin();
        $own = $this->programme($this->labIdFor($admin), 'Own PT Round');
        $foreign = $this->programme(VAPLab::factory()->create()->id, 'Foreign PT Round', 'completed');

        $this->actingAs($admin)
            ->get(route('proficiency_tests.index'))
            ->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProficiencyTest/Index')
                ->has('record.data', 1)
                ->where('record.data.0.id', $own->id)
                ->where('charts.status.series.0', 1)
                ->where('charts.status.series.2', 0)
            );

        $this->get(route('proficiency_tests.index', ['search' => $foreign->name]))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 0));

        $this->get(route('proficiency_tests.show', $foreign))->assertNotFound();
        $this->get(route('proficiency_tests.edit', $foreign))->assertNotFound();
        $this->get(route('proficiency_tests.results.template', $foreign))->assertNotFound();
        $this->put(route('proficiency_tests.update', $foreign), $this->minimalPayload('Changed PT Round'))->assertNotFound();
        $this->put(route('proficiency_tests.results.update', $foreign), [])->assertNotFound();
        $this->post(route('proficiency_tests.results.import', $foreign), [])->assertNotFound();

        $this->assertSame('Foreign PT Round', $foreign->fresh()->name);
    }

    public function test_bulk_archive_and_restore_reject_cross_lab_ids_without_partial_changes(): void
    {
        $admin = $this->verifiedAdmin();
        $own = $this->programme($this->labIdFor($admin), 'Own Bulk Round');
        $foreign = $this->programme(VAPLab::factory()->create()->id, 'Foreign Bulk Round');

        $this->actingAs($admin)
            ->post(route('proficiency_tests.destroy'), ['recordIds' => [$own->id, $foreign->id]])
            ->assertNotFound();

        $this->assertNull($own->fresh()->deleted_at);
        $this->assertNull($foreign->fresh()->deleted_at);

        $this->get(route('proficiency_tests.destroy', ['recordIds' => [$own->id]]))->assertMethodNotAllowed();
        $this->assertNull($own->fresh()->deleted_at);

        $this->post(route('proficiency_tests.destroy'), ['recordIds' => [$own->id]])->assertRedirect();
        $this->assertNotNull($own->fresh()->deleted_at);
        $this->get(route('proficiency_tests.index', ['filter' => 'trashed']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('record.data', 1)
                ->where('record.data.0.id', $own->id)
            );

        $foreign->delete();
        $this->post(route('proficiency_tests.restore'), ['recordIds' => [$own->id, $foreign->id]])->assertNotFound();
        $this->assertNotNull($own->fresh()->deleted_at);
        $this->assertNotNull($foreign->fresh()->deleted_at);

        $this->post(route('proficiency_tests.restore'), ['recordIds' => [$own->id]])->assertRedirect();
        $this->assertNull($own->fresh()->deleted_at);
        $this->get(route('proficiency_tests.index', ['filter' => 'trashed']))
            ->assertInertia(fn (Assert $page) => $page->has('record.data', 0));
    }

    public function test_proficiency_names_are_unique_per_lab_and_owner_cannot_be_forged(): void
    {
        Notification::fake();
        $admin = $this->verifiedAdmin();
        $ownLabId = $this->labIdFor($admin);
        $otherLab = VAPLab::factory()->create();
        $otherAdmin = User::factory()->create(['is_active' => true]);
        $otherAdmin->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $otherLab->id, 'user_id' => $otherAdmin->id]);

        $this->actingAs($admin)
            ->post(route('proficiency_tests.store'), $this->minimalPayload('Shared Round Name'))
            ->assertRedirect();

        $this->post(route('proficiency_tests.store'), $this->minimalPayload('Shared Round Name'))
            ->assertSessionHasErrors('name');

        $this->post(route('proficiency_tests.store'), [
            ...$this->minimalPayload('Forged Owner'),
            'lab_id' => $otherLab->id,
        ])->assertSessionHasErrors('lab_id');

        $this->withSession(['active_lab_id' => $otherLab->id]);
        $this->actingAs($otherAdmin)
            ->post(route('proficiency_tests.store'), $this->minimalPayload('Shared Round Name'))
            ->assertRedirect();

        $this->assertSame(1, ProficiencyTest::query()->where('lab_id', $ownLabId)->where('name', 'Shared Round Name')->count());
        $this->assertSame(1, ProficiencyTest::query()->where('lab_id', $otherLab->id)->where('name', 'Shared Round Name')->count());
        $this->assertFalse(ProficiencyTest::query()->where('name', 'Forged Owner')->exists());
    }

    public function test_proficiency_alerts_only_reach_members_of_the_owning_lab(): void
    {
        Notification::fake();
        $admin = $this->verifiedAdmin();
        $otherLab = VAPLab::factory()->create();
        $otherAdmin = User::factory()->create(['is_active' => true]);
        $otherAdmin->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $otherLab->id, 'user_id' => $otherAdmin->id]);

        $test = $this->programme($this->labIdFor($admin), 'Private Alert Round');
        app(ProficiencyTestNotifier::class)->notifyCreated($test);

        Notification::assertSentTo($admin, OperationalNotification::class);
        Notification::assertNotSentTo($otherAdmin, OperationalNotification::class);
    }
}
