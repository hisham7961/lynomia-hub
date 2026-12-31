<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/StandingGrant.php
 *
 * وصولٌ إلى كيانٍ باسم الشخص، بلا شركةٍ مشتركة. لا تُعدَّل: الجديدةُ تحلّ محلّها، وهي محفوظةٌ بجانبها.
 * و«مستشار» نوعٌ يُضاف إلى `KINDS` بمجالاته في `areas`.
 *
 * @property string $id
 * @property string $legal_entity_id
 * @property string $user_id
 * @property string $kind
 * @property ?array<int, string> $areas
 * @property string $purpose
 * @property ?\Illuminate\Support\Carbon $starts_on
 * @property ?\Illuminate\Support\Carbon $ends_on
 * @property ?string $granted_by
 * @property ?\Illuminate\Support\Carbon $revoked_at
 * @property ?string $revoked_by
 * @property ?string $revoked_reason
 * @property ?string $replaces_id
 * @property ?string $live_key
 * @property ?\Illuminate\Support\Carbon $created_at
 * @property-read ?User $user
 */
class LegalEntityGrant extends Model
{
    use HasUuid;

    public const KINDS = ['colleague' => 'زميل', 'creator' => 'كاتبُ المسودة'];

    /** ما فوق قراءة الملفّ، ولا ينفع إلا مع إذن الدور */
    public const AREAS = ['private' => 'يقرأ الخاصّ', 'write' => 'يكتب فيه'];

    protected $table = 'legal_entity_grants';

    protected $guarded = ['id'];

    protected $attributes = ['kind' => 'colleague'];

    protected $casts = ['areas' => 'array', 'starts_on' => 'date', 'ends_on' => 'date', 'revoked_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (self $g): void {
            $g->live_key = $g->revoked_at === null ? $g->legal_entity_id . ':' . $g->user_id : null;
        });
        static::deleting(fn () => throw new \LogicException('المنحةُ لا تُحذف، بل تُسحب بسببها'));
    }

    /** القائمةُ اليوم: لم تُسحب، وبدأت، ولم يمضِ آخرُ أيّامها */
    public function scopeStanding($q)
    {
        $today = today()->toDateString();

        return $q->whereNull('revoked_at')
            ->where(fn ($w) => $w->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))
            ->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today));
    }

    public function stands(): bool
    {
        return $this->revoked_at === null && ! $this->starts_on?->isFuture() && ! $this->ends_on?->lt(today());
    }

    public function covers(string $area): bool
    {
        return in_array($area, (array) $this->areas, true);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        $to = $this->belongsTo(User::class, 'user_id');
        $to->withoutGlobalScope(SoftDeletingScope::class);   // من حُذف حسابُه يبقى اسمُه على منحته

        return $to;
    }
}
