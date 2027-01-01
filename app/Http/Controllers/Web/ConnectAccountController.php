<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\AsksTheEngine;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\Budgets;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\Moves;
use App\Support\Connect\Life\Proof;
use App\Support\Connect\Life\StorageDesk;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Said;
use App\Support\Connect\Shown\AccountPage;
use App\Support\Connect\Shown\TriedPage;
use App\Support\Platform\Counted;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * حسابٌ عند مزوّد من أوّل اسمٍ له إلى يومه الأخير. المنطقُ في `App\Support\Connect\Life`، وما يُعرض في `Shown\AccountPage`.
 *
 * والأبوابُ التي تمسّ حقّاً أو تفصل أو تعتمد تسأل عن الهويّة. والرفضُ والسحبُ لا يسألان: كلاهما يُغلق ولا يفتح.
 */
class ConnectAccountController extends Controller
{
    use AsksTheEngine;

    public function __construct(private readonly AccountDesk $desk, private readonly Moves $moves, private readonly Proof $proof) {}

    public function store(Request $r, Manifests $manifests)
    {
        $user = $this->keeper($r);
        $company = hub_str($r->input('company'));
        abort_unless(Keepers::holds($user, $company), 404);

        return $this->tell(function () use ($r, $user, $company, $manifests) {
            $provider = hub_str($r->input('provider'));
            // موصلٌ كُتب هنا له مضيفٌ لم يسمّه Hub، فيُعرف من أين جاء قبل أن يُبدأ به
            $account = $this->desk->draft($company, $provider, hub_str($r->input('name')), (array) $r->input('settings', []), $user, $manifests->originOf($provider, $company) ?? ConnectAccount::SHIPPED);

            return redirect()->route('connect.account', $account->id)->with('ok', 'بدأ الحساب. لم يُسأل المزود عن شيء بعد.');
        });
    }

    public function show(Request $r, AccountPage $page, string $id)
    {
        $user = $this->reader($r);

        return view('connect.account', ['p' => $page->of(Keepers::account($user, $id), $user), 'keeps' => self::keeps($user), 'like' => $this->like($user)]);
    }

    /** الاسمُ وما كُتب للحساب. وتغييرُ ما كُتب ينهي حقَّه: أُعطي للمكان الذي كان */
    public function change(Request $r, string $id)
    {
        [$user, $account] = $this->open($r, $id);

        return $this->tell(function () use ($r, $user, $account): string {
            $now = $this->desk->change($account, hub_str($r->input('name')), $r->has('settings') ? (array) $r->input('settings') : null, $r->integer('seen'), $user);

            return (array) $now->settings == (array) $account->settings ? 'حُفظ' : 'حُفظ. تغيّر ما يخص الحساب، فانتهت صلاحيته: امنحها من جديد.';
        });
    }

    /** المفتاحُ يدخل ولا يعود: لا إلى حقلٍ ولا رسالةٍ ولا جلسة */
    public function right(Request $r, string $id)
    {
        [$user, $account] = $this->open($r, $id);
        if ($stop = hub_require_stepup()) return $stop;
        $secrets = array_filter((array) $r->input('secrets', []), static fn (mixed $one): bool => ! is_string($one) || trim($one) !== '');
        $ends = self::day($r, 'ends_on')?->endOfDay();
        $seen = $r->integer('seen');

        return $this->tell(function () use ($account, $secrets, $ends, $seen, $user) {
            if (AccountPage::wayOfARight($account) === 'give') {
                $this->desk->giveSecrets($account, $secrets, $ends, $seen, $user);

                return 'حُفظت الصلاحية مشفرة ولن تُعرض مرة أخرى. انظر الآن ما في الحساب.';
            }

            return $this->takenUp(AccountPage::wayOfARight($account) === 'renew' ? $this->moves->renew($account, $secrets, $ends, $seen, $user) : $this->moves->rotate($account, $secrets, $ends, $seen, $user), $user);
        });
    }

    public function endRight(Request $r, string $id)
    {
        [$user, $account] = $this->open($r, $id);

        return $this->tell(function () use ($account, $user): string {
            $this->desk->takeBackSecrets($account, $user);

            return 'سُحبت الصلاحية ومُحيت من هنا. ولا يُقرأ شيء من الحساب حتى تُمنح من جديد.';
        });
    }

    /** يذهب إلى صفحة المزوّد نفسِه ليعطي الحقَّ هناك */
    public function consent(Request $r, string $id)
    {
        [$user, $account] = $this->open($r, $id);
        if ($stop = hub_require_stepup()) return $stop;

        return $this->tell(fn () => redirect()->away($this->desk->consentPage($account, $user)));
    }

