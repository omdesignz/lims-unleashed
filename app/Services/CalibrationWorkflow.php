<?php

namespace App\Services;

use App\Actions\HandleCalibrationTraceIssue;
use App\Actions\RecordEquipmentCalibration;
use App\Models\CalibrationCertificate;
use App\Models\CalibrationInstrument;
use App\Models\CalibrationJob;
use App\Models\CalibrationStandard;
use App\Models\InventoryItem;
use App\Models\User;
use App\Settings\GeneralSettings;
use App\Support\CalibrationCertificateDocument;
use App\Support\CalibrationEngine;
use App\Support\CalibrationReferences;
use App\Support\ControlledDocument;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The steps of a calibration job. Every step locks the job, checks that the person saw its
 * latest version, and leaves a line in its history.
 */
final class CalibrationWorkflow
{
    /** Words for what the engine could not work out, for the person who has to fix it. */
    public const ISSUES = [
        'no_standard' => 'falta o padrão',
        'outside_standard' => 'o padrão não tem valor certificado para este ponto',
        'few_readings' => 'menos leituras do que o procedimento pede',
        'missing_repeatability' => 'falta a repetibilidade',
        'missing_resolution' => 'falta a resolução do instrumento',
        'missing_eccentricity' => 'falta o ensaio de excentricidade',
        'missing_hysteresis' => 'faltam leituras a subir e a descer',
        'missing_fixed' => 'uma contribuição do procedimento não tem valor',
    ];

    public function __construct(
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly RecordEquipmentCalibration $equipment,
        private readonly GeneralSettings $settings,
    ) {}

    /** @param array<string, mixed> $data */
    public function open(User $actor, int $labId, CalibrationInstrument $instrument, array $data): CalibrationJob
    {
        return DB::transaction(function () use ($actor, $labId, $instrument, $data): CalibrationJob {
            DB::table('labs')->where('id', $labId)->lockForUpdate()->first();
            $instrument = CalibrationInstrument::query()->where('lab_id', $labId)->where('status', 'active')->lockForUpdate()->findOrFail($instrument->id);
            $job = CalibrationJob::query()->create([
                ...$data,
                'lab_id' => $labId,
                'number' => $this->nextNumber('calibration_jobs', 'OC', $labId),
                'calibration_instrument_id' => $instrument->id,
                'customer_id' => $instrument->customer_id,
                'status' => CalibrationJob::RECEIVED,
                'created_by_id' => $actor->id,
            ]);
            if ($instrument->inventory_item_id) {
                app(EquipmentServiceHistory::class)->receive($job, $instrument->inventory_item_id, $actor);
            }
            if ($instrument->calibration_procedure_id === null) {
                $instrument->update(['calibration_procedure_id' => $job->calibration_procedure_id]);
            }
            $this->log($job, $actor, 'opened', 'Recebeu o instrumento');

            return $job->refresh();
        });
    }

    /** The laboratory's own number for an instrument that comes in without one. */
    public function nextInstrumentCode(int $labId): string
    {
        DB::table('labs')->where('id', $labId)->lockForUpdate()->first();
        $last = DB::table('calibration_instruments')->where('lab_id', $labId)->whereRaw("code ~ '^INS-[0-9]{1,9}$'")
            ->selectRaw("max(split_part(code, '-', 2)::int) as last")->value('last');

        return 'INS-'.str_pad((string) ((int) $last + 1), 4, '0', STR_PAD_LEFT);
    }

    /** Changes to the order itself (dates, customer reference, who does it). @param array<string, mixed> $data */
    public function plan(User $actor, CalibrationJob $job, int $revision, array $data): CalibrationJob
    {
        return $this->step($job, $revision, CalibrationJob::OPEN, function (CalibrationJob $job) use ($actor, $data): void {
            abort_if($job->measurements !== null && (int) ($data['calibration_procedure_id'] ?? $job->calibration_procedure_id) !== (int) $job->calibration_procedure_id, 422,
                'As medições já começaram com este procedimento.');
            $job->fill($data);
            $changed = $job->getDirty();
            $job->save();
            if ($changed !== []) {
                $this->log($job, $actor, 'planned', 'Alterou a ordem');
            }
        });
    }

