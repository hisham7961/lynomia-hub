<?php

namespace App\Support\Security;

use App\Models\User;
use App\Support\Platform\Counted;
use App\Support\Platform\Digits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/TwoFactor.php
 *
 * رموزُ الاسترداد: ثمانيةٌ تُعرض مرّةً عند التفعيل، ويدخل صاحبُها بواحدٍ منها إن فقد هاتفَه، مرّةً لكلِّ رمز.
 * تُحفظ مجزّأةً، فنسخةٌ من القاعدة لا تكشفها. وهي للدخول ولإطفاء التحقّق، لا لتأكيد فعلٍ حسّاس.
 */
final class RecoveryCodes
{
    public const COUNT = 8;

    public const AUDIT_ISSUED = 'إصدار رموز استرداد';

    public const AUDIT_USED = 'استعمال رمز استرداد';

    /** بلا ما يلتبس على من ينقله بيده: صفرٌ وO، وواحدٌ وI وL */
    private const LETTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const LENGTH = 10;

    /** قائمةٌ جديدةٌ تُبطل ما قبلها @return list<string> تُعرض الآن ولا تُقرأ بعدها */
    public static function issue(User $u): array
    {
        $codes = [];
        while (count($codes) < self::COUNT) {
            $one = '';
            for ($i = 0; $i < self::LENGTH; $i++) $one .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
            $codes[$one] = substr_replace($one, '-', self::LENGTH / 2, 0);
        }
        $u->forceFill(['recovery_codes' => array_map(fn ($c) => Hash::make((string) $c), array_keys($codes))])->saveQuietly();
        hub_audit(self::AUDIT_ISSUED, 'users', $u->id, $u->name, ['after' => ['count' => self::COUNT]]);

        return array_values($codes);
    }

    /** أهو رمزٌ لم يُستعمل من رموزه؟ يُستهلك إن كان، ويُقيَّد ويُخبَر به صاحبُه */
    public static function spend(User $u, string $typed, string $for = 'الدخول إلى حسابك'): bool
    {
        $code = preg_replace('/[^0-9A-Z]/', '', strtoupper(Digits::latin($typed)));
        if (strlen((string) $code) !== self::LENGTH) return false;
        foreach (self::stored($u) as $hash) {
            if (! password_verify((string) $code, $hash)) continue;
            if (! self::takeOut($u, $hash)) return false;
            hub_audit(self::AUDIT_USED, 'users', $u->id, $u->name, ['user_id' => $u->id, 'after' => ['for' => $for, 'left' => self::left($u)]]);
            hub_notify($u->id, 'security', "استُعمل رمز استرداد في {$for}. " . self::leftSays($u) . '. إن لم تكن أنت فغيّر كلمة مرورك وأبلغ مسؤول النظام.');

            return true;
        }

        return false;
    }

    public static function left(User $u): int
    {
        return count(self::stored($u));
    }

    /** كم بقي، بجملةٍ لصاحبها */
    public static function leftSays(User $u): string
    {
        return ($n = self::left($u)) === 0 ? 'لم يبق لك رمز استرداد' : 'بقي لك ' . Counted::of($n, 'code');
    }

    /**
     * يُبحث عنه في القائمة التي قُرئت، ويُرفع من المخزونة والحسابُ مقفول: فمن طلبين برمزٍ واحدٍ ينجح أوّلُهما،
     * ولا يعيد أحدُهما رمزاً استعمله الآخر.
     */
    private static function takeOut(User $u, string $hash): bool
    {
        return DB::transaction(function () use ($u, $hash) {
            /** @var User|null $held */
            $held = User::query()->whereKey($u->getKey())->lockForUpdate()->first();
            if ($held === null || ! in_array($hash, $stored = self::stored($held), true)) return false;
            $left = array_values(array_diff($stored, [$hash]));
            $held->forceFill(['recovery_codes' => $left])->saveQuietly();
            // ما في يد السائل يقول الباقي، وحفظُه بعد هذا لا يعيد ما رُفع
            $u->forceFill(['recovery_codes' => $left])->syncOriginalAttribute('recovery_codes');

            return true;
        });
    }

    /** البصماتُ الصالحة: ما استُورد من نظامٍ آخر بغير تجزئةٍ نعرفها لا يُعدّ رمزاً @return list<string> */
    private static function stored(User $u): array
    {
        return array_values(array_filter((array) $u->recovery_codes, fn ($h) => is_string($h) && password_get_info($h)['algo'] !== null));
    }
}
