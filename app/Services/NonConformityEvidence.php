<?php

namespace App\Services;

use App\Models\AuditCheck;
use App\Models\CalibrationStandardCertificate;
use App\Models\CompetencePlan;
use App\Models\Complaint;
use App\Models\EnvironmentalDeviation;
use App\Models\EquipmentControl;
use App\Models\InventorySupplierAssessment;
use App\Models\ManagementReviewDecision;
use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Models\QualityImprovement;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\ReferenceMaterialCertificate;
use App\Models\VAPNonConformity;
use Illuminate\Container\Attributes\Give;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class NonConformityEvidence
{
    public function __construct(#[Give('db.transactions')] private readonly DatabaseTransactionsManager $transactions) {}

    /**
     * @param  list<UploadedFile>  $files
     * @return list<array{id:int,name:string,sha256:string,size:int}>
     */
    public function add(VAPNonConformity|AuditCheck|ManagementReviewDecision|Complaint|CompetencePlan|CalibrationStandardCertificate|ReferenceMaterialCertificate|InventorySupplierAssessment|EquipmentControl|EnvironmentalDeviation|ProficiencyTest|ProficiencyFinding|QualityImprovement|QualityObjective|QualityRisk $record, array $files): array
    {
        if ($files === []) {
            return [];
        }
        $transactions = $this->transactions->getPendingTransactions()
            ->filter(fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === DB::connection()->getName());
        abort_unless($transactions->isNotEmpty(), 409, 'É necessária uma transacção para guardar evidências.');
        $expected = [];
        $manifest = [];
        try {
            foreach ($files as $file) {
                $uuid = (string) Str::uuid();
                $directory = 'quality-evidence/'.$uuid.'/';
                foreach ($transactions as $transaction) {
                    $transaction->addCallbackForRollback(fn () => $this->discard($directory));
                }
                $filename = 'quality-evidence-'.$uuid.'.'.$file->extension();
                $hash = hash_file('sha256', $file->getRealPath());
                $size = filesize($file->getRealPath());
                $media = $record->addMedia($file)->preservingOriginal()
                    ->usingName(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))->usingFileName($filename)
                    ->withCustomProperties(['quality_evidence_uuid' => $uuid, 'document_sha256' => $hash])
                    ->withAttributes(['uuid' => $uuid])->toMediaCollection('attachments', 'local');
                $expected[] = [$media, $uuid, $filename, $hash, $size];
            }

            foreach ($expected as [$media, $uuid, $filename, $hash, $size]) {
                $stored = $media->fresh();
                $path = 'quality-evidence/'.$uuid.'/'.$filename;
                $disk = Storage::disk('local');
                abort_unless($stored && $stored->uuid === $uuid && $stored->model_type === $record->getMorphClass()
                    && (int) $stored->model_id === (int) $record->id && $stored->collection_name === 'attachments'
                    && $stored->disk === 'local' && $stored->file_name === $filename && (int) $stored->size === $size
                    && $stored->getCustomProperty('quality_evidence_uuid') === $uuid
                    && $stored->getCustomProperty('document_sha256') === $hash
                    && $disk->exists($path) && hash_equals($hash, hash('sha256', $disk->get($path))),
                    409, 'A evidência guardada difere do ficheiro submetido.');
                $manifest[] = ['id' => $stored->id, 'name' => $stored->name.'.'.pathinfo($filename, PATHINFO_EXTENSION), 'sha256' => $hash, 'size' => $size];
            }

            return $manifest;
        } catch (Throwable $exception) {
            report($exception);
            throw new HttpException(409, 'Não foi possível guardar as evidências. Nenhuma alteração foi guardada; tente novamente.', $exception);
        }
    }

    /** @param Collection<int,array<string,mixed>> $manifest */
    public function download(AuditCheck|ManagementReviewDecision|Complaint|CompetencePlan|CalibrationStandardCertificate|ReferenceMaterialCertificate|InventorySupplierAssessment|EquipmentControl|EnvironmentalDeviation|ProficiencyTest|ProficiencyFinding|QualityImprovement|QualityObjective|QualityRisk $record, Collection $manifest, int $media): StreamedResponse
    {
        [$file, $contents] = $this->verified($record, $manifest, $media);

        return response()->streamDownload(static function () use ($contents): void {
            echo $contents;
        }, $record->reference().'-'.$file->id.'.'.pathinfo($file->file_name, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store', 'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param Collection<int,array<string,mixed>> $manifest
     * @return array{0:Media,1:string} */
    public function verified(Model&HasMedia $record, Collection $manifest, int $media): array
    {
        $entry = $manifest->firstWhere('id', $media);
        abort_unless($entry, 404);
        $file = $record->media()->where('collection_name', 'attachments')->where('disk', 'local')->findOrFail($media);
        abort_unless($file->uuid && $file->getCustomProperty('quality_evidence_uuid') === $file->uuid, 409);
        $contents = Storage::disk('local')->get($file->getPathRelativeToRoot());
        abort_unless(is_string($contents) && hash_equals($entry['sha256'], hash('sha256', $contents)), 409, 'Não foi possível confirmar a integridade da evidência.');

        return [$file, $contents];
    }

    private function discard(string $directory): void
    {
        try {
            $disk = Storage::disk('local');
            if ($disk->exists($directory) && ! $disk->deleteDirectory($directory)) {
                throw new RuntimeException('Não foi possível limpar a evidência de uma operação cancelada.');
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
