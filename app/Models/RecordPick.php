<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A locked pick on the public track record. Identity and model chance are
 * frozen at lock; result / stat are filled from the box score.
 */
class RecordPick extends Model
{
    protected $fillable = [
        'record_day_id', 'kind', 'rank', 'player_id', 'name', 'team', 'position',
        'matchup', 'game_time', 'tier', 'prob', 'result', 'stat',
    ];

    protected $casts = [
        'rank'      => 'integer',
        'player_id' => 'integer',
        'prob'      => 'float',
        'stat'      => 'integer',
    ];

    public function day(): BelongsTo
    {
        return $this->belongsTo(RecordDay::class, 'record_day_id');
    }
}
