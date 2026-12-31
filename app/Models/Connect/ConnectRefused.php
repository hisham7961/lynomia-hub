<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * صفٌّ لم يُقبَل، وُضع جانباً بسببه. والقيمةُ التي لم تصلح ليست فيه.
 * `live_digest` = بصمةُ ما هو ولماذا، ما دام ينتظر: المردودُ للسبب نفسِه في كلِّ قراءةٍ شيءٌ واحدٌ يُعدّ.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_source_id
 * @property ?string $connect_run_id
 * @property string $dataset
 * @property ?string $key
 * @property string $why
 * @property ?string $field
 * @property ?string $given
 * @property ?string $live_digest
 * @property int $times
 * @property ?\Carbon\CarbonImmutable $first_at
 * @property ?\Carbon\CarbonImmutable $last_at
 * @property string $state
 * @property ?\Carbon\CarbonImmutable $ended_at
 * @property ?string $ended_by
 * @property ?string $ended_why
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectRefused.php
 */
class ConnectRefused extends Model
{
    public const OPEN = 'open';

    /** دخل بعد ذلك */
    public const PLAYED = 'played';

    /** قال شخصٌ إنّه لا يلزم أن يدخل */
    public const GIVEN_UP = 'given_up';

    protected $table = 'connect_refused';

    protected $guarded = ['id'];

    protected $attributes = ['state' => self::OPEN, 'times' => 1];

    protected $casts = ['times' => 'integer', 'first_at' => Moment::class, 'last_at' => Moment::class, 'ended_at' => Moment::class];

    /** @return BelongsTo<ConnectSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ConnectSource::class, 'connect_source_id');
    }
}