    /**
     * Keeps what was measured so far. The procedure and the instrument are frozen with the
     * first reading, so a later change to either does not rewrite work already done.
     *
     * @param  array<string, mixed>  $data
     */
    public function record(User $actor, CalibrationJob $job, int $revision, array $data): CalibrationJob
    {
        return $this->step($job, $revision, [CalibrationJob::RECEIVED, CalibrationJob::MEASURING], function (CalibrationJob $job) use ($actor, $data): void {
            $started = $job->status === CalibrationJob::RECEIVED;
            $job->procedure_snapshot ??= $job->procedure->snapshot();
            $job->instrument_snapshot ??= $job->instrument->snapshot();
            $versions = Arr::pull($data, 'reference_versions');
            $job->fill([...$data, 'status' => CalibrationJob::MEASURING, 'measured_by_id' => $actor->id]);
            $job->technician_id ??= $actor->id;
            $references = $this->currentReferences($job);
            if ($references->count() !== count($this->referenceIds($job))
                || ($versions !== null && $references->contains(fn (array $ref): bool => ($versions[$ref['id']] ?? null) !== $ref['version']))) {
                throw ValidationException::withMessages(['reference_versions' => 'Os certificados mudaram. Actualize os padrões para a data da medição e confirme os valores.']);
            }
            $job->reference_snapshot = $references->values()->all();
            $job->results = $this->evaluate($job);
            $job->save();
            $this->syncStandards($job);
            if ($started) {
                $this->log($job, $actor, 'started', 'Começou as medições');
            }
        });
    }

    public function submit(User $actor, CalibrationJob $job, int $revision): CalibrationJob
    {
        return $this->step($job, $revision, [CalibrationJob::MEASURING], function (CalibrationJob $job) use ($actor): void {
            $job->results = $this->evaluate($job);
            $this->failWith('measurements', $this->missing($job));
            $job->fill(['status' => CalibrationJob::REVIEW, 'submitted_at' => now(), 'measured_by_id' => $job->measured_by_id ?? $actor->id])->save();
            $this->log($job, $actor, 'submitted', 'Entregou para revisão');
        });
    }

    public function returnToBench(User $actor, CalibrationJob $job, int $revision, string $reason): CalibrationJob
    {
        return $this->step($job, $revision, [CalibrationJob::REVIEW], function (CalibrationJob $job) use ($actor, $reason): void {
            $job->fill(['status' => CalibrationJob::MEASURING, 'review_notes' => $reason, 'submitted_at' => null])->save();
            $this->log($job, $actor, 'returned', 'Devolveu para correcção', $reason);
        });
    }

