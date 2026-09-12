<?php

namespace App\Data;

/**
 * MlbStadiums — canonical roster of the 30 MLB ballparks.
 *
 * Each row carries:
 *   - team_code            : matches public/players/mlb.json (NYY, HOU, LAD, …)
 *   - name                 : the ballpark's proper name
 *   - city                 : the city (display only)
 *   - latitude / longitude : the field's centroid, WGS-84
 *   - outfield_direction_deg :
 *       compass degrees pointing FROM home plate TOWARD dead center. A ball
 *       hit to center flies in this direction; when the wind is blowing
 *       toward this bearing (± tolerance) it is blowing OUT.
 *       Approximations from public ballpark orientation references — good
 *       enough for a ±60° "blowing out" gate. Individual rows can be
 *       corrected without touching the service.
 *
 * DO NOT rely on this table for legal, broadcast, or booking use. It is a
 * lightweight lookup for the flag form's weather auto-fill only.
 */
final class MlbStadiums
{
    /**
     * @var array<int, array{
     *     team_code: string,
     *     name: string,
     *     city: string,
     *     latitude: float,
     *     longitude: float,
     *     outfield_direction_deg: int
     * }>
     */
    private const STADIUMS = [
        ['team_code' => 'ARI', 'name' => 'Chase Field',              'city' => 'Phoenix',      'latitude' => 33.4455, 'longitude' => -112.0667, 'outfield_direction_deg' => 23],
        ['team_code' => 'ATL', 'name' => 'Truist Park',              'city' => 'Cumberland',   'latitude' => 33.8908, 'longitude' => -84.4678,  'outfield_direction_deg' => 62],
        ['team_code' => 'BAL', 'name' => 'Oriole Park at Camden Yards', 'city' => 'Baltimore', 'latitude' => 39.2839, 'longitude' => -76.6218,  'outfield_direction_deg' => 60],
        ['team_code' => 'BOS', 'name' => 'Fenway Park',              'city' => 'Boston',       'latitude' => 42.3467, 'longitude' => -71.0972, 'outfield_direction_deg' => 45],
        ['team_code' => 'CHC', 'name' => 'Wrigley Field',            'city' => 'Chicago',      'latitude' => 41.9484, 'longitude' => -87.6553, 'outfield_direction_deg' => 36],
        ['team_code' => 'CIN', 'name' => 'Great American Ball Park', 'city' => 'Cincinnati',   'latitude' => 39.0975, 'longitude' => -84.5069, 'outfield_direction_deg' => 42],
        ['team_code' => 'CLE', 'name' => 'Progressive Field',        'city' => 'Cleveland',    'latitude' => 41.4962, 'longitude' => -81.6852, 'outfield_direction_deg' => 60],
        ['team_code' => 'COL', 'name' => 'Coors Field',              'city' => 'Denver',       'latitude' => 39.7559, 'longitude' => -104.9942, 'outfield_direction_deg' => 15],
        ['team_code' => 'CWS', 'name' => 'Rate Field',               'city' => 'Chicago',      'latitude' => 41.8300, 'longitude' => -87.6338, 'outfield_direction_deg' => 30],
        ['team_code' => 'DET', 'name' => 'Comerica Park',            'city' => 'Detroit',      'latitude' => 42.3390, 'longitude' => -83.0485, 'outfield_direction_deg' => 20],
        ['team_code' => 'HOU', 'name' => 'Daikin Park',              'city' => 'Houston',      'latitude' => 29.7573, 'longitude' => -95.3555, 'outfield_direction_deg' => 5],
        ['team_code' => 'KC',  'name' => 'Kauffman Stadium',         'city' => 'Kansas City',  'latitude' => 39.0517, 'longitude' => -94.4803, 'outfield_direction_deg' => 45],
        ['team_code' => 'LAA', 'name' => 'Angel Stadium',            'city' => 'Anaheim',      'latitude' => 33.8003, 'longitude' => -117.8827, 'outfield_direction_deg' => 60],
        ['team_code' => 'LAD', 'name' => 'Dodger Stadium',           'city' => 'Los Angeles',  'latitude' => 34.0739, 'longitude' => -118.2400, 'outfield_direction_deg' => 25],
        ['team_code' => 'MIA', 'name' => 'loanDepot park',           'city' => 'Miami',        'latitude' => 25.7781, 'longitude' => -80.2197, 'outfield_direction_deg' => 40],
        ['team_code' => 'MIL', 'name' => 'American Family Field',    'city' => 'Milwaukee',    'latitude' => 43.0280, 'longitude' => -87.9712, 'outfield_direction_deg' => 53],
        ['team_code' => 'MIN', 'name' => 'Target Field',             'city' => 'Minneapolis',  'latitude' => 44.9817, 'longitude' => -93.2777, 'outfield_direction_deg' => 90],
        ['team_code' => 'NYM', 'name' => 'Citi Field',               'city' => 'New York',     'latitude' => 40.7571, 'longitude' => -73.8458, 'outfield_direction_deg' => 24],
        ['team_code' => 'NYY', 'name' => 'Yankee Stadium',           'city' => 'New York',     'latitude' => 40.8296, 'longitude' => -73.9262, 'outfield_direction_deg' => 30],
        ['team_code' => 'OAK', 'name' => 'Sutter Health Park',       'city' => 'West Sacramento', 'latitude' => 38.5802, 'longitude' => -121.5133, 'outfield_direction_deg' => 45],
        ['team_code' => 'PHI', 'name' => 'Citizens Bank Park',       'city' => 'Philadelphia', 'latitude' => 39.9061, 'longitude' => -75.1665, 'outfield_direction_deg' => 12],
        ['team_code' => 'PIT', 'name' => 'PNC Park',                 'city' => 'Pittsburgh',   'latitude' => 40.4469, 'longitude' => -80.0057, 'outfield_direction_deg' => 118],
        ['team_code' => 'SD',  'name' => 'Petco Park',               'city' => 'San Diego',    'latitude' => 32.7073, 'longitude' => -117.1566, 'outfield_direction_deg' => 25],
        ['team_code' => 'SEA', 'name' => 'T-Mobile Park',            'city' => 'Seattle',      'latitude' => 47.5914, 'longitude' => -122.3325, 'outfield_direction_deg' => 46],
        ['team_code' => 'SF',  'name' => 'Oracle Park',              'city' => 'San Francisco', 'latitude' => 37.7786, 'longitude' => -122.3893, 'outfield_direction_deg' => 90],
        ['team_code' => 'STL', 'name' => 'Busch Stadium',            'city' => 'St. Louis',    'latitude' => 38.6226, 'longitude' => -90.1928, 'outfield_direction_deg' => 60],
        ['team_code' => 'TB',  'name' => 'Steinbrenner Field',       'city' => 'Tampa',        'latitude' => 27.9800, 'longitude' => -82.5075, 'outfield_direction_deg' => 45],
        ['team_code' => 'TEX', 'name' => 'Globe Life Field',         'city' => 'Arlington',    'latitude' => 32.7473, 'longitude' => -97.0844, 'outfield_direction_deg' => 20],
        ['team_code' => 'TOR', 'name' => 'Rogers Centre',            'city' => 'Toronto',      'latitude' => 43.6414, 'longitude' => -79.3894, 'outfield_direction_deg' => 0],
        ['team_code' => 'WSH', 'name' => 'Nationals Park',           'city' => 'Washington',   'latitude' => 38.8730, 'longitude' => -77.0074, 'outfield_direction_deg' => 30],
    ];

    /**
     * @return array<int, array{
     *     team_code: string,
     *     name: string,
     *     city: string,
     *     latitude: float,
     *     longitude: float,
     *     outfield_direction_deg: int
     * }>
     */
    public static function all(): array
    {
        return self::STADIUMS;
    }

    /**
     * Look up one stadium by team code (case-insensitive).
     *
     * @return array{
     *     team_code: string,
     *     name: string,
     *     city: string,
     *     latitude: float,
     *     longitude: float,
     *     outfield_direction_deg: int
     * }|null
     */
    public static function findByTeamCode(string $teamCode): ?array
    {
        $needle = strtoupper(trim($teamCode));

        if ($needle === '') {
            return null;
        }

        foreach (self::STADIUMS as $row) {
            if ($row['team_code'] === $needle) {
                return $row;
            }
        }

        return null;
    }
}
