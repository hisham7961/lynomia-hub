<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use Illuminate\Database\Eloquent\Model;

/**
 * ما يجوز أن يكلّفه سؤالُ حسابٍ في شهر: يقترحه شخصٌ ويعتمده آخر، نسخةً بعد نسخة.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_account_id
 * @property int $version
 * @property string $amount
 * @property string $currency
 * @property string $state
 * @property ?string $live_state
 * @property string $why
 * @property string $proposed_by
 * @property ?\Carbon\CarbonImmutable $proposed_at
 * @property ?string $decided_by
 * @property ?\Carbon\CarbonImmutable $decided_at
 * @property ?string $ended_by
 * @property ?\Carbon\CarbonImmutable $ended_at
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectBudget.php
 */
class ConnectBudget extends Model
{
    public const PROPOSED = 'proposed';

    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    public const ENDED = 'ended';

    /** ما يقوم منه واحدٌ لحساب */
    public const LIVE = [self::PROPOSED, self::APPROVED];

    protected $table = 'connect_budgets';

    protected $guarded = ['id'];

    protected $attributes = ['state' => self::PROPOSED];

    protected $casts = ['version' => 'integer', 'amount' => 'decimal:2', 'proposed_at' => Moment::class, 'decided_at' => Moment::class, 'ended_at' => Moment::class];

    protected static function booted(): void
    {
        static::saving(static function (self $budget): void {
            $budget->live_state = in_array($budget->state, self::LIVE, true) ? $budget->state : null;
        });
    }
}
