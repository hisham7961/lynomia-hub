<?php

namespace App\Models\Strategy;

use Illuminate\Database\Eloquent\Model;

/**
 * ما وُجد في موقعٍ من مواقعنا: متى بدأ، ومتى رُئي آخرَ مرة، ومتى انتهى. وما انتهى تاريخٌ لا يُفتح ولا يُحذف: إن عاد
 * فصفٌّ جديد.
 *
 * @property int $id
 * @property string $company_id
 * @property string $module
 * @property string $record_id
 * @property 'down'|'cert' $kind
 * @property ?string $why
 * @property ?\Illuminate\Support\Carbon $since
 * @property ?\Illuminate\Support\Carbon $seen_at
 * @property ?\Illuminate\Support\Carbon $over_at
 * @property 'fixed'|'unwatched'|'off'|null $ended
 * @property ?array<string, mixed> $facts
 * @property ?string $open_key
 */
class PresenceCheck extends Model
{
    protected $table = 'presence_checks';

    protected $guarded = ['id'];

    protected $casts = ['since' => 'datetime', 'seen_at' => 'datetime', 'over_at' => 'datetime', 'facts' => 'array'];

    protected static function booted(): void
    {
        static::updating(function (self $c) {
            if ($c->getOriginal('over_at') !== null) throw new \LogicException('ما انتهى لا يُعدَّل');
        });
        static::deleting(function () {
            throw new \LogicException('ما وُجد لا يُحذف');
        });
    }
}
