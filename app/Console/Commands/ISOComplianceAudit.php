<?php

namespace App\Console\Commands;

use App\Models\ISOActivityLog;
use App\Models\QualityCertificate;
use Illuminate\Console\Command;

class ISOComplianceAudit extends Command
{
    protected $signature = 'iso:audit
        {--certificate= : Identificador específico do boletim}
        {--days=30 : Período retrospectivo em dias}';

    protected $description = 'Verificar a rastreabilidade das revisões de boletins e dos respectivos registos de actividade';

    public function handle(): int
    {
        $id = $this->option('certificate');
        $days = $this->option('days');
        $positive = ['options' => ['min_range' => 1]];
        if (! filter_var($days, FILTER_VALIDATE_INT, $positive) || ($id !== null && ! filter_var($id, FILTER_VALIDATE_INT, $positive))) {
            $this->error('Indique valores inteiros positivos para o boletim e o período.');

            return self::INVALID;
        }

        $since = now()->subDays((int) $days);
        $certificates = QualityCertificate::query()->when($id, fn ($query) => $query->whereKey($id));
        $count = 0;
        $issues = 0;
        foreach ($certificates->lazyById() as $certificate) {
            $count++;
            $logs = ISOActivityLog::forCertificate($certificate)->where('created_at', '>=', $since);
            $this->line("Boletim #{$certificate->id} · {$certificate->code}");
            $this->line('Eventos no período · '.$logs->count());
            $revisions = $certificate->revisions()->where('effective_date', '>=', $since);
            if (! $revisions->exists()) {
                $this->line('Sem revisões no período.');

                continue;
            }

            foreach ($revisions->lazyById() as $revision) {
                if (! $revision->hasMatchingEvidence()) {
                    $issues++;
                    $this->warn("Revisão v{$revision->version} · verificar autoria, motivo e integridade do registo.");

                    continue;
                }

                $this->line("Revisão v{$revision->version} · registo e conteúdo confirmados.");
            }
        }

        if (! $count) {
            $this->warn('Nenhum boletim encontrado.');

            return self::FAILURE;
        }

        $this->line("Boletins verificados · {$count}. Revisões a investigar · {$issues}.");

        return $issues ? self::FAILURE : self::SUCCESS;
    }
}
