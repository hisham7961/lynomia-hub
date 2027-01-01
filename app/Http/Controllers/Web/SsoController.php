<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Access\Sso\IdToken;
use App\Support\Access\Sso\Provider;
use App\Support\Access\Sso\SsoLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** الدخولُ بحسابٍ عند مزوّدٍ واحد (OIDC)، وربطُه من داخل الحساب. مطفأٌ حتى يضبطه المالك */
class SsoController extends Controller
{
    /** ما ينتظره هذا المتصفّحُ من المزوّد */
    private const KEY = 'sso.asked';

    private const MINUTES = 10;

    public function start(Request $r)
    {
        abort_unless(Provider::on(), 404);

        return $this->leave($r, null) ?? redirect()->route('login')->withErrors(['email' => 'تعذّر الوصول إلى مزوّد الدخول. ادخل بكلمة مرورك.']);
    }

    public function link(Request $r)
    {
        abort_unless(Provider::on(), 404);
        $u = $this->me();
        if ($resp = hub_require_stepup(route('mysec.index', [], false))) return $resp;
        if (($no = SsoLinks::cannotLink($u)) !== null) return back()->with('err', $no);

        return $this->leave($r, (string) $u->id) ?? back()->with('err', 'تعذّر الوصول إلى مزوّد الدخول.');
    }

    /** الفكُّ يضيّق فلا يسأل تأكيداً، ويبقى ولو أُطفئت الميزة */
    public function unlink(string $id)
    {
        abort_unless(SsoLinks::unlink($this->me(), $id), 404);

        return back()->with('ok', 'فُكّ الربط. لا يُدخَل حسابك بذلك الحساب بعد الآن.');
    }

    public function back(Request $r)
    {
        abort_unless(Provider::on(), 404);
        $asked = $r->session()->pull(self::KEY);   // مرّةً واحدة، نجح أو لم ينجح
        $state = hub_str($r->query('state'));
        $mine = is_array($asked) && $state !== '' && hash_equals((string) ($asked['state'] ?? ''), $state) && (int) ($asked['until'] ?? 0) > now()->timestamp;
        $for = $mine ? ($asked['for'] ?? null) : null;
        $code = hub_str($r->query('code'));
        $token = $mine && $code !== '' ? Provider::exchange($code, (string) $asked['verifier']) : null;
        $who = $token === null ? null : IdToken::read($token, (string) $asked['nonce']);
        // من طلب الربطَ هو من يكمله، وفي جلسته
        if ($for !== null || Auth::check()) return $this->backInside($for, $who);
        if ($who === null) {
            if ($token !== null) hub_audit(SsoLinks::REFUSED, null, null, null, ['after' => ['why' => 'هويّة لم تصحّ']]);

            return $this->no('لم يكتمل الدخول من مزوّد الدخول. أعد المحاولة، أو ادخل بكلمة مرورك.');
        }
        $u = SsoLinks::owner($who);
        if ($u === null) {
            hub_audit(SsoLinks::REFUSED, null, null, null, ['after' => ['why' => 'غير مربوط']]);

            return $this->no('ذلك الحساب غير مربوط بحسابٍ هنا. ادخل بكلمة مرورك، ثم اربطه من «جلساتي وأجهزتي».');
        }
        if (($no = SsoLinks::refusal($u, (string) $r->ip())) !== null) {
            hub_audit(SsoLinks::REFUSED, 'users', $u->id, $u->name, ['user_id' => $u->id, 'after' => ['why' => $no]]);

            return $this->no($no);
        }
        // المزوّدُ أثبت الخطوةَ الأولى وحدَها، والثانيةُ عندنا
        if ($u->totp_enabled) {
            SsoLinks::used($who);
            $r->session()->put('2fa:uid', $u->id);
            $r->session()->regenerate();
            hub_audit('تحدّي التحقق بخطوتين', null, null, $u->name, ['user_id' => $u->id]);

            return redirect()->route('login.otp');
        }
        SsoLinks::used($who);
        Auth::login($u, remember: false);

        return app(AuthController::class)->finishLogin($u, $r, 'مزوّد الدخول');
    }

    /** @param array{subject: string, email: ?string}|null $who */
    private function backInside(?string $for, ?array $who): RedirectResponse
    {
        if (! Auth::check()) return $this->no('انتهت جلستك قبل أن يكتمل الربط. ادخل ثم أعد الربط.');
        if ($for === null) return redirect()->to(hub_home_url($this->me()));
        $no = $for !== (string) Auth::id() || $who === null ? 'لم يكتمل الربط. أعد المحاولة.' : SsoLinks::link($this->me(), $who);
        $to = redirect()->route('mysec.index');

        return $no === null ? $to->with('ok', 'رُبط الحساب. تدخل به من شاشة الدخول.') : $to->with('err', $no);
    }

    private function leave(Request $r, ?string $for): ?RedirectResponse
    {
        [$state, $nonce, $verifier] = [Str::random(48), Str::random(48), Str::random(64)];
        $to = Provider::door($state, $nonce, $verifier);
        if ($to === null) return null;
        $r->session()->put(self::KEY, ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'for' => $for, 'until' => now()->addMinutes(self::MINUTES)->timestamp]);

        return redirect()->away($to);
    }

    private function me(): User
    {
        $u = auth()->user();
        abort_unless($u instanceof User && $u->exists, 403);

        return $u;
    }

    private function no(string $why): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => $why]);
    }
}
