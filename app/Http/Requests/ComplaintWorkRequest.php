<?php

namespace App\Http\Requests;

use App\Models\Complaint;
use App\Services\ComplaintConnections;
use App\Services\SampleLaboratoryAccess;
use App\Support\ComplaintQuery;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class ComplaintWorkRequest extends FormRequest
{
    public function authorize(): bool
    {
        $record = $this->route('complaint');
        abort_unless($record instanceof Complaint && $record->lab_id === app(SampleLaboratoryAccess::class)->activeLabId(), 404);

        return ! $this->session()->has('impersonate') && $this->user()->can('view_occurrences') && $this->user()->can('edit_occurrences');
    }

    /** @return array<string,list<mixed>> */
    public function rules(): array
    {
        $operation = $this->input('operation');
        $required = $operation === 'propose' ? 'required' : 'nullable';
        $shareFiles = $this->route('complaint')->from_portal && $this->hasFile('attachment_files')
            ? ['accepted'] : ['nullable', 'boolean'];

        return [
            'revision' => ['required', 'string', 'size:64'],
            'seen' => ['sometimes', 'array', 'max:100'],
            'seen.*' => ['integer', 'min:1'],
            'operation' => ['required', Rule::in(['acknowledge', 'assign', 'note', 'message', 'ask', 'resume', 'draft', 'propose',
                'approve', 'return', 'follow_up', 'close', 'reopen', 'link', 'unlink', 'read'])],
            ...match ($operation) {
                'acknowledge', 'assign' => [
                    'assigned_to_id' => ['required', 'integer', 'min:1'],
                    'severity' => ['required', Rule::in(ComplaintQuery::SEVERITIES)],
                    'category' => ['required', Rule::in(array_keys(Complaint::CATEGORIES))],
                    'response_due_on' => ['required', 'date_format:Y-m-d'],
                    'reason' => ['nullable', 'string', 'max:3000'],
                ],
                'draft', 'propose' => [
                    'investigation' => [$required, 'string', 'max:10000'],
                    'root_cause' => [$required, 'string', 'max:10000'],
                    'corrective_action' => [$required, 'string', 'max:10000'],
                    'outcome' => [$required, Rule::in(array_keys(Complaint::OUTCOMES))],
                    'response' => [$required, 'string', 'max:5000'],
                    'reviewer_id' => [$required, 'integer', 'min:1'],
                    ...self::attachments(),
                ],
                'approve' => [
                    'independent' => ['accepted'],
                    'share_files' => $shareFiles,
                    ...self::attachments(),
                    'follow_up_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                    'channel' => $this->route('complaint')->from_portal ? ['prohibited'] : ['required', Rule::in(['phone', 'email', 'letter', 'meeting'])],
                ],
                'note', 'return', 'resume' => ['reason' => ['required', 'string', 'max:5000'], ...self::attachments()],
                'message', 'ask', 'follow_up' => [
                    'body' => ['required', 'string', 'max:3000'],
                    'follow_up_on' => ['required_if:operation,follow_up', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
                    'share_files' => $shareFiles,
                    ...self::attachments(),
                ],
                'close' => [
                    'closure_basis' => ['required', Rule::in(['accepted', 'confirmed_offline', 'no_reply'])],
                    'reason' => ['required', 'string', 'max:5000'],
                    'sources_revision' => ['nullable', 'string', 'size:64'],
                    ...self::attachments(),
                ],
                'reopen' => [
                    'reason' => ['required', 'string', 'max:5000'],
                    'response_due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                ],
                'link', 'unlink' => [
                    'source_type' => ['required', Rule::in(ComplaintConnections::TYPES)],
                    'source_id' => ['required', 'integer', 'min:1'],
                    'source_stamp' => ['required_if:operation,link', 'nullable', 'string', 'size:64'],
                    'reason' => ['required_if:operation,unlink', 'nullable', 'string', 'max:3000'],
                ],
                default => [],
            },
        ];
    }

    /**
     * Leave room in the multipart request for the investigation, contact details and file headers.
     *
     * @return array{count:int,bytes:int,total:int}
     */
    public static function uploadLimits(): array
    {
        $count = min(5, (int) ini_get('max_file_uploads'));
        $post = ini_parse_quantity(ini_get('post_max_size'));
        $budget = $post > 0 ? $post - min(256 * 1024, intdiv($post, 4)) : PHP_INT_MAX;
        $bytes = min(10 * 1024 * 1024, UploadedFile::getMaxFilesize(), $budget);

        return ['count' => $count, 'bytes' => $bytes, 'total' => min($budget, $bytes * $count)];
    }

    /** @return array<string,list<mixed>> */
    public static function attachments(): array
    {
        $limits = self::uploadLimits();

        return [
            'attachment_files' => ['bail', 'nullable', 'array', 'list', 'max:'.$limits['count'],
                static function (string $attribute, array $files, Closure $fail) use ($limits): void {
                    $bytes = collect($files)->sum(fn (mixed $file): int => $file instanceof UploadedFile && $file->isValid() ? $file->getSize() : 0);
                    if ($bytes > $limits['total']) {
                        $fail('Os ficheiros excedem o limite total de envio. Reduza o tamanho dos documentos.');
                    }
                }],
            'attachment_files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,txt,csv', 'max:'.intdiv($limits['bytes'], 1024)],
        ];
    }

    public function messages(): array
    {
        return [
            'independent.accepted' => 'Confirme a sua independência em relação ao trabalho reclamado.',
            'revision.required' => 'Actualize a página antes de continuar.',
            'investigation.required' => 'Registe as verificações e os factos apurados.',
            'outcome.required' => 'Indique a conclusão da investigação.',
            'root_cause.required' => 'Indique a causa ou o fundamento da decisão.',
            'corrective_action.required' => 'Descreva as medidas ou justifique porque não são necessárias.',
            'response.required' => 'Escreva a resposta que o cliente receberá.',
            'reviewer_id.required' => 'Escolha quem vai rever a resposta.',
            'reason.required' => 'Registe a justificação.',
            'follow_up_on.after_or_equal' => 'Escolha uma data de seguimento a partir de hoje.',
            'body.required' => 'Escreva a mensagem.',
        ];
    }
}
