<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** استردادٌ واحدٌ لحساب. لا يُكتب إلا من `App\Support\Access\Recovery\Recoveries` */
class AccountRecovery extends Model
{
    use HasUuid;

    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const USED = 'used';

    public const STOPPED = 'stopped';

    public const REFUSED = 'refused';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['id'];

    protected $hidden = ['link_hash', 'stop_hash', 'secret'];

    protected $casts = ['approved_at' => 'datetime', 'works_at' => 'datetime', 'stands_until' => 'datetime', 'ended_at' => 'datetime', 'secret' => 'encrypted'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** ما هو مفتوحٌ لهذا الحساب، أو بهذا الرابط، والأحدثُ أوّلاً @return Builder<AccountRecovery> */
    public static function live(string $column, string $value): Builder
    {
        $q = self::query();
        $q->whereIn('state', [self::WAITING, self::APPROVED])->where('stands_until', '>', now())->where($column, $value)->orderByDesc('created_at')->orderBy('id');

        return $q;
    }

    public static function open(string $column, string $value): ?self
    {
        // والترتيبُ من live: orderByDesc('created_at') ثم id
        $row = self::live($column, $value)->first();

        return $row instanceof self ? $row : null;
    }

    public function isLive(): bool
    {
        return in_array($this->state, [self::WAITING, self::APPROVED], true) && $this->stands_until?->isFuture() === true;
    }

    /** ما يوافق عليه الثاني، بصمةً تعود مع موافقته: تغيّر شيءٌ منه بعد أن رآه فلا تقع */
    public function seen(): string
    {
        return hash('sha256', implode('|', [$this->id, $this->state, $this->user_id, $this->email, $this->opened_by, $this->reason, $this->checked]));
    }

    public function says(): string
    {
        return match (true) {
            $this->state === self::USED => 'اكتمل',
            $this->state === self::STOPPED => 'أُوقف',
            $this->state === self::REFUSED => 'رُفض',
            ! $this->isLive() => 'انتهت مهلته',
            $this->state === self::WAITING => 'ينتظر موافقة شخصٍ ثانٍ',
            $this->works_at?->isFuture() === true => 'وافق عليه الثاني، ويعمل الرابط بعد ' . $this->works_at->format('Y-m-d H:i'),
            default => 'الرابط عند صاحب الحساب',
        };
    }
}
