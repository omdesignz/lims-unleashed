<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Services\IssuedFinancialDocumentIntegrity;
use App\Support\DocumentSignature;
use Illuminate\Console\Command;

class signInvoiceWithHash extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:sign-invoice-with-hash {invoice}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Assinar a factura com um resumo criptográfico e guardá-la na base de dados';

    public function handle(IssuedFinancialDocumentIntegrity $integrity, DocumentSignature $signer): int
    {
        $integrity->sign(Invoice::class, (int) $this->argument('invoice'), $signer);

        return self::SUCCESS;
    }
}
