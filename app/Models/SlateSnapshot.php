<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Model;

/**
 * A single ranked pick that appeared on the /today podium on a specific
 * date. Written by `slate:snapshot`, graded by `slate:grade`. See the
 * migration for column-level rationale.
 *
 * @property int         $id
 * @property string      $date       Y-m-d
 * @property string      $sport      'mlb' | 'nfl'
 * @property int         $rank       1..8
 * @property string      $name
 * @property ?string     $team
 * @property ?string     $position
 * @property ?int        $player_id
 * @property ?int        $score
 * @property ?string     $tier
 * @property ?string     $medal
 * @property ?float      $team_implied
 * @property ?string     $matchup
 * @property ?bool       $hit
 * @property ?array      $extra_json
 */
class SlateSnapshot extends Model
{
    protected $fillable = [
        'date', 'sport', 'rank',
        'name', 'team', 'position', 'player_id',
        'score', 'tier', 'medal', 'team_implied', 'matchup',
        'hit', 'extra_json', 'graded_at',
    ];

    protected $casts = [
        'date'         => 'date',
        'rank'         => 'integer',
        'player_id'    => 'integer',
        'score'        => 'integer',
        'team_implied' => 'float',
        'hit'          => 'boolean',
        'extra_json'   => AsArrayObject::class,
        'graded_at'    => 'datetime',
    ];
}
