<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * متابعةُ صفحة نصٍّ رسمي
 *
 * @property string $id
 * @property string $source_id
 * @property string $state
 * @property ?string $set_by
 * @property string $url
 * @property ?string $text
 * @property ?list<array{id: string, shape: string, line: string, by: string, on: string, seen?: list<array{was: string, now: string, at: string, hit: list<string>}>}> $skips
 * @property ?string $doubt
 * @property ?string $landed
 * @property ?string $landed_ok
 * @property ?Carbon $read_at
 * @property ?string $last
 * @property int $misses
 * @property ?Carbon $tried_at
 * @property ?Carbon $next_at
 * @property ?Carbon $busy_until
 */
class LawSourceWatch extends Model
{
    use HasUuid;

    protected $table = 'law_source_watches';

    protected $guarded = ['id'];

    protected $casts = ['read_at' => 'datetime', 'tried_at' => 'datetime', 'next_at' => 'datetime', 'busy_until' => 'datetime', 'misses' => 'integer', 'skips' => 'array'];
}
