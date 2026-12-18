<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationPreference extends Model
{
    public const CATEGORIES = [
        'laboratory' => ['label' => 'Operações laboratoriais', 'description' => 'Amostras, resultados, verificações e aprovações.'],
        'inventory' => ['label' => 'Inventário e reagentes', 'description' => 'Stock, consumos, entregas e encomendas.'],
        'quality' => ['label' => 'Qualidade', 'description' => 'Não conformidades, certificados e acções correctivas.'],
        'maintenance' => ['label' => 'Equipamento e manutenção', 'description' => 'Calibração, manutenção e prazos técnicos.'],
        'commercial' => ['label' => 'Documentos comerciais', 'description' => 'Facturas, cotações, notas de crédito e recibos.'],
        'trade' => ['label' => 'Importação e exportação', 'description' => 'Certificados e processos de comércio externo.'],
        'documents' => ['label' => 'Documentos partilhados', 'description' => 'Confirmações de envio e entrega de PDFs.'],
        'system' => ['label' => 'Processos do sistema', 'description' => 'Importações, exportações e tarefas em segundo plano.'],
    ];

    protected $fillable = [
        'user_id',
        'category',
        'database_enabled',
        'broadcast_enabled',
        'mail_enabled',
        'quiet_hours_start',
        'quiet_hours_end',
        'timezone',
    ];

    protected function casts(): array
    {
        return [
            'database_enabled' => 'boolean',
            'broadcast_enabled' => 'boolean',
            'mail_enabled' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