    /** Issues the certificate, or the version that replaces the one being corrected. */
    public function issue(User $actor, CalibrationJob $job, int $revision): CalibrationJob
    {
        return $this->step($job, $revision, [CalibrationJob::REVIEW], function (CalibrationJob $job) use ($actor): void {
            $job->results = $this->evaluate($job);
            $this->failWith('certificate', [...$this->missing($job), ...($this->ownWork($actor, $job) ? ['Quem mediu não aprova o próprio trabalho. Peça a revisão a outra pessoa autorizada.'] : [])]);

            $replaced = $job->certificates()->where('status', 'issued')->lockForUpdate()->first();
            $first = $job->certificates()->orderBy('version')->first();
            $number = $first?->number ?? $this->nextNumber('calibration_certificates', 'CAL', (int) $job->lab_id);
            $version = $first === null ? 0 : (int) $job->certificates()->max('version') + 1;
            $issuedAt = now();
            $payload = $this->payload($job, $actor, $issuedAt->toDateString(), $first, $replaced);

            $certificate = CalibrationCertificate::query()->create([
                'lab_id' => $job->lab_id, 'calibration_job_id' => $job->id, 'replaces_id' => $replaced?->id,
                'number' => $version === 0 ? $number : $number.'-R'.$version, 'version' => $version, 'status' => 'issued',
                'payload' => $payload, 'content_hash' => CalibrationCertificate::hashOf($payload),
                'verification_code' => Str::lower(Str::random(32)),
                'amendment_reason' => $replaced === null ? null : $job->amendment_reason,
                'issued_at' => $issuedAt, 'issued_by_id' => $actor->id,
            ]);
            app(CalibrationTraceUsage::class)->issued($certificate);
            $replaced?->update(['status' => 'replaced']);
            if ($replaced) {
                app(HandleCalibrationTraceIssue::class)->sourceInvalidated($replaced, $actor);
            }
            $job->fill(['status' => CalibrationJob::ISSUED, 'review_notes' => null, 'amendment_reason' => null])->save();
            $this->log($job, $actor, 'issued', $replaced === null ? 'Emitiu o certificado' : 'Emitiu o certificado corrigido', $certificate->number);
            $this->updateEquipment($actor, $job, $certificate);
        });
    }

    /** Reopens the job. The previous issue and any holds stay in force until replacement or withdrawal. */
    public function amend(User $actor, CalibrationJob $job, int $revision, string $reason): CalibrationJob
    {
        return $this->step($job, $revision, [CalibrationJob::ISSUED, CalibrationJob::DELIVERED], function (CalibrationJob $job) use ($actor, $reason): void {
            $job->fill(['status' => CalibrationJob::MEASURING, 'amendment_reason' => $reason, 'submitted_at' => null, 'delivered_at' => null, 'delivered_to' => null])->save();
            $this->log($job, $actor, 'amending', 'Reabriu para corrigir o certificado', $reason);
        });
    }

    public function deliver(User $actor, CalibrationJob $job, int $revision, string $receiver): CalibrationJob
    {
        return $this->step($job, $revision, [CalibrationJob::ISSUED], function (CalibrationJob $job) use ($actor, $receiver): void {
            if ($job->certificates()->where('status', 'issued')->whereKey(CalibrationTraceability::heldCertificates($job->lab_id))->exists()) {
                throw ValidationException::withMessages(['certificate' => 'A entrega está suspensa até à conclusão da análise de rastreabilidade.']);
            }
            $job->fill(['status' => CalibrationJob::DELIVERED, 'delivered_at' => now(), 'delivered_to' => $receiver])->save();
            $this->log($job, $actor, 'delivered', 'Entregou o instrumento', $receiver);
        });
    }

    public function cancel(User $actor, CalibrationJob $job, int $revision, string $reason): CalibrationJob
    {
        return $this->step($job, $revision, CalibrationJob::OPEN, function (CalibrationJob $job) use ($actor, $reason): void {
            $this->failWith('reason', $job->certificates()->exists() ? ['Esta ordem já tem um certificado emitido. Corrija o certificado em vez de a cancelar.'] : []);
            $job->fill(['status' => CalibrationJob::CANCELLED, 'cancel_reason' => $reason])->save();
            app(EquipmentServiceHistory::class)->cancel($job, $actor, $reason);
            $this->log($job, $actor, 'cancelled', 'Cancelou a ordem', $reason);
        });
    }

