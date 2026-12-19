<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\Activitylog\Models\Activity;

class SystemActivity extends Activity
{
    use HasFactory;

    public const MENU_NAME = 'activity_log';

    protected $table = 'activity_log';

    protected $dates = ['created_at', 'updated_at', 'deleted_at'];

    protected $casts = [
        'attribute_changes' => 'collection',
    ];
}
