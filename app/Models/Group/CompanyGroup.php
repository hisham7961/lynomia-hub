<?php

namespace App\Models\Group;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * مجموعةُ شركات. لا يُقرأ اسمُها إلا من `App\Support\Group\Groups`: لمن يصل إلى أعضائها كلِّهم
 *
 * @property string $id
 * @property string $name
 * @property string $created_by
 * @property ?string $archived_by
 * @property ?\Illuminate\Support\Carbon $archived_at
 * @property ?string $archive_reason
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CompanyGroupMember> $members
 */
class CompanyGroup extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $casts = ['archived_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('المجموعةُ لا تُحذف، بل تُؤرشف بسببها'));
    }

    /** أوّلُ يومٍ للأمّ فيها */
    public function began(): string
    {
        return substr((string) $this->members()->where('is_head', true)->min('from_day'), 0, 10);
    }

    /** ما لم يُسحب من عضويّاتها */
    public function members()
    {
        return $this->hasMany(CompanyGroupMember::class, 'group_id')->whereNull('withdrawn_at');
    }
}