    /**
     * عاد من صفحة المزوّد. وأنّه هو من بدأ يُثبته ما عاد به: كلمةٌ تُستعمل مرّةً ولهذا الشخص وحده.
     * والجوابُ تحويلٌ دائماً، فلا يبقى ما في العنوان أمام أحد.
     */
    public function back(Request $r)
    {
        [$state, $code] = [hub_str($r->query('state')), hub_str($r->query('code')) ?: null];
        // تكتب الجلسةُ عنوانَ آخر صفحة: لا يُكتب فيها ما أعطاه المزوّد
        $r->server->remove('QUERY_STRING');
        $user = $this->keeper($r);
        $account = Keepers::account($user, explode('.', $state)[1] ?? '', true);
        $page = route('connect.account', $account->id);
        $isAgain = $account->state === ConnectAccount::NEEDS_AUTHORITY;

        try {
            $now = $this->desk->consented($account, $state, $code, $user);
            if (! $isAgain || $now->state !== ConnectAccount::AUTHORISED) return redirect()->to($page)->with('ok', 'وصلت الصلاحية وحُفظت مشفرة. انظر الآن ما في الحساب.');
            $did = $this->moves->renew($now, null, null, $now->lock_version, $user);

            return redirect()->to($page)->with($did['stopped'] === null ? 'ok' : 'warn', $did['stopped'] === null ? 'وصلت الصلاحية الجديدة وقرأت صفحة، وعادت القراءة من حيث توقفت.' : 'وصلت الصلاحية الجديدة. '.Said::problem($did['stopped']));
        } catch (\DomainException $not) {
            return redirect()->to($page)->with('err', $not->getMessage());
        }
    }

    /** يُسأل المزوّدُ عمّا في الحساب، وعن مدى الحقّ حيث يقوله */
    public function look(Request $r, string $id)
    {
        [$user, $account] = $this->open($r, $id);

        return $this->tell(function () use ($account, $user) {
            $told = $this->desk->findSources($account, $user);
            if ($told['reach']['too_wide'] !== []) return back()->with('err', 'هذه الصلاحية تستطيع أكثر من القراءة، فأُوقف الحساب: '.implode('، ', $told['reach']['too_wide']).'. ضيّقها لدى المزود ثم امنحها من جديد.');
            $said = 'أجاب المزود'.($told['name'] === null ? '' : ' عن «'.$told['name'].'»').'. وُجد فيه: '.Counted::of($told['found'], 'source').'.'.($told['elsewhere'] > 0 ? ' ومنها ما أُسند إلى شركة أخرى: '.$told['elsewhere'].'.' : '');

            return $told['reach']['missing'] === [] ? $said : back()->with('ok', $said)->with('warn', 'الصلاحية لا تشمل كل ما يُقرأ. ينقصها: '.implode('، ', $told['reach']['missing']));
        });
    }

    /** صفحةٌ واحدةٌ من الحساب الآن، تُعرض في الجواب نفسِه ولا تُحفظ */
    public function test(Request $r, string $id)
    {
        [$user, $account] = $this->open($r, $id);
        $source = hub_str($r->input('source'));
        // مصدرٌ من هذا الحساب نفسِه. ولمن أُسند لا يغيّر شيئاً: صفوفُه لا تُعرض إلا لمن يقرؤها
        $source = $source === '' ? null : ConnectSource::query()->where('connect_account_id', $account->id)->whereKey($source)->firstOrFail();

        return $this->tell(function () use ($r, $account, $source, $user): Response {
            $did = $this->moves->test($account, $source, hub_str($r->input('dataset')) ?: null, $user);

            return $this->tried($did['account'], $did['page'], $did['change'], $user);
        });
    }

    /** نظر شخصٌ فيما جاء وقال إنّه صحيح */
    public function confirm(Request $r, string $id)
    {
        [$user, $account] = $this->open($r, $id);

        return $this->tell(function () use ($r, $account, $user): string {
            $change = ConnectChange::query()->where('connect_account_id', $account->id)->whereKey($r->integer('change'))->firstOrFail();
            $this->proof->confirm($account, $change, $r->boolean('is_trial'), $user);

            return 'سُجّل باسمك أن ما قُرئ صحيح.';
        }, route('connect.account', $account->id));
    }

