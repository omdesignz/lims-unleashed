<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Only the texts this application stored itself; anything a laboratory rewrote stays as it is.
 */
return new class extends Migration
{
    private const CRITERION = ['Satisfação geral com o processo e facilidade de interação.', 'Satisfação geral com o processo e facilidade de interacção.'];

    private const ANNOUNCEMENT = ['Existe uma atualização importante disponível para si no sistema.', 'Existe uma actualização importante disponível para si no sistema.'];

    public function up(): void
    {
        $this->rewrite(0, 1);
    }

    public function down(): void
    {
        $this->rewrite(1, 0);
    }

    private function rewrite(int $from, int $to): void
    {
        DB::table('criteria_rating')->where('description', self::CRITERION[$from])->update(['description' => self::CRITERION[$to]]);
        DB::table('settings')->where('group', 'general')->where('name', 'app_notification_default_message')
            ->whereRaw("payload #>> '{}' = ?", [self::ANNOUNCEMENT[$from]])->update(['payload' => json_encode(self::ANNOUNCEMENT[$to])]);
    }
};
