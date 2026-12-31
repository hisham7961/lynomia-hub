<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\MobileSession;
use App\Models\UserDevice;
use App\Support\Mobile\MobileSessionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * أمني ذاتي (v2.367): جلساتي وأجهزتي — لكلِّ مستخدمٍ على نفسه.
 *
 * كان إبطالُ الجلسات حكراً على المالك في مركز الأمن؛ فمن سُرقت جلستُه لم يكن
 * يملك طردَ المهاجم بيده. هنا يرى المستخدمُ جلساتِه وأجهزتَه الحيّة ويُبطلها —
 * على **صفوفه هو حصراً**، فلا وصولَ إلى جلسة أحدٍ سواه.
 */
class MySecurityController extends Controller
{
    public function index()
    {
        $u = auth()->user();
        $mine = (string) session('hub.sl', '');

        $sessions = DB::table('sessions_log')->where('user_id', $u->id)
            ->orderByDesc('last_seen_at')->limit(40)
            ->get(['id', 'device', 'device_id', 'ip', 'started_at', 'last_seen_at', 'revoked'])
            ->map(function ($s) use ($mine) {
                // (WP-4.4) عتبةُ الحياة من الثابت الواحد Sessions::LIVE_MIN — لا نسخةً رابعة
                $s->live = ! $s->revoked && $s->last_seen_at
                    && now()->diffInMinutes($s->last_seen_at) < \App\Support\Security\Sessions::LIVE_MIN;
                $s->mine = $s->id === $mine;

                return $s;
            });

        // والتطبيقُ على هواتفه: كلُّ تجديدٍ لرمزها صفٌّ جديد، فالمفتوحُ منها ما لم يُنهَ ولم ينتهِ رمزُ تجديده
        $phones = MobileSession::where('user_id', $u->id)->whereNull('revoked_at')->where('refresh_expires_at', '>', now())
            ->orderByDesc('last_used_at')->orderByDesc('id')->limit(40)->get()->load('installation');

        $devices = \Illuminate\Support\Facades\Schema::hasTable('user_devices')
            ? UserDevice::where('user_id', $u->id)->orderByDesc('last_seen_at')->get()
            : collect();

        // خطرُ جلستك الحالية — مفسَّراً بعوامله لا رقماً أعمى
        $risk = \App\Support\Security\Risk::session($u);

        // مفاتيحُ المرور المسجَّلة (Passkeys) — إن كانت الميزةُ مفعَّلة
        $passkeys = ((string) setting('auth.passkeys_on', '1') === '1'
            && \Illuminate\Support\Facades\Schema::hasTable('webauthn_credentials'))
            ? \App\Models\WebauthnCredential::where('user_id', $u->id)->orderByDesc('created_at')->get()
            : collect();

        return view('security.mine', compact('sessions', 'phones', 'devices', 'risk', 'passkeys') + ['links' => \App\Support\Access\Sso\SsoLinks::of($u)]);
    }

    /** (WP-4.4) عبر سكّة `Sessions` الواحدة — ختمُ الأثر (revoked_at/by/reason) والتدوير معاً */
    public function revokeSession(string $id)
    {
        $u = auth()->user();
        $s = DB::table('sessions_log')->where('id', $id)->where('user_id', $u->id)->first(['id', 'ip']);
        if ($s === null) return $this->revokePhone($id);

        \App\Support\Security\Sessions::revokeOne($u, $id, 'إنهاء ذاتي لجلسة');
        hub_audit('إنهاء جلستي', null, null, ($s->ip ?: 'بلا عنوان'));

        return back()->with('ok', '🔌 أُنهيت الجلسة — يخرج جهازُها عند أول طلب');
    }

    /** جلسةُ التطبيق على هاتفٍ من هواتفه: يخرج، وتسكت إشعاراتُه */
    private function revokePhone(string $id): \Illuminate\Http\RedirectResponse
    {
        $s = MobileSession::where('user_id', auth()->id())->whereNull('revoked_at')->findOrFail($id);
        MobileSessionService::revokeSession($s, 'إنهاء ذاتي لجلسة');
        hub_audit('إنهاء جلستي', null, null, 'التطبيق: ' . ($s->last_ip ?: 'بلا عنوان'));

        return back()->with('ok', '🔌 أُنهيت جلسةُ التطبيق — يخرج هاتفُها عند أول طلب، وتسكت إشعاراتُه');
    }

    /** (WP-4.4) «إنهاءُ الباقي» عبر السكّة الواحدة — جلستي الحالية تبقى ويموت سواها */
    public function revokeOthers()
    {
        $u = auth()->user();
        $mine = (string) session('hub.sl', '');
        $n = \App\Support\Security\Sessions::closeAll($u, 'إنهاء بقية أجهزتي', $mine !== '' ? $mine : null);
        hub_audit('إنهاء جلساتي الأخرى', null, null, "{$n} جلسة");

        return back()->with('ok', "🔌 أُنهيت {$n} جلسة على أجهزتك الأخرى ومنها التطبيق — جلستُك الحالية باقية");
    }

    public function trustDevice(string $id)
    {
        $dev = UserDevice::where('id', $id)->where('user_id', auth()->id())->firstOrFail();
        $dev->update(['trust' => 'موثوق']);
        hub_audit('توثيق جهازي', null, $dev->id, $dev->label);

        return back()->with('ok', '✅ وُثّق الجهاز');
    }

    public function revokeDevice(string $id)
    {
        $u = auth()->user();
        $dev = UserDevice::where('id', $id)->where('user_id', $u->id)->firstOrFail();
        // إبطالُ الجهاز يبطل جلساتِه دفعةً — بختم الأثر الموحَّد نفسِه (WP-4.4)
        DB::table('sessions_log')->where('user_id', $u->id)
            ->where('device_id', $dev->id)->where('revoked', false)
            ->update(\App\Support\Security\Sessions::revocationStamp('إبطال جهاز'));
        $u->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
        $dev->update(['trust' => 'مبطَل']);
        $dev->delete();
        hub_audit('إبطال جهازي', null, $dev->id, $dev->label);

        return back()->with('ok', '🔌 أُبطل الجهاز وأُنهيت جلساتُه — يعود «معلّقاً» إن سُجّل الدخول منه ثانيةً');
    }
}
