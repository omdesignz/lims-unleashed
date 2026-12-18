<?php

namespace App\Console\Commands;

use App\Models\CreditNote;
use App\Services\IssuedFinancialDocumentIntegrity;
use App\Support\DocumentSignature;
use Illuminate\Console\Command;

class signCreditNoteWithHash extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:sign-credit-note-with-hash {credit_note}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Assinar a nota de crédito com um resumo criptográfico e guardá-la na base de dados';

    public function handle(IssuedFinancialDocumentIntegrity $integrity, DocumentSignature $signer): int
    {
        $integrity->sign(CreditNote::class, (int) $this->argument('credit_note'), $signer);

        return self::SUCCESS;
    }
}
