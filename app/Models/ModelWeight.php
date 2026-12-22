<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ModelWeight extends Model
{
    protected $fillable = [
        'sport', 'weights', 'samples', 'hit_rate', 'holdout_logloss', 'baseline_logloss', 'fitted_at',
    ];

    protected $casts = [
        'weights'          => 'array',
        'samples'          => 'integer',
        'hit_rate'         => 'float',
        'holdout_logloss'  => 'float',
        'baseline_logloss' => 'float',
        'fitted_at'        => 'datetime',
    ];
}