    /** Withdraws a certificate that must not be used, without issuing another one. */
    public function void(User $actor, CalibrationJob $job, int $revision, string $reason): CalibrationJob
    {
        return $this->step($job, $revision, [CalibrationJob::ISSUED, CalibrationJob::DELIVERED, CalibrationJob::MEASURING, CalibrationJob::REVIEW], function (CalibrationJob $job) use ($actor, $reason): void {
            $certificate = $job->certificates()->where('status', 'issued')->lockForUpdate()->first();
            if (! $certificate || (in_array($job->status, CalibrationJob::OPEN, true) && ! $job->amendment_reason)) {
                throw ValidationException::withMessages(['certificate' => 'Não há um certificado emitido para anular nesta ordem.']);
            }
            $certificate->update(['status' => 'voided', 'voided_at' => now(), 'void_reason' => $reason]);
            app(HandleCalibrationTraceIssue::class)->sourceInvalidated($certificate, $actor);
            app(EquipmentServiceHistory::class)->voided($certificate, $actor, (int) $job->lab_id);
            $job->fill(['status' => CalibrationJob::CANCELLED, 'cancel_reason' => $reason, 'amendment_reason' => null])->save();
            $this->log($job, $actor, 'voided', 'Anulou o certificado '.$certificate->number, $reason);
        });
    }

    /** Someone else in the laboratory could approve, so the person who measured must not. */
    public function ownWork(User $actor, CalibrationJob $job): bool
    {
        return (int) $job->measured_by_id === (int) $actor->id
            && $this->ownership->eligibleUsers((int) $job->lab_id)->whereKeyNot($actor->id)->get()
                ->contains(fn (User $user): bool => $user->can('approve_calibrations'));
    }

    /** @return array{as_found: ?array<string, mixed>, as_left: ?array<string, mixed>} */
    public function evaluate(CalibrationJob $job): array
    {
        $standards = $this->standardsOf($job)->all();
        $procedure = $job->procedure_snapshot ?? $job->procedure->snapshot();
        if (! $job->conformity_requested) {
            $procedure['configuration']['decision_rule'] = 'none';
        }
        $instrument = $job->instrument_snapshot ?? $job->instrument->snapshot();

        return collect(['as_found', 'as_left'])->mapWithKeys(fn (string $run): array => [$run => empty($job->measurements[$run]['points']) ? null
            : CalibrationEngine::evaluate($procedure, $instrument, $job->measurements[$run], $standards)])->all();
    }

