<?php

namespace App\Models\Connect;

use App\Casts\Moment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * سرٌّ واحدٌ لحساب، مختومٌ بمفتاح التطبيق. لا يعود إلى شاشةٍ ولا إلى سجلٍّ ولا إلى خطأ. ومتى سُحب ذهب: يبقى الصفُّ ليقول إنّه كان، وختمُه فارغ.
 * `live_key` = مفتاحُه ما دام قائماً، فلا يقوم اثنان لشيءٍ واحد.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_account_id
 * @property string $key
 * @property ?string $live_key
 * @property ?string $sealed
 * @property ?list<string> $scopes
 * @property ?\Carbon\CarbonImmutable $ends_at
 * @property ?\Carbon\CarbonImmutable $given_at
 * @property ?string $given_by
 * @property ?\Carbon\CarbonImmutable $ended_at
 * @property ?string $ended_by
 * @property ?string $ended_why
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectSecret.php
 */
class ConnectSecret extends Model
{
    /** الحقُّ القصيرُ الذي بُدّل به حقٌّ باقٍ */
    public const SHORT = 'short';

    protected $table = 'connect_secrets';

    protected $guarded = ['id'];

    protected $hidden = ['sealed'];

    protected $casts = [
        'sealed' => 'encrypted', 'scopes' => 'array', 'ends_at' => Moment::class, 'given_at' => Moment::class, 'ended_at' => Moment::class,
    ];

    protected static function booted(): void
    {
        static::saving(static function (self $secret): void {
            $secret->live_key = $secret->ended_at === null ? $secret->key : null;
        });
    }

    public function isOver(): bool
    {
        return $this->ended_at !== null || ($this->ends_at !== null && $this->ends_at->isPast());
    }

    /** @return BelongsTo<ConnectAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ConnectAccount::class, 'connect_account_id');
    }
}
