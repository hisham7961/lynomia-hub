<?php

namespace App\Models\Connect;

use App\Casts\Day;
use App\Casts\Moment;
use Illuminate\Database\Eloquent\Model;

/**
 * كم مرّةً في يومٍ رُدّ شيءٌ عند بابٍ لسببٍ واحد. ولا يُحفظ شيءٌ ممّا جاء.
 *
 * @property int $id
 * @property string $company_id
 * @property int $connect_hook_id
 * @property \Carbon\CarbonImmutable $on_day
 * @property string $why
 * @property int $times
 * @property ?int $off_by
 * @property ?\Carbon\CarbonImmutable $first_at
 * @property ?\Carbon\CarbonImmutable $last_at
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectHookRefusal.php
 */
class ConnectHookRefusal extends Model
{
    public const NOT_SIGNED = 'not_signed';

    public const SIGNED_WRONGLY = 'signed_wrongly';

    public const MOMENT_MISSING = 'moment_missing';

    /** وُقّعت كما يجب ولوقتٍ غيرِ وقتنا: قديمةٌ تُعاد، أو ساعةٌ مختلّة */
    public const MOMENT_OFF = 'moment_off';

    public const NOT_READABLE = 'not_readable';

    /** رسالةٌ صحيحةٌ جاءت والقراءةُ مطفأةٌ لشركتها: رددناها نحن، فالمزوّدُ لم يسكت */
    public const TURNED_OFF = 'reading_was_off';

    public const WHY = [self::NOT_SIGNED, self::SIGNED_WRONGLY, self::MOMENT_MISSING, self::MOMENT_OFF, self::NOT_READABLE, self::TURNED_OFF];

    public $timestamps = false;

    protected $table = 'connect_hook_refusals';

    protected $guarded = ['id'];

    protected $casts = ['on_day' => Day::class, 'times' => 'integer', 'off_by' => 'integer', 'first_at' => Moment::class, 'last_at' => Moment::class];
}
