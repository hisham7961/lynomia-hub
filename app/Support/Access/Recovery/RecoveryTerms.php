<?php

namespace App\Support\Access\Recovery;

use App\Models\Role;
use App\Models\User;
use App\Support\Platform\SchemaCache;
use App\Support\Security\Risk;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/Recovery/{RecoveryTerms,PrivilegedAccount}.php
 *
 * **لأيِّ حسابٍ يلزم شخصان، وكم تدوم كلُّ خطوة.**
 */
final class RecoveryTerms
{
    public const KEY = 'security.recovery_two';

    /** كم ينتظر الثانيَ، والحسابُ مغلقٌ فيها */
    public const ANSWER_HOURS = 24;

    /** من الموافقة حتى يعمل الرابط: وقتٌ لصاحب الحساب ليوقفه */
    public const WAIT_MINUTES = 120;

    /** من عمل الرابط حتى ينتهي */
    public const LINK_HOURS = 24;

    public const TRIES = 5;

    public const LEAST_WORDS = 10;

    /** كم تبقى الصلاحيةُ بعد نزعها سبباً للشخصين: فلا يُنزع الدورُ ثم يُؤخذ الحسابُ ثم يُعاد */
    public const CHANGED_DAYS = 14;

    public static function on(): bool
    {
        return (string) setting('security.recovery_two', '0') === '1' && self::ready();
    }

    public static function ready(): bool
    {
        return SchemaCache::hasTable('account_recoveries') && hub_has_col('users', 'recovering_until');
    }

    /** أيلزم هذا الحسابَ شخصان الآن؟ */
    public static function holds(User $of): bool
    {
        return self::on() && self::strong($of);
    }

    public const REFUSED = 'هذا حسابٌ ذو صلاحية، وكلمتُه وبريدُه وتحققُه بخطوتين لا يبدّلها شخصٌ واحد غيرُ صاحبه (إعداد «استرداد الحسابات ذات الصلاحية بشخصين»).';

    /** عند حفظ الحساب من أيِّ باب: ما يدخل به لا يبدّله داخلٌ غيرُ صاحبه وحدَه. وبلا داخلٍ (رابطٌ أو أمر) له بابُه */
    public static function guard(User $u): void
    {
        $by = auth()->id();
        if (! $u->exists || $by === null || (string) $by === (string) $u->id || ! self::on()) return;
        $mail = fn (mixed $m): string => mb_strtolower(trim((string) $m));
        if (! $u->isDirty(['password', 'totp_enabled', 'totp_secret_cipher', 'recovery_codes']) && $mail($u->email) === $mail($u->getOriginal('email'))) return;
        // كما هو مكتوبٌ لا كما في اليد: دورٌ أُضعف في الحفظة نفسِها لا يُخرجه من الحكم
        $now = User::withTrashed()->with('role')->find($u->id);
        abort_if($now !== null && self::strong($now), 403, self::REFUSED);
    }

    /** ذو صلاحيةٍ الآن، أو كان له دورٌ كذلك قبل أيّام */
    private static function strong(User $of): bool
    {
        if (Risk::privileged($of)) return true;
        $was = [];
        foreach (DB::table('audits')->where('module', 'users')->where('record_id', $of->id)->where('created_at', '>=', now()->subDays(self::CHANGED_DAYS))->pluck('before') as $b) {
            $b = is_string($b) ? json_decode($b, true) : $b;
            if (is_array($b) && is_string($b['role_id'] ?? null)) $was[$b['role_id']] = true;
        }
        foreach (Role::query()->whereIn('id', array_keys($was))->get() as $role) {
            if (Risk::privileged((new User)->setRelation('role', $role))) return true;
        }

        return false;
    }
}
