<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single starred pick on /today. Scoped to the user and to the day;
 * nightly `watchlist:cleanup` drops rows with watched_on < today.
 *
 * `user_id` is intentionally NOT $fillable — associate via the owning
 * user relationship so mass-assignment can't attribute a star to another
 * owner.
 *
 * @property int         $id
 * @property int         $user_id
 * @property string      $sport        MLB | NFL | NHL | NBA
 * @property string      $player_name
 * @property ?string     $team
 * @property ?string     $position
 * @property ?string     $market
 * @property ?string     $external_id
 * @property ?array      $payload
 * @property string      $watched_on   Y-m-d
 */
class WatchlistEntry extends Model
{
    use HasFactory;

    protected $fillable = [
        'sport',
        'player_name',
        'team',
        'position',
        'market',
        'external_id',
        'payload',
        'watched_on',
    ];

    protected function casts(): array
    {
        return [
            'payload'     => 'array',
            'watched_on'  => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
