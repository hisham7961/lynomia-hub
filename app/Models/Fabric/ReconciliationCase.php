<?php

namespace App\Models\Fabric;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * طرفان لا يقولان الشيءَ نفسَه: ما كان يُنتظر وما رُئي، ولماذا، وأين وصل أمرُه. لا تُصحَّح به حقيقة.
 * يكتبه `App\Support\Fabric\Reconcile` وحدَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricCase.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $kind
 * @property string $about
 * @property string $connect_source_id
 * @property string $about_key
 * @property string $currency
 * @property string $state
 * @property string $reason
 * @property ?string $expected
 * @property ?string $observed
 * @property string $difference
 * @property list<array{code: string, amount: string}> $parts
 * @property array<string, mixed> $evidence
 * @property int $counted
 * @property string $on_day
 * @property ?string $due_on
 * @property string $mark
 * @property int $lock_version
 * @property string $opened_at
 * @property string $moved_at
 * @property ?string $closed_at
 * @property ?string $accepted_by
 * @property ?string $why
 * @property-read ?User $acceptedBy
 */
class ReconciliationCase extends Model
{
    /** الطلبُ وأمرُه في أودو */
    public const ORDER_BOOKS = 'order_books';

    /** الطلبُ وما دُفع عنه */
    public const ORDER_PAYMENT = 'order_payment';

    /** التحويلُ وما فيه */
    public const PAYOUT_PARTS = 'payout_parts';

    /** التحويلُ وما وصل إلى البنك */
    public const PAYOUT_BANK = 'payout_bank';

    public const KINDS = [self::ORDER_BOOKS => 'الطلب وأمره في أودو', self::ORDER_PAYMENT => 'الطلب ودفعته', self::PAYOUT_PARTS => 'التحويل وما فيه', self::PAYOUT_BANK => 'التحويل والبنك'];

    public const OPEN = 'open';

    public const REOPENED = 'reopened';

    /** يُعرف ما يفسّر الفرق، أو لم يفت موعدُه */
    public const EXPLAINED = 'explained';

    /** اتّفقا، أو لم يبقَ ما يُقارَن */
    public const SETTLED = 'settled';

    /** قبله شخصٌ كما هو، بسببه */
    public const ACCEPTED = 'accepted';

    /** تنتظر أحداً */
    public const WAITING = [self::OPEN, self::REOPENED];

    /** لم تُغلق */
    public const LIVE = [self::OPEN, self::REOPENED, self::EXPLAINED];

    /** حالةُ ما ينتظر الشيءَ نفسَه في يومٍ من مصدر */
    public const OF_A_DAY = 'day:';

    public $timestamps = false;

    protected $table = 'reconciliation_cases';

    protected $guarded = ['*'];

    protected $casts = ['parts' => 'array', 'evidence' => 'array', 'counted' => 'integer', 'lock_version' => 'integer'];

    public function isOfADay(): bool
    {
        return str_starts_with($this->about_key, self::OF_A_DAY);
    }

    /** @return HasMany<ReconciliationStep, $this> */
    public function steps(): HasMany
    {
        return tap($this->hasMany(ReconciliationStep::class), static fn (HasMany $its) => $its->orderBy('id'));
    }

    /** @return BelongsTo<User, $this> */
    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }
}
