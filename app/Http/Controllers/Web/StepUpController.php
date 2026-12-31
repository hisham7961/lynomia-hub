<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Security\StepUp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * شاشة تصعيد المصادقة (المرحلة ج): يُعيد المستخدمُ تحقّقَه قبل فعلٍ حسّاس،
 * فتُختم نافذةٌ قصيرةٌ يعمل ضمنها. الرابطُ يحمل `next` — الوجهةَ بعد النجاح.
 */
class StepUpController extends Controller
{
    public function show(Request $r)
    {
        $u = auth()->user();
        if (StepUp::fresh()) {
            self::keepForm($r);

            return redirect(self::safeNext($r->query('next')));
        }

        self::keepForm($r);

        // مفاتيحُ المرور بديلٌ للتصعيد: إن كان للمستخدم مفتاحٌ مسجَّلٌ والميزةُ مفعَّلة
        $hasPasskeys = (string) setting('auth.passkeys_on', '1') === '1'
            && \Illuminate\Support\Facades\Schema::hasTable('webauthn_credentials')
            && \App\Models\WebauthnCredential::where('user_id', $u->id)->exists();

        return view('security.stepup', [
            'method' => StepUp::method($u),
            'next' => self::safeNext($r->query('next')),
            'minutes' => StepUp::windowMinutes(),
            'hasPasskeys' => $hasPasskeys,
        ]);
    }

    public function verify(Request $r)
    {
        self::keepForm($r);
        $u = auth()->user();
        // ٥ محاولات بالدقيقة — تصعيدٌ لا بابٌ للتخمين
        $key = 'stepup:' . $u->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->with('err', 'محاولات كثيرة — انتظر دقيقة ثم أعد المحاولة');
        }

        $r->validate(['answer' => ['required', 'string', 'max:200']]);

        if (! StepUp::verify($u, hub_str($r->input('answer')))) {
            RateLimiter::hit($key, 60);
            hub_audit(StepUp::AUDIT_FAILURE, null, null, $u->name);

            return back()->with('err', StepUp::method($u) === 'totp'
                ? 'الرمز غير صحيح أو انتهى'
                : 'كلمة المرور غير صحيحة')->with('next', self::safeNext($r->input('next')));
        }

        RateLimiter::clear($key);
        hub_audit('تصعيد مصادقة ناجح', null, null, $u->name);

        return redirect(self::safeNext($r->input('next')))->with('ok', '✅ أُكّدت هويتك — أعد الفعل الآن');
    }

    /** نموذجٌ ينتظر التأكيدَ يبقى مكتوباً في هذه الشاشة ومحاولاتها حتى يُعاد إليه (`hub_require_stepup`) */
    private static function keepForm(Request $r): void
    {
        $r->session()->keep(['_old_input']);
    }

    /** الوجهة الآمنة: مسارٌ داخليٌّ فقط — لا إعادةَ توجيهٍ خارجية */
    protected static function safeNext($next): string
    {
        $next = (string) $next;
        if ($next === '' || ! str_starts_with($next, '/') || str_starts_with($next, '//')) {
            return route('dashboard', absolute: false);
        }

        return $next;
    }
}
