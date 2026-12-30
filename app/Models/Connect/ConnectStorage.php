<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * مخزنٌ وضع فيه مزوّدٌ تقريراً ولا تسمّيه وثائقُه. يُحفظ اسمُه كاملاً، ويقول شخصٌ «نعم» لهذا الاسم وحده ولهذا الحساب وحده. والعنوانُ لا يُحفظ: من عنده العنوانُ عنده التقرير.
 * `waits` = 1 ما دام ينتظر، فلا ينتظر إلا واحدٌ لحساب.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_account_id
 * @property string $host
 * @property string $state
 * @property ?int $waits
 * @property ?\Carbon\CarbonImmutable $seen_at
 * @property ?\Carbon\CarbonImmutable $decided_at
 * @property ?string $decided_by
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectStorage.php
 */
class ConnectStorage extends Model
{
    public const ASKED = 'asked';

    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    public const TAKEN_BACK = 'taken_back';

    protected $table = 'connect_storages';

    protected $guarded = ['id'];

    protected $attributes = ['state' => self::ASKED];

    protected $casts = ['seen_at' => Moment::class, 'decided_at' => Moment::class];

    protected static function booted(): void
    {
        static::saving(static function (self $storage): void {
            $storage->waits = $storage->state === self::ASKED ? 1 : null;
        });
    }

    /** @return BelongsTo<ConnectAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ConnectAccount::class, 'connect_account_id');
    }
}
