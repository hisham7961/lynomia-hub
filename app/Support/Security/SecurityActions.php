<?php

namespace App\Support\Security;

use App\Models\User;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\DB;

/**
 * أفعالُ مركز الأمان المشتركة بين الويب (`SecurityController`) والجوال (`ops/security/*`) — نُقلت من
 * المتحكّم حرفاً. **التخويلُ والتصعيدُ عند المستدعي**: كلا السطحين يفحص المالكَ قبل النداء.
 */
final class SecurityActions
{
    /** مفتاحُ الفرملة ⇒ [الإعداد، اسمُه] */
    public const FREEZES = [
        'exports' => ['security.freeze_exports', 'تصدير البيانات'],
        'tokens'  => ['security.freeze_tokens', 'سكّ مفاتيح API'],
    ];

    /**
     * (WP-9.2) على الكاتب الواحد: الإبطالُ وقيدُ التدقيق وصفُّ التاريخ عنده. **والقيدُ هو حدثُ الأمن
     * نفسُه** (`SECURITY_POLICY_CHANGED`) لا قيدَ إعداداتٍ ثانياً. ورفعُ التجميد **حذفُ صفّ**: افتراضيُّ
     * المفتاح «مطفأ» فالحذفُ عودةٌ إليه لا انقلابُ حالة (critic #7).
     */
    public static function freeze(string $key, bool $on): void
    {
        [$setKey, $label] = self::FREEZES[$key];
        Settings::batch('security', function () use ($on, $setKey, $label) {
            $on ? Settings::put($setKey, '1', 'security', "تجميد {$label} من مركز الأمان")
                : Settings::forget($setKey, 'security', "رفع تجميد {$label} من مركز الأمان");
        }, ['action' => $on ? "تجميد {$label} (طوارئ)" : "رفع تجميد {$label}",
            'module' => null, 'name' => auth()->user()->name]);
    }

    /** إنهاءُ جلسةِ ويبٍ بعينها بختم الأثر وتدوير «تذكّرني» — `false` إن لم توجد */
    public static function revokeSession(string $id): bool
    {
        $s = DB::table('sessions_log')->where('id', $id)->first(['id', 'user_id', 'ip']);
        if (! $s) return false;

        $u = User::withTrashed()->find($s->user_id);
        if ($u) {
            Sessions::revokeOne($u, $id, 'إنهاء إداري من مركز الأمان');
        } else {
            // صاحبُ الجلسة زال من الجدول — يُوسَم الصفُّ بالختم نفسِه بلا تدوير
            DB::table('sessions_log')->where('id', $id)->update(Sessions::revocationStamp('إنهاء إداري من مركز الأمان'));
        }
        hub_audit('إنهاء جلسة', null, null, DB::table('users')->where('id', $s->user_id)->value('name') . ' — ' . ($s->ip ?: 'بلا عنوان'));

        return true;
    }
}
