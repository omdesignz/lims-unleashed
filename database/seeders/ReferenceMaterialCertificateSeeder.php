<?php

namespace Database\Seeders;

use App\Models\ReferenceMaterialCertificate;
use Illuminate\Database\Seeder;

class ReferenceMaterialCertificateSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment(['local', 'testing'])) {
            ReferenceMaterialCertificate::factory()->create();
        }
    }
}
