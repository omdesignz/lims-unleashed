<?php

namespace App\Console\Commands;

use App\Models\Quote;
use App\Services\IssuedFinancialDocumentIntegrity;
use App\Support\DocumentSignature;
use Illuminate\Console\Command;

class signQuoteWithHash extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:sign-quote-with-hash {quote}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Assinar a cotação com um resumo criptográfico e guardá-la na base de dados';

    public function handle(IssuedFinancialDocumentIntegrity $integrity, DocumentSignature $signer): int
    {
        $integrity->sign(Quote::class, (int) $this->argument('quote'), $signer);

        return self::SUCCESS;
    }
}