    /**
     * What still keeps the work from being handed in.
     *
     * @return list<string>
     */
    public function missing(CalibrationJob $job): array
    {
        $configuration = $job->procedure_snapshot['configuration'] ?? $job->procedure->configuration;
        $missing = [];
        $deviates = false;

        if ($job->calibrated_at === null) {
            $missing[] = 'Indique a data da calibração.';
        } elseif ($job->calibrated_at->isFuture() || $job->calibrated_at->lt($job->received_at)) {
            $missing[] = 'A data da calibração tem de ficar entre a recepção e hoje.';
        }

        $used = $this->standardsOf($job);
        $current = $this->currentReferences($job);
        $changed = $job->reference_snapshot === null
            ? $job->standardCertificates()->pluck('calibration_standard_certificates.id')->sort()->values()->all() !== $current->pluck('certificate.id')->filter()->sort()->values()->all()
            : $used->pluck('version', 'id')->sortKeys()->all() !== $current->pluck('version', 'id')->sortKeys()->all();
        if ($changed || $current->count() !== count($this->referenceIds($job))) {
            $missing[] = 'As referências mudaram desde a medição. Confirme a cadeia e guarde novamente a folha antes da revisão.';
        }
        if ($job->instrument->inventory_item_id && CalibrationStandard::where('lab_id', $job->lab_id)->where('inventory_item_id', $job->instrument->inventory_item_id)
            ->whereKey($used->pluck('chain')->collapse()->pluck('standard_id'))->exists()) {
            $missing[] = 'O equipamento em calibração não pode fazer parte da sua própria cadeia de referência.';
        }
        foreach ($current->whereNotNull('problem') as $standard) {
            $missing[] = "O padrão {$standard['code']} não pode ser usado: {$standard['problem']}.";
        }
        $instrumentUnit = $job->instrument_snapshot['unit'] ?? $job->instrument->unit;
        if (($job->procedure_snapshot['model'] ?? $job->procedure->model) !== CalibrationEngine::MEASURE) {
            foreach ($used->where('unit', '!=', $instrumentUnit) as $standard) {
                $missing[] = "O padrão {$standard['code']} está em {$standard['unit']} e o instrumento em {$instrumentUnit}.";
            }
        }

        $runs = $job->adjusted ? ['as_found' => 'antes do ajuste', 'as_left' => 'depois do ajuste'] : ['as_found' => null];
        foreach ($runs as $run => $name) {
            $points = $job->results[$run]['points'] ?? [];
            $suffix = $name === null ? '' : ' '.$name;
            if ($points === []) {
                $missing[] = "Faltam as medições{$suffix}.";
            }
            foreach ($points as $point) {
                $label = 'Ponto '.ControlledDocument::NOT_RECORDED;
                if ($point['nominal'] !== null) {
                    $label = 'Ponto '.str_replace('.', ',', (string) (float) $point['nominal']).$suffix;
                }
                if ($point['error'] === null && ! array_diff($point['issues'], ['few_readings'])) {
                    $missing[] = "{$label}: sem leituras.";
                }
                foreach ($point['issues'] as $issue) {
                    if ($issue === 'few_readings') {
                        $deviates = true;
                    } else {
                        $missing[] = "{$label}: ".(self::ISSUES[$issue] ?? $issue).'.';
                    }
                }
            }
        }
        if ($job->adjusted && blank($job->adjustment_notes)) {
            $missing[] = 'Diga que ajuste foi feito.';
        }

        $outside = self::outsideEnvironment($configuration['environment'] ?? [], $job->environment ?? []);
        if ($outside === null) {
            $missing[] = 'Registe a temperatura e a humidade durante a calibração.';
        }
        if (($deviates || $outside) && blank($job->deviation_notes)) {
            $missing[] = $outside
                ? 'As condições ambientais saíram dos limites do procedimento. Justifique o desvio.'
                : 'Há pontos com menos leituras do que o procedimento pede. Justifique o desvio.';
        }

        return array_values(array_unique($missing));
    }

    /**
     * Whether the room left the limits of the procedure; null when a limited quantity was not recorded.
     *
     * @param  array<string, mixed>  $limits
     * @param  array<string, mixed>  $environment
     */
    public static function outsideEnvironment(array $limits, array $environment): ?bool
    {
        $outside = false;
        foreach (['temperature', 'humidity'] as $quantity) {
            $low = CalibrationEngine::number($limits[$quantity.'_min'] ?? null);
            $high = CalibrationEngine::number($limits[$quantity.'_max'] ?? null);
            if ($low === null && $high === null) {
                continue;
            }
            $readings = array_filter([
                CalibrationEngine::number($environment[$quantity.'_start'] ?? null), CalibrationEngine::number($environment[$quantity.'_end'] ?? null),
            ], fn (?float $value): bool => $value !== null);
            if ($readings === []) {
                return null;
            }
            $outside = $outside || ($low !== null && min($readings) < $low) || ($high !== null && max($readings) > $high);
        }

        return $outside;
    }

    /** @return Collection<int, array<string, mixed>> the standards the measurements name, as they stood that day */
    public function standardsOf(CalibrationJob $job): Collection
    {
        if ($job->reference_snapshot !== null) {
            return collect($job->reference_snapshot)->keyBy('id');
        }

        return $this->currentReferences($job);
    }

    /** @return Collection<int,array<string,mixed>> */
    private function currentReferences(CalibrationJob $job): Collection
    {
        return CalibrationReferences::on((int) $job->lab_id, CarbonImmutable::parse($job->calibrated_at ?? today()), only: $this->referenceIds($job));
    }

