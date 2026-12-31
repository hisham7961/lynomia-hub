<?php

namespace App\Models\Connect;

use App\Models\Company;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * شيءٌ واحدٌ في حساب: متجر، أو حساب بنك، أو حساب إعلان. لا يُقرأ منه شيءٌ قبل أن يُسنده شخصٌ إلى شركة.
 *
 * @property string $id
 * @property string $company_id
 * @property string $connect_account_id
 * @property string $held_by
 * @property string $kind
 * @property string $source_key
 * @property ?string $live_key
 * @property string $name
 * @property ?string $currency
 * @property string $zone فارغةً حيث لم يذكرها المزوّدُ ولم يقلها شخصٌ بعد
 * @property ?bool $is_tax_inside
 * @property ?string $module
 * @property ?string $record_id
 * @property string $state
 * @property ?\Illuminate\Support\Carbon $seen_at
 * @property ?\Illuminate\Support\Carbon $given_at
 * @property ?string $given_by
 * @property ?\Illuminate\Support\Carbon $ended_at
 * @property ?string $ended_by
 * @property ?string $ended_why
 * @property ?\Illuminate\Support\Carbon $held_back_at
 * @property ?string $held_back_why
 * @property ?list<array{from: string, until: string}> $held_before
 * @property ?array{currency?: string, zone?: string, is_tax_inside?: bool} $told ما قاله المزوّدُ عنه آخرَ مرّة. وما سواه كتبه شخص
 */
class ConnectSource extends Model
{
    use HasUuid;

    public const FOUND = 'found';

    public const GIVEN = 'given';

    public const ENDED = 'ended';

    /** لماذا لا يُقرأ منه الآن وهو مُسنَد: تغيّر الحسابُ ولم يُرَ المصدرُ بعد ذلك، */
    public const NOT_SEEN_AGAIN = 'not_seen_again';

    /** أو نُظر في الحساب ولم يكن فيه، */
    public const NOT_THERE = 'not_there';

    /** أو مبالغُه بعملةٍ غير عملة ما قُرئ، */
    public const IN_ANOTHER_CURRENCY = 'in_another_currency';

    /** أو عاد الحسابُ يجيب والمزوّدُ لا يقول لمن هو: يُسنده شخصٌ إلى شركته من جديد */
    public const WHOSE_NOT_TOLD = 'whose_not_told';

    /** ما يمكن أن يكونه المصدر */
    public const KINDS = ['store', 'marketplace', 'ad_account', 'web_property', 'payment_account', 'bank_account', 'carrier', 'warehouse', 'project', 'app', 'system', 'table'];

    protected $table = 'connect_sources';

    protected $guarded = ['id'];

    protected $attributes = ['state' => self::FOUND, 'zone' => 'UTC'];

    protected $casts = [
        'is_tax_inside' => 'boolean', 'seen_at' => 'datetime', 'given_at' => 'datetime', 'ended_at' => 'datetime',
        'held_back_at' => 'datetime', 'held_before' => 'array', 'told' => 'array',
    ];

    /** نُشرت الشيفرةُ ولم تُرحَّل القاعدةُ بعد: يُحفظ المصدرُ بلا ما قاله المزوّد، ويُكتب في أوّل نظرةٍ بعد الترحيل */
    protected static function booted(): void
    {
        static::saving(static function (self $source): void {
            if (array_key_exists('told', $source->getAttributes()) && ! hub_has_col('connect_sources', 'told')) unset($source->told);
        });
    }

    /** @return BelongsTo<ConnectAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ConnectAccount::class, 'connect_account_id');
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