    public function act(Request $r, string $id)
    {
        [$user, $account] = $this->open($r, $id);
        $do = hub_str($r->input('do'));
        if (in_array($do, ['disconnect', 'retire', 'allow'], true) && ($stop = hub_require_stepup())) return $stop;
        $seen = $r->integer('seen');
        $why = hub_str($r->input('why'));

        return $this->tell(function () use ($r, $do, $account, $why, $seen, $user): string {
            [$_, $said] = match ($do) {
                'activate' => [$this->moves->activate($account, $seen, $user), 'شُغّلت القراءة. تبدأ خلال دقيقة، ولا يتغير شيء عند المزود.'],
                'pause' => [$this->moves->pause($account, $why, $seen, $user), 'أُوقفت القراءة. وما قُرئ يبقى.'],
                'resume' => [$this->moves->resume($account, $seen, $user), 'استؤنف الحساب.'],
                'disconnect' => [$this->moves->disconnect($account, $why, $seen, $user), 'فُصل الحساب ومُحيت صلاحيته من هنا. وما قُرئ يبقى.'],
                'retire' => [$this->moves->retire($account, $this->goesOnWith($r, $user), $seen, $user), 'انتهى الحساب مع موصله. وما قُرئ يبقى.'],
                'allow' => [$this->moves->allow($account, array_map(hub_str(...), array_values((array) $r->input('rights', []))), $seen, $user), 'سُجّلت موافقتك على مدى الصلاحية.'],
                default => abort(422),
            };

            return $said;
        });
    }

    /** ما يُسمح به للأسئلة التي تكلّف: يقترحه شخصٌ ويعتمده غيرُه */
    public function budget(Request $r, Budgets $budgets, string $id)
    {
        [$user, $account] = $this->open($r, $id);
        $do = hub_str($r->input('do'));
        if ($do === 'approve' && ($stop = hub_require_stepup())) return $stop;

        return $this->tell(function () use ($r, $budgets, $do, $account, $user): string {
            [$_, $said] = match ($do) {
                'propose' => [$budgets->propose($account, hub_str($r->input('amount')), hub_str($r->input('why')), $user), 'سُجّل الاقتراح، ويعتمده شخص غيرك.'],
                'approve' => [$budgets->decide($account, $r->integer('budget'), true, $user), 'اعتُمد المبلغ.'],
                'refuse' => [$budgets->decide($account, $r->integer('budget'), false, $user), 'رُفض المبلغ.'],
                'end' => [$budgets->end($account, $user), 'انتهى المبلغ. ولا يُسأل سؤال له كلفة حتى يُعتمد غيره.'],
                default => abort(422),
            };

            return $said;
        });
    }

    /** مخزنٌ يضع فيه المزوّدُ تقاريرَه. يُسأل عنه مرّة */
    public function storage(Request $r, StorageDesk $storages, string $id)
    {
        [$user, $account] = $this->open($r, $id);
        $isApproved = hub_str($r->input('do')) === 'approve';
        if ($isApproved && ($stop = hub_require_stepup())) return $stop;

        return $this->tell(function () use ($r, $storages, $account, $isApproved, $user): string {
            $storages->decide($account, $r->integer('storage'), $isApproved, hub_str($r->input('host')), $user);

            return $isApproved ? 'سُمح بجلب التقارير من هذا المخزن.' : 'لا يُجلب شيء من هذا المخزن.';
        });
    }

    /** @return array{User, ConnectAccount} */
    private function open(Request $r, string $id): array
    {
        $user = $this->keeper($r);

        return [$user, Keepers::account($user, $id, true)];
    }

    /** الحسابُ الذي يقول ما كان يقوله المنتهي. اختياريّ */
    private function goesOnWith(Request $r, User $user): ?ConnectAccount
    {
        $id = hub_str($r->input('goes_on_with'));

        return $id === '' ? null : Keepers::account($user, $id, true);
    }

    /** @param  array{account: ConnectAccount, stopped: ?string, page: array<string, mixed>|null}  $did */
    private function takenUp(array $did, User $user)
    {
        $why = $did['stopped'] === null ? null : Said::problem($did['stopped']);
        if ($did['page'] === null) return back()->with($why === null ? 'ok' : 'warn', 'حُفظت الصلاحية الجديدة مكان القديمة.'.($why === null ? '' : ' '.$why));
        $tested = ConnectChange::query()->where('connect_account_id', $did['account']->id)->where('what', 'tested')->latest('id')->firstOrFail();

        return $this->tried($did['account'], $did['page'], $tested->id, $user, $why);
    }

    /** @param  array<string, mixed>  $page */
    private function tried(ConnectAccount $account, array $page, int $change, User $user, ?string $why = null): Response
    {
        $line = ConnectChange::query()->findOrFail($change);
        $whyNot = $this->proof->whyNotSaidBy($user, $account, $line);

        // لا يحفظها متصفّحٌ ولا وسيط
        return response()->view('connect.tried', ['account' => $account, 't' => TriedPage::of($page, (bool) ($line->facts['is_shown'] ?? false)), 'change' => $change, 'isTrial' => (bool) ($line->facts['is_trial'] ?? true), 'whyNot' => $whyNot === null ? null : Said::problem($whyNot), 'why' => $why])
            ->header('Cache-Control', 'no-store, private');
    }
}
