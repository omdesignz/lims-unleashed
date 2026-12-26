<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\IsolatedPostgresTestCase;

class StoredPortugueseTextsMigrationTest extends IsolatedPostgresTestCase
{
    public function test_it_corrects_the_original_announcement_and_leaves_a_rewritten_one_alone(): void
    {
        $migration = require database_path('migrations/2026_12_26_030000_correct_spelling_of_stored_portuguese_texts.php');
        $setting = DB::table('settings')->where('group', 'general')->where('name', 'app_notification_default_message');
        $this->assertTrue($setting->exists());

        $setting->clone()->update(['payload' => json_encode('Existe uma atualização importante disponível para si no sistema.')]);
        $migration->up();
        $this->assertSame('Existe uma actualização importante disponível para si no sistema.', json_decode($setting->clone()->value('payload')));

        $setting->clone()->update(['payload' => json_encode('Reunião de equipa às 9h.')]);
        $migration->up();
        $this->assertSame('Reunião de equipa às 9h.', json_decode($setting->clone()->value('payload')));
    }
}
