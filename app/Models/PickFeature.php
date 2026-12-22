<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PickFeature extends Model
{
    protected $fillable = [
        'date', 'sport', 'player_id', 'name', 'team', 'position', 'matchup',
        'score', 'prob', 'features', 'played', 'hit', 'graded_at',
    ];

    protected $casts = [
        'date'      => 'date',
        'player_id' => 'integer',
        'score'     => 'integer',
        'prob'      => 'float',
        'features'  => 'array',
        'played'    => 'boolean',
        'hit'       => 'boolean',
        'graded_at' => 'datetime',
    ];
}
