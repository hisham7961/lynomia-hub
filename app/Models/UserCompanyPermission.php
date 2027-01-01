<?php

namespace App\Models;

use App\Support\Access\CompanyAuthority;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * **فعلٌ في شركةٍ واحدة** فوق دور صاحبه: «يعدّل فواتيرَ هذه الشركة» ودورُه يقرؤها فقط. لا يفتح شركةً ولا وحدة.
 *
 * الصفُّ لا يُحذف ولا يُعدَّل: ما تغيّر يُسحب ويُكتب غيرُه، فالتاريخُ يقول من كان يملك ماذا ومتى.
 *
 * @property string $id
 * @property string $user_id
 * @property string $company_id
 * @property string $module
 * @property list<string> $ops
 * @property Carbon $starts_at
 * @property ?Carbon $ends_at
 * @property string $reason
 * @property string $granted_by
 * @property ?Carbon $revoked_at
 * @property ?string $revoked_by
 * @property ?string $revoked_reason
 */
class UserCompanyPermission extends Model
{
    use HasUuid;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'user_company_permissions';

    protected $guarded = ['id'];

    protected $casts = ['ops' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saved(fn () => CompanyAuthority::reread());
        static::deleted(fn () => CompanyAuthority::reread());
    }

    /** ما يصحّ الآن */
    public function scopeStanding(Builder $q): void
    {
        $q->whereNull('revoked_at')->where('starts_at', '<=', now())
            ->where(fn (Builder $w) => $w->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }

    public function stands(): bool
    {
        return $this->revoked_at === null && ($this->ends_at === null || now()->lessThanOrEqualTo($this->ends_at));
    }
}