    /** @return list<int> */
    private function referenceIds(CalibrationJob $job): array
    {
        return collect($job->measurements ?? [])->flatMap(fn (?array $run): array => collect($run['points'] ?? [])
            ->flatMap(fn (array $point): array => array_column($point['references'] ?? [], 'standard_id'))->all())
            ->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    private function syncStandards(CalibrationJob $job): void
    {
        $references = $this->standardsOf($job);
        $job->standardCertificates()->sync($references->pluck('certificate.id')->concat($references->pluck('drift_source.id'))->filter()->unique()->all());
    }

    /** Everything the certificate says, frozen. @return array<string, mixed> */
    private function payload(CalibrationJob $job, User $actor, string $issuedAt, ?CalibrationCertificate $first, ?CalibrationCertificate $replaced): array
    {
        $job->loadMissing(['customer.main_warehouse', 'measuredBy:id,name', 'instrument']);
        $procedure = $job->procedure_snapshot;
        $configuration = $procedure['configuration'];
        $results = $job->results;
        $final = $job->adjusted ? $results['as_left'] : $results['as_found'];
        $interval = $job->interval_agreed ? $job->instrument->interval_months : null;

        return [
            'laboratory' => [
                'name' => ControlledDocument::laboratoryName($this->settings),
                'address' => ControlledDocument::laboratoryAddress($this->settings),
                // Only a procedure inside the accredited scope may carry the accreditation.
                'accreditation' => ($configuration['accredited'] ?? false) ? ControlledDocument::accreditation($this->settings) : null,
                'outside_accreditation' => ! ($configuration['accredited'] ?? false) && ControlledDocument::accreditation($this->settings) !== null,
            ],
            'customer' => $job->customer === null ? null : [
                'name' => $job->customer->name, 'address' => $job->customer->main_warehouse?->address,
            ],
            'instrument' => $job->instrument_snapshot,
            'job' => [
                ...$job->only(['number', 'site', 'site_address', 'customer_reference', 'condition_notes', 'adjusted', 'adjustment_notes', 'remarks', 'deviation_notes', 'environment', 'conformity_requested']),
                'received_at' => $job->received_at->toDateString(), 'calibrated_at' => $job->calibrated_at->toDateString(),
            ],
            'procedure' => [
                ...Arr::except($procedure, ['configuration']),
                'decision_rule' => $job->conformity_requested ? ($configuration['decision_rule'] ?? 'none') : 'none',
                'cmc' => $configuration['cmc'] ?? null, 'directions' => $configuration['directions'] ?? 'up',
                'conversion_factor' => $configuration['conversion_factor'] ?? null,
            ],
            'standards' => $this->standardsOf($job)->map(fn (array $standard): array => [
                ...Arr::only($standard, ['code', 'name', 'serial_number', 'unit', 'chain', 'coverage_factor', 'values', 'drift_source']), 'certificate' => $standard['certificate'],
            ])->values()->all(),
            'results' => $results,
            'conformity' => $final['conformity'] ?? null,
            'next_calibration_at' => $interval ? CarbonImmutable::parse($job->calibrated_at)->addMonthsNoOverflow($interval)->toDateString() : null,
            'measured_by' => $job->measuredBy?->name,
            'authorised_by' => $actor->name,
            'issued_at' => $issuedAt,
            'replaces' => $replaced === null ? null : ['number' => $replaced->number, 'issued_at' => $replaced->issued_at->toDateString(), 'reason' => $job->amendment_reason],
        ];
    }

    /** The laboratory's own equipment gets its dates from the certificate that was just issued. */
    private function updateEquipment(User $actor, CalibrationJob $job, CalibrationCertificate $certificate): void
    {
        $item = $job->instrument->inventoryItem;
        if ($item === null || (int) $item->lab_id !== (int) $job->lab_id) {
            return;
        }
        $conformity = $certificate->payload['conformity'];
        $day = CarbonImmutable::parse($job->calibrated_at);
        $interval = $job->instrument->interval_months;
        $until = $certificate->payload['next_calibration_at'] ?? ($interval ? $day->addMonthsNoOverflow($interval)->toDateString() : null);
        $decision = match ($conformity) {
            'fail','conditional_fail' => 'rejected', 'pass' => $until ? 'approved' : 'pending', default => 'pending',
        };
        $evidence = [
            'job_id' => $job->id,
            'certificate_id' => $certificate->id,
            'as_found_failed' => in_array(data_get($certificate->payload, 'results.as_found.conformity'), ['fail', 'conditional_fail'], true),
        ];
        if (! $actor->can('add_maintenance_tasks') || ! $actor->can('edit_maintenance_tasks') || ! $this->equipment->kinds((int) $job->lab_id)['internal']) {
            $history = app(EquipmentServiceHistory::class);
            $item = InventoryItem::forLaboratory($job->lab_id)->equipment()->lockForUpdate()->findOrFail($item->id);
            $history->calibrated($item, $history->locked($item), $actor, [
                'performed_on' => $day->toDateString(), 'certificate' => $certificate->number,
                'result' => CalibrationCertificateDocument::CONFORMITY[$conformity] ?? 'Sem declaração de conformidade',
            ], $decision, $until, $evidence);

            return;
        }
        $this->equipment->execute($actor->id, (int) $job->lab_id, $item, [
            ...$evidence,
            'kind' => 'internal',
            'outcome' => match ($decision) {
                'rejected' => 'failed', 'pending' => 'pending', default => $job->adjusted ? 'adjusted' : 'passed',
            },
            'calibration_date' => $day->toDateString(),
            'next_calibration_date' => $until,
            'interval_months' => $decision === 'approved' ? $interval : null,
            'performed_by' => $certificate->payload['measured_by'] ?? $actor->name,
            'certificate_number' => $certificate->number,
            'standards_used' => collect($certificate->payload['standards'])->pluck('code')->implode(', '),
        ]);
    }

    /** @param list<string> $statuses */
    private function step(CalibrationJob $job, int $revision, array $statuses, Closure $change): CalibrationJob
    {
        return DB::transaction(function () use ($job, $revision, $statuses, $change): CalibrationJob {
            DB::table('labs')->where('id', $job->lab_id)->lockForUpdate()->first();
            $job = CalibrationJob::query()->where('lab_id', $job->lab_id)->lockForUpdate()->findOrFail($job->id);
            if ($job->revision !== $revision) {
                throw ValidationException::withMessages(['revision' => 'Esta ordem mudou entretanto. Actualize a página antes de continuar.']);
            }
            if (! in_array($job->status, $statuses, true)) {
                throw ValidationException::withMessages(['status' => 'Esta ordem já não está nessa etapa. Actualize a página.']);
            }
            $job->revision++;
            $change($job);

            return $job;
        });
    }

    /** @param list<string> $problems */
    private function failWith(string $field, array $problems): void
    {
        if ($problems !== []) {
            throw ValidationException::withMessages([$field => $problems]);
        }
    }

    /** Numbers run without gaps within a laboratory and a year; the laboratory row keeps two people from taking the same. */
    private function nextNumber(string $table, string $prefix, int $labId): string
    {
        DB::table('labs')->where('id', $labId)->lockForUpdate()->first();
        $start = $prefix.'-'.now()->format('Y').'-';
        $last = DB::table($table)->where('lab_id', $labId)->whereLike('number', $start.'%')
            ->selectRaw("max(split_part(number, '-', 3)::int) as last")->value('last');

        return $start.str_pad((string) ((int) $last + 1), 4, '0', STR_PAD_LEFT);
    }

    private function log(CalibrationJob $job, User $actor, string $event, string $description, ?string $note = null): void
    {
        activity(CalibrationJob::LOG)->causedBy($actor)->performedOn($job)->event($event)
            ->withProperties(array_filter(['lab_id' => (int) $job->lab_id, 'number' => $job->number, 'note' => $note]))->log($description);
    }
}
