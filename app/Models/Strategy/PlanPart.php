<?php

namespace App\Models\Strategy;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * جزءٌ من نسخة خطة. لا يُكتب ولا يُمحى إلا وهي مسودة، و`key` ثابتٌ بين النسخ
 *
 * @property string $id
 * @property string $version_id
 * @property string $key
 * @property int $pos
 */
abstract class PlanPart extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        $open = function (self $m) {
            if (PlanVersion::query()->whereKey($m->version_id)->value('state') !== 'draft') {
                throw new \LogicException('نسخةٌ مرسلةٌ أو معتمدة لا يتغيّر ما فيها');
            }
        };
        static::saving($open);
        static::deleting($open);
    }

    /** @return BelongsTo<PlanVersion, $this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class, 'version_id');
    }
}
