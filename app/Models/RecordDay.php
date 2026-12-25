<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One sport's locked picks for one game date on the public track record.
 * Written once by record:lock; only parlay_result / graded_at change later.
 */
class RecordDay extends Model
{
    protected $fillable = [
        'sport', 'date', 'locked_at', 'first_game_at', 'games', 'hash',
        'parlay_result', 'graded_at',
    ];

    protected $casts = [
        'date'          => 'date',
        'locked_at'     => 'datetime',
        'first_game_at' => 'datetime',
        'graded_at'     => 'datetime',
        'games'         => 'integer',
    ];

    public function picks(): HasMany
    {
        return $this->hasMany(RecordPick::class)->orderBy('kind')->orderBy('rank');
    }
}
