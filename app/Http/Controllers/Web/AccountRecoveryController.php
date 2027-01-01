<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AccountRecovery;
use App\Models\User;
use App\Support\Access\Recovery\Recoveries;
use App\Support\Access\Recovery\RecoveryTerms;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Security\Escalation;
use App\Support\Security\Totp;
use Illuminate\Http\Request;

/** أبوابُ استرداد الحساب بشخصين: صفحتُه عند مديري المستخدمين، والرابطان اللذان يصلان صاحبَه. والحكمُ كلُّه في `Recoveries` */
class AccountRecoveryController extends Controller
{
    /** الحقُّ أوّلاً: من لا يفكّ قفلَ الحساب لا يستردّه ولا يقرأ عنه */
    private function gate(User $user): User
    {
        $me = auth()->user();
        abort_unless($me instanceof User && hub_flag($me, 'users'), 403);
        abort_unless(RecoveryTerms::on(), 404);
        if ($lack = Escalation::beyondAccount($me, $user)) abort(403, Escalation::refusal($lack, $user));
        abort_unless(Escalation::shares($me, $user), 403, 'هذا الحساب في شركاتٍ ليست من شركاتك.');

        return $me;
    }

    public function show(User $user)
    {
        $me = $this->gate($user);
        $q = AccountRecovery::query()->where('user_id', $user->id);
        $q->orderByDesc('created_at')->orderByDesc('id')->limit(10);
        $all = $q->get();
        $live = $all->first(fn (AccountRecovery $r) => $r->isLive());
        $why = $live === null ? Recoveries::cannotOpen($me, $user) : ($live->state === AccountRecovery::WAITING ? Recoveries::cannotApprove($me, $live) : null);

        return view('users.recovery', ['u' => $user, 'live' => $live, 'past' => $all->reject(fn (AccountRecovery $r) => $r->isLive())->values(), 'why' => $why === null ? null : Recoveries::REASONS[$why],
            'hideMail' => FieldMask::hidden('users', 'email'), 'names' => User::withTrashed()->whereIn('id', $all->flatMap(fn (AccountRecovery $r) => [$r->opened_by, $r->approved_by, $r->ended_by])->filter()->unique()->all())->pluck('name', 'id')->all()]);
    }

    public function open(Request $r, User $user)
    {
        $me = $this->gate($user);
        $d = $r->validate(['reason' => 'required|string|max:500', 'checked' => 'required|string|max:500']);
        if ($resp = hub_require_stepup(route('users.recovery', $user, false))) return $resp;

        return $this->back($user, Recoveries::open($me, $user, $d['reason'], $d['checked']), 'فُتح الاسترداد وأُغلق الحساب. أُخبر صاحبُه، وينتظر موافقةَ شخصٍ ثانٍ.');
    }

    public function approve(Request $r, User $user, AccountRecovery $recovery)
    {
        $me = $this->gate($user);
        abort_unless($recovery->user_id === $user->id, 404);
        $d = $r->validate(['seen' => 'required|string|size:64']);
        if ($resp = hub_require_stepup(route('users.recovery', $user, false))) return $resp;

        return $this->back($user, Recoveries::approve($me, $recovery, $d['seen']), 'وافقتَ. أُرسل الرابط إلى بريد صاحب الحساب، ويعمل بعد ساعتين.');
    }

    public function end(Request $r, User $user, AccountRecovery $recovery)
    {
        $me = $this->gate($user);
        abort_unless($recovery->user_id === $user->id, 404);
        $d = $r->validate(['why' => 'required|string|max:500']);

        return $this->back($user, Recoveries::end($me, $recovery, $d['why']), 'أُوقف الاسترداد، وعاد الحساب كما كان.');
    }

    private function back(User $user, ?string $no, string $ok)
    {
        $to = redirect()->route('users.recovery', $user);

        return $no === null ? $to->with('ok', $ok) : $to->withInput()->with('err', Recoveries::REASONS[$no]);
    }

    // ── صاحبُ الحساب، بلا دخول ──

    public function link(string $token)
    {
        $r = Recoveries::forLink($token);
        $works = $r !== null && $r->works_at?->isFuture() !== true;
        $secret = $works ? Recoveries::secret($r) : null;

        return $this->page('auth.recover', ['r' => $r, 'token' => $token, 'secret' => $secret,
            'uri' => $secret === null ? null : Totp::uri($secret, (string) $r?->email, (string) setting('app.name', config('app.name')))], $r === null ? 410 : 200);
    }

    public function finish(Request $r, string $token)
    {
        $d = $r->validate(['password' => 'required|string|max:200', 'code' => 'required|string|max:20']);
        $row = Recoveries::forLink($token);
        if ($row === null) return redirect()->route('recover.show', $token);
        if (($no = Recoveries::finish($row, $d['password'], $d['code'])) !== null) return redirect()->route('recover.show', $token)->withErrors(['code' => $no]);

        return redirect()->route('login')->with('ok', 'فُعّل التحقق بخطوتين على تطبيقك الجديد. ادخل الآن بكلمتك ورمزه.');
    }

    public function stopPage(string $token)
    {
        return $this->page('auth.recover_stop', ['r' => $r = Recoveries::stopFor($token), 'token' => $token], $r === null ? 410 : 200);
    }

    public function stop(string $token)
    {
        $r = Recoveries::stopFor($token);
        if ($r === null || ! Recoveries::stop($r)) return redirect()->route('recover.stop', $token);

        return redirect()->route('login')->with('ok', 'أُوقف الاسترداد وعاد حسابك كما كان. إن لم تطلبه فغيّر كلمة مرورك وأبلغ مسؤول النظام.');
    }

    /** @param array<string, mixed> $with */
    private function page(string $view, array $with, int $status)
    {
        return response()->view($view, $with, $status)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
