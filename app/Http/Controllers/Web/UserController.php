<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\CompanyGrantDesk;
use App\Support\Access\CompanyGrants;
use App\Support\Access\CompanyReach;
use App\Support\Access\Recovery\RecoveryTerms;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Security\Escalation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    protected function gate(): void
    {
        abort_unless(hub_flag(auth()->user(), 'users'), 403);
    }

    /**
     * حارس التصعيد.
     *
     * الشاشة محروسةٌ براية `users` وحدها لا بالملكية، و`role_id` كان يُتحقَّق
     * منه بـ`exists:roles,id` فقط — فمن يملك «إدارة المستخدمين» يمنح نفسه
     * **دور المالك** بنقرة، أو يفتح حساب مالكٍ قائم فيبدّل كلمة مروره ويستولي
     * عليه، أو يوقف المالكين جميعاً. رايةٌ إدارية تصير مفتاح النظام كله.
     *
     * القاعدة: **الملكية لا يمنحها إلا مالك، ولا يمسّ حساب مالكٍ إلا مالك** — وما دونها
     * لا يُمنح إلا ممّن يملكه، ولا يغيّر أحدٌ دورَ حسابه (`Escalation::guardAssign`).
     */
    protected function guardEscalation(?string $roleId, ?User $target = null): void
    {
        if (hub_is_owner()) return;

        if ($target && $target->role?->is_owner) {
            abort(403, 'حساب مالكٍ لا يُعدَّل إلا بمالك');
        }
        if ($roleId && Role::whereKey($roleId)->value('is_owner')) {
            abort(403, 'منح دور المالك لا يكون إلا من مالك');
        }
        // مديرٌ محصورٌ بشركاتٍ لا يمسّ حساباً لا تجمعه به شركة: لا تعديلاً ولا حذفاً ولا استعادة
        if ($target && ! Escalation::shares(auth()->user(), $target)) {
            abort(403, 'هذا الحساب في شركاتٍ ليست من شركاتك — يديره مالكُ النظام أو من يرى شركاتِه');
        }
    }

    /**
     * **ما يُجمَّد من حسابٍ فيه ما لا يملكه المحرّر:** كلمتُه وبريدُه (تبديلُهما استيلاءٌ عليه)، ودورُه وشركاتُه
     * ومهلتُه وعناوينُه (وإلا أُضعف أوّلاً ثم أُخذ). ويبقى له الاسمُ والهاتفُ والمسمّى والإيقاف. وما لم يُرسَل لم
     * يتغيّر. وحدودُ دخول المرء نفسِه وضعها غيرُه، فلا يرفعها هو — كشركاته.
     */
    protected function guardHeld(array $data, User $target): void
    {
        $me = auth()->user();
        if (hub_is_owner($me)) return;
        $plain = fn (string $k, mixed $v): string => $k === 'expires_at' ? substr((string) $v, 0, 10) : trim((string) $v);
        $moved = fn (string ...$keys): bool => collect($keys)
            ->contains(fn ($k) => array_key_exists($k, $data) && $plain($k, $data[$k]) !== $plain($k, $target->{$k}));

        if ($target->is($me)) {
            abort_if($moved('expires_at', 'allowed_ips'), 403, 'مهلةُ حسابك وعناوينُه لا تغيّرها أنت — يغيّرها مالكُ النظام');

            return;
        }
        if (($lack = Escalation::beyondAccount($me, $target)) === null) return;

        $same = fn (array $x, array $y): bool => ! array_diff($x, $y) && ! array_diff($y, $x);
        abort_if(! empty($data['password']) || $moved('email', 'role_id', 'expires_at', 'allowed_ips')
            || (isset($data['companies']) && Escalation::beyondRights($me, $target) !== null
                && ! $same($data['companies'], (array) $target->companies))
            || (isset($data['company_reach']) && Escalation::beyondRights($me, $target) !== null && $data['company_reach'] !== $target->company_reach), 403, Escalation::refusal($lack, $target));
    }

    /**
     * الدورُ **إن تغيّر** لا يفوق مانحَه، ثم تأكيدُ الهويّة إن حمل الدورُ الجديد رايةً حسّاسة.
     * يعيد استجابةَ التأكيد، أو null إن جاز الحفظ.
     */
    protected function guardRole(array $data, ?User $target, string $next)
    {
        if ($target && (string) $target->role_id === (string) ($data['role_id'] ?? $target->role_id)) return null;

        $role = Role::findOrFail($data['role_id']);
        Escalation::guardAssign(auth()->user(), $role, $target);

        return Escalation::sensitive($role) ? hub_require_stepup($next, true) : null;
    }

    public function index(Request $r)
    {
        $this->gate();

        // تبويبُ السلّة: حساباتٌ محذوفةٌ ناعماً تُستعاد — رسائلُ النظام تُحيل إليها
        // (StaffController)، فوجودُها ليس ترفاً بل إتمامُ وعدٍ قائم.
        $trash = $r->input('trash') === '1';
        $hid = self::hiddenColumns();   // والتصفيةُ بالمحجوب تكشفه صفّاً صفّاً، فلا تُقرأ

        $users = User::with('role')
            ->when($trash, fn ($q) => $q->onlyTrashed())
            ->when($r->input('q'), fn ($q, $t) => $q->where(fn ($w) => $w->where('name', 'LIKE', "%$t%")
                ->when(! isset($hid['email']), fn ($x) => $x->orWhere('email', 'LIKE', "%$t%"))))
            ->when(isset($hid['role_id']) ? null : $r->input('role'), fn ($q, $v) => $q->where('role_id', $v))
            ->when(isset($hid['status']) ? null : $r->input('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($r->input('twofa') === 'off', fn ($q) => $q->where('totp_enabled', 0))
            ->when($r->input('twofa') === 'on', fn ($q) => $q->where('totp_enabled', 1))
            ->when($r->input('idle'), fn ($q) => $q->where(fn ($w) => $w->whereNull('last_login_at')
                ->orWhere('last_login_at', '<', now()->subDays(60))))
            ->orderBy('name')->paginate(25)->withQueryString();

        // جلساتٌ حيّة لكل مستخدم — «من هو داخلٌ الآن» سؤالٌ إداريّ لا أمنيّ فقط
        $live = DB::table('sessions_log')->where('revoked', false)
            ->where('last_seen_at', '>=', now()->subMinutes(30))
            ->whereIn('user_id', $users->pluck('id'))
            ->groupBy('user_id')->pluck(DB::raw('COUNT(*)'), 'user_id');

        return view('users.index', ['users' => $users, 'live' => $live, 'trash' => $trash, 'hid' => $hid,
            'strangers' => Escalation::strangers(auth()->user(), $users->getCollection()),
            'trashCount' => User::onlyTrashed()->count(),
            'roles' => Role::orderBy('name')->pluck('name', 'id')]);
    }

    /**
     * أعمدةُ الحساب المحجوبةُ عن القارئ في هذه الشاشة. وعمودُ المسمّى والانتهاء والعناوين هنا
     * غيرُ عمودها في سجل الوحدات، فالحجبُ بمفتاح الحقل والقيمةُ من عمودها.
     *
     * @return array<string, true>
     */
    private static function hiddenColumns(): array
    {
        $of = ['email' => 'email', 'phone' => 'phone', 'job_title' => 'title', 'role_id' => 'roleId', 'status' => 'status', 'expires_at' => 'expiry', 'allowed_ips' => 'allowedIp'];

        return array_map(fn () => true, array_filter($of, fn ($key) => FieldMask::hidden('users', $key)));
    }

    /** خاناتُ العزل في النموذج: شركاتُ المحرّر وحدَها إن كان محصوراً، فما عداها لا يُضاف من عنده ولا يُنزع */
    protected function companies()
    {
        $mine = hub_company_ids();

        return \App\Models\Company::whereNull('deleted_at')->when($mine !== null, fn ($q) => $q->whereIn('id', $mine))
            ->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id');
    }

    /** الأدوار القابلة للمنح — ومعها دورُ الحساب الحاليّ، وإلا بدّله الحفظُ صامتاً */
    protected function assignableRoles(?User $target = null)
    {
        $roles = Escalation::assignable(auth()->user(), $target);
        $now = $target?->role;

        return $now && ! $roles->contains('id', $now->id) ? $roles->prepend($now) : $roles;
    }

    public function create()
    {
        $this->gate();

        return view('users.form', ['u' => null, 'hid' => [], 'roles' => $this->assignableRoles(),
            'companies' => $this->companies(), 'reach' => null, 'grants' => null]);
    }

    public function store(Request $r)
    {
        $this->gate();
        $this->guardEscalation(hub_str($r->input('role_id')));

        $data = $r->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|unique:users,email',
            'phone' => 'nullable|string|max:40',
            'job_title' => 'nullable|string|max:120',
            'role_id' => 'required|exists:roles,id',
            // على الثوابت لا على نصٍّ منسوخ — قيمةٌ مكسورة كانت تعبر وتقفل صاحبها (F31)
            'status' => ['required', Rule::in(User::STATUSES)],
            'password' => ['required', 'string', password_rules()],
            'companies' => 'nullable|array',
            'companies.*' => ['string', Rule::exists('companies', 'id')->whereNull('deleted_at')],
            'company_reach' => ['nullable', Rule::in([CompanyReach::ALL, CompanyReach::LISTED])],
            'expires_at' => 'nullable|date',
            'allowed_ips' => 'nullable|string|max:400',
        ]);
        if ($resp = $this->guardRole($data, null, route('users.create', absolute: false))) return $resp;
        $data['companies'] = array_values($data['companies'] ?? []);
        // «كلُّ الشركات» تُقال ولا تُفهم من فراغ: حسابٌ جديد بلا شركاتٍ لا يرى سجلاً
        self::guardAll($data);
        $data['company_reach'] = $data['company_reach'] ?? CompanyReach::LISTED;
        if ($data['company_reach'] === CompanyReach::ALL) $data['companies'] = [];

        /*
         * **العزلُ لا يُفكّ — ولا عن حسابٍ يُنشئه معزول** (v2.319): إداريُّ
         * المستخدمين المحصورُ بشركاتٍ كان يُنشئ حساباً بلا `companies` فيولد
         * غيرَ معزول — بابٌ خلفيّ يرى المنشأة كلها، ويصنعه لنفسه بسطرٍ واحد.
         * الجديدُ يرث حصرَ منشئه، ولا يتجاوزه: التقاطعُ لا الاتحاد.
         */
        // وما يراه بمنحةٍ مؤرَّخة لا يمنحه على الدوام: تنتهي عنه ويبقى لغيره
        if (($mine = CompanyGrants::lasting(auth()->user())) !== null) {
            abort_if($mine === [], 403, 'لا شركةَ لك على الدوام، فلا تفتح حساباً لغيرك. اطلبه من مالك النظام.');
            // وتقاطعٌ فارغ (لم يحدِّد، أو أُرسلت شركةٌ ليست من شركاته) يسقط على نطاقه: حسابٌ بلا شركةٍ لا يعود يديره
            $data['companies'] = array_values(array_intersect($data['companies'], $mine)) ?: array_values($mine);
        }
        // بصمة تجديد كلمة المرور: بغيرها يكذب فحص «لم تُجدَّد منذ سنة» على كل حسابٍ جديد
        $data['password_changed_at'] = now();
        $data['must_change_password'] = $r->boolean('_ask_change');
        $u = DB::transaction(function () use ($data) {
            $u = User::create($data);
            Escalation::inheritClients(auth()->user(), $u);

            return $u;
        });

        /*
         * **الحساب والملفُّ شخصٌ واحد**: الربط بملفٍّ ينتظر بريدَه يقع تلقائياً
         * في نموذج User. وإنشاءُ ملفٍّ وظيفيّ لمن لا ملفَّ له قرارٌ صريح من
         * النموذج — فحسابٌ بلا ملفّ يعني موظفاً بلا راتبٍ ولا عهدةٍ ولا إجازات.
         */
        $msg = 'أُضيف المستخدم';
        $wants = $r->boolean('_make_employee') && hub_can(auth()->user(), 'hr', 'a');
        if ($wants && \App\Support\Workforce\Staff::makeFile($u)) {
            $msg = 'أُضيف المستخدم وأُنشئ ملفُّه الوظيفي';
        } elseif ($u->employee()->exists()) {
            $msg = 'أُضيف المستخدم ورُبط بملفّه الوظيفي';
        } elseif ($wants) {
            $msg = 'أُضيف المستخدم بلا ملفٍّ وظيفيّ: بريدُه مكتوبٌ في ملفٍّ قائم — يربطهما من يرى ذلك الملفّ';
        }

        return redirect()->route('users.index')->with('ok', $msg);
    }

    /** حسابُ المستشار لا دورَ له ولا شركات: يُفتح ويُغلق من صفحة ارتباطه */
    private static function notAdviser(User $user): void
    {
        abort_if($user->isAdviser(), 422, 'هذا مستشارٌ من خارج المنشأة. ما يصله ومتى ينتهي يُدار من «المستشارون» في الشؤون القانونية.');
    }

    public function edit(User $user)
    {
        $this->gate();
        self::notAdviser($user);
        $this->guardEscalation(null, $user);
        $me = auth()->user();

        return view('users.form', ['u' => $user, 'hid' => self::hiddenColumns(), 'roles' => $this->assignableRoles($user),
            'companies' => $this->companies(),
            // ما لا يُقبل عند الحفظ لا يُعرض مُدخَلاً: نفسُ أسئلة `guardHeld`
            'lack' => Escalation::beyondAccount($me, $user), 'rights' => Escalation::beyondRights($me, $user),
            'reach' => $user->role ? RoleController::reach($user->role) : null,
            'grants' => CompanyGrantDesk::sheet($me, $user, hub_str(request('co')), hub_str(request('mod')))]);
    }

    /** من لا يرى كلَّ الشركات لا يمنحها */
    protected static function guardAll(array $data): void
    {
        abort_if(($data['company_reach'] ?? null) === CompanyReach::ALL && CompanyGrants::lasting(auth()->user()) !== null, 403,
            'أنت لا ترى كلَّ الشركات، فلا تمنح رؤيتَها كلِّها. حدِّد له من شركاتك، أو اطلبها له من مالك النظام.');
    }

    /** نطاقُه بعد الحفظ: ما قيل صراحةً، ومن لم يُقل عنه شيء يبقى على ما هو. وقائمةٌ أُفرغت بلا قولٍ لا تصير «الكلّ» (`CompanyReach::mark`) */
    protected static function reachAfter(array $data, User $user): array
    {
        $asked = $data['company_reach'] ?? null;
        unset($data['company_reach']);
        if ($asked === null || CompanyGrants::lasting(auth()->user()) !== null) return $data;
        if ($asked === CompanyReach::ALL) $data['companies'] = [];
        // ومن هو كذلك أصلاً لا يُعاد ختمُ من كتبه: الحفظُ لتعديل هاتفه ليس تأكيداً
        $now = $user->company_reach ?? (array_filter((array) $user->companies) === [] ? CompanyReach::ALL : CompanyReach::LISTED);

        return $asked === $now && $user->company_reach !== null ? $data : ['company_reach' => $asked] + $data;
    }

    /**
     * شركاتُ الحساب بعد الحفظ.
     *
     * **المحصورُ يبدّل ما في نطاقه وحدَه**: ما لا يراه من شركات الحساب يبقى كما هو — لا يُنزع بغيابه عن نموذجه ولا
     * يُضاف بإرساله — وحسابٌ بلا حصرٍ يبقى بلا حصر. كان الحفظُ من عنده ينقل الحسابَ كلَّه إلى شركاته هو.
     */
    protected function companiesAfter(array $sent, User $user): array
    {
        $prev = array_values((array) ($user->companies ?? []));
        // وما يراه بمنحةٍ مؤرَّخة ليس له على الدوام: لا يمنحه ولا يُسقطه عمّن هو له
        if (($mine = CompanyGrants::lasting(auth()->user())) !== null) {
            if (! $prev || ! $mine) return $prev;
            // والترتيبُ يبقى: أوّلُ شركاته هي التي يُنسب إليها ما يكتبه
            $next = array_values(array_unique([...array_filter($prev, fn ($id) => ! in_array($id, $mine, true) || in_array($id, $sent, true)), ...array_intersect($sent, $mine)]));
            // القائمةُ الفارغة تُقرأ «كلّ الشركات»، وليس لمحصورٍ أن يمنحها
            if (! $next) {
                throw \Illuminate\Validation\ValidationException::withMessages(['companies' =>
                    'أبقِ شركةً واحدةً على الأقل: الحسابُ بلا شركةٍ محدّدة يرى كلَّ الشركات، وهذا يقرّره مالكُ النظام']);
            }

            return $next;
        }
        /*
         * **شركةٌ حُذفت ناعماً لا تُعرض في النموذج فلا تُرسَل** — وغيابُها
         * كان يُقرأ «بلا قيد»، فينقلب الحسابُ المعزول مطلقَ الوصول بحفظِ
         * تعديلٍ في هاتفه. القاعدة: العزل لا يُرفع إلا بقرارٍ صريح — أي
         * بقائمةٍ فيها شركةٌ قائمة، لا بقائمةٍ فرغت لأن هدفها اختفى.
         */
        if (! $sent && $prev) {
            // قائمةٌ فرغت: إن كان الفراغ لأن كل شركاته محذوفة فهو حادثٌ لا
            // قرار — تُستبقى كما هي. أما إن بقيت له شركةٌ قائمة فالإفراغ
            // اختيارٌ صريح من المالك ويُحترم.
            $ghosts = \App\Models\Company::onlyTrashed()->whereIn('id', $prev)->count();
            if ($ghosts === count($prev)) return $prev;
        }

        return $sent;
    }

    public function update(Request $r, User $user)
    {
        $this->gate();
        self::notAdviser($user);
        // ما حُجب عن المحرّر لم يُعرض له فلا يُقرأ منه: تبقى قيمتُه المحفوظة كما هي
        $r->merge(array_intersect_key($user->only(['email', 'phone', 'job_title', 'role_id', 'status', 'expires_at', 'allowed_ips']), self::hiddenColumns()));
        $this->guardEscalation(hub_str($r->input('role_id')), $user);
        // النموذجُ لا يرسل ما جُمّد، فغيابُه يعني «كما هو» لا «ناقص»
        $me = auth()->user();
        $held = ! hub_is_owner($me) && ($user->is($me) || Escalation::beyondAccount($me, $user) !== null) ? ['sometimes'] : [];

        $data = $r->validate([
            'name' => 'required|string|max:120',
            'email' => [...$held, 'required', 'email', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => 'nullable|string|max:40',
            'job_title' => 'nullable|string|max:120',
            'role_id' => [...$held, 'required', 'exists:roles,id'],
            'status' => ['required', Rule::in(User::STATUSES)],
            'password' => ['nullable', 'string', password_rules()],
            'companies' => 'nullable|array',
            'companies.*' => ['string', Rule::exists('companies', 'id')->whereNull('deleted_at')],
            'company_reach' => ['nullable', Rule::in([CompanyReach::ALL, CompanyReach::LISTED])],
            'expires_at' => 'nullable|date',
            'allowed_ips' => 'nullable|string|max:400',
        ]);
        $this->guardHeld($data, $user);
        self::guardAll($data);
        if ($resp = $this->guardRole($data, $user, route('users.edit', $user, false))) return $resp;

        /*
         * **عزل الشركات لا يُفكّ عن النفس**: من يحمل راية «إدارة المستخدمين»
         * كان يفتح ملفه ويفرّغ قائمة شركاته فيرى المنشأة كلها بضغطة. توسيعُ
         * نطاقِ المرء نفسه قرارُ مالكٍ لا قرارُ إداريّ.
         */
        $isSelf = $user->id === auth()->id();
        if (($isSelf && ! hub_is_owner()) || Escalation::beyondRights($me, $user) !== null) {
            unset($data['companies'], $data['company_reach']);             // تبديلُها لحسابٍ أقوى رُدّ في guardHeld
        } else {
            $data['companies'] = $this->companiesAfter(array_values($data['companies'] ?? []), $user);
            $data = self::reachAfter($data, $user);
        }
        if (empty($data['password'])) unset($data['password']);
        else $data = ['password_changed_at' => now(), 'must_change_password' => ! $isSelf && $r->boolean('_ask_change')] + $data;

        // آخر مالكٍ نشط لا يُوقَف: إيقافه يقفل الأدوار والإعدادات والأمان على الجميع
        if ($data['status'] === User::STATUS_SUSPENDED && $user->role?->is_owner && self::activeOwners() <= 1) {
            return back()->withInput()->withErrors(['status' => 'هذا آخر مالكٍ نشط — عيّن مالكاً آخر قبل إيقافه']);
        }

        /*
         * **ولا يجرّد آخر مالكٍ نفسه بتبديل دوره**: الإيقاف والحذف محروسان،
         * وتبديل الدور كان الباب الثالث المفتوح — وبعده لا أحد يفتح الأدوار
         * ولا الإعدادات ولا مركز الأمان، وإعادة الملكية نفسها تحتاج مالكاً.
         * قفلٌ دائمٌ لا رجعة فيه إلا بتحرير القاعدة يدوياً.
         */
        if ($user->role?->is_owner && self::activeOwners() <= 1
            && ! \App\Models\Role::whereKey($data['role_id'])->value('is_owner')) {
            return back()->withInput()->withErrors(['role_id' =>
                'هذا آخر مالكٍ نشط — عيّن مالكاً آخر قبل تغيير دوره، وإلا أُقفلت إدارة النظام نهائياً']);
        }

        $user->update($data);

        // **إعادةُ تعيين كلمة المرور من الإدارة تُغلق ما فُتح بالكلمة القديمة** (v2.399):
        // كانت الجلساتُ الحيّة وكعكةُ «تذكّرني» تبقى صالحةً بعدها — فمهاجمٌ أُعيد ضبطُ
        // كلمةِ ضحيّته يبقى داخلاً حتى يخرج بنفسه. الطرحُ نفسُه الذي يفعله تغييرُ الكلمة الذاتيّ.
        if (! empty($data['password'])) {
            // AUTH-1: وجلساتُ الجوال معها — بلا هذا كان التدقيقُ يُدوّن sessions_revoked=true
            // بينما رمزُ تحديثِ الجوال يبقى حيّاً يُدوَّر، فيبقى المقتحمُ داخلاً رغم إعادة الضبط.
            \App\Support\Security\Sessions::closeAll($user, 'إعادةُ تعيين كلمة المرور');
            hub_audit('إعادة تعيين كلمة مرور', 'users', $user->id, $user->name, ['after' => ['by' => auth()->user()?->name, 'sessions_revoked' => true]]);
            hub_notify($user->id, 'security', 'أُعيد ضبطُ كلمة مرورك بواسطة ' . (auth()->user()?->name ?? 'الإدارة') . ' وأُنهيت جلساتُك القديمة — إن لم تطلب ذلك راجع مدير النظام فوراً', 'users', $user->id);
        }

        return redirect()->route('users.index')->with('ok', 'حُفظ المستخدم');
    }

    /** من يرى كلَّ الشركات وليس مالكاً: منذ متى، ومن كتبها، وأأكّدها مالك؟ */
    public function wide()
    {
        abort_unless(hub_is_owner(), 403);
        abort_unless(CompanyReach::ready(), 404);
        $people = CompanyReach::wide();
        $by = $people->flatMap(fn (User $u) => [$u->company_reach_by, $u->company_reach_ok_by])->filter()->unique()->values()->all();

        return view('users.wide', ['people' => $people, 'names' => User::withTrashed()->whereIn('id', $by)->pluck('name', 'id')->all()]);
    }

    public function confirmWide(User $user)
    {
        abort_unless(hub_is_owner(), 403);
        abort_unless(CompanyReach::ready(), 404);
        // ما كان على الشاشة قد تغيّر: من حُصر بعدها لا يعود يرى الكلَّ بهذه الضغطة
        if (! CompanyReach::wide()->contains('id', $user->id)) return back()->with('err', 'لم يعد «' . $user->name . '» ممّن يرون كلَّ الشركات، فلم يتغيّر شيء.');
        if ($resp = hub_require_stepup(route('users.wide', absolute: false))) return $resp;
        CompanyReach::confirm(auth()->user(), $user);

        return redirect()->route('users.wide')->with('ok', 'أكّدتَ أن «' . $user->name . '» يرى كلَّ الشركات');
    }

    /** إطفاءُ الخطوتين وفكُّ القفل: الحكمُ نفسُه الذي على كلمة المرور والبريد، بنصِّه نفسِه */
    protected function guardTouch(User $user): void
    {
        if ($lack = Escalation::beyondAccount(auth()->user(), $user)) abort(403, Escalation::refusal($lack, $user));
    }

    /**
     * **فكُّ قفل التحقّق بخطوتين عن حسابٍ ضاع جهازُه.**
     *
     * كان المسارُ الوحيد لإطفائه (`ProfileController::twofaDisable`) يشترط
     * **رمزاً صحيحاً من الجهاز المفقود نفسِه**، و`users.recovery_codes` عمودٌ
     * قائمٌ لا يُكتب ولا يُقرأ في المستودع كلِّه. فمن ضاع هاتفُه كان مقفولاً
     * خارج النظام إلى الأبد، ولا مالكَ يستطيع فكَّه. وميزةُ أمانٍ بلا بابِ
     * استرداد ليست أماناً بل فخّاً — ونهايتُها أن يُطفئها الناسُ كلُّهم.
     *
     * والبابُ محروسٌ بثلاثة: عَلَمُ إدارة المستخدمين، وامتيازٌ يعلو الحساب
     * الهدف (‏`Escalation::beyondAccount`) — فإطفاءُ تحقّقِ حسابٍ ذي امتياز ثم تصيُّدُ
     * كلمته طريقُ اقتحامٍ كامل — وأثرُ تدقيقٍ باسم الفاعل والهدف.
     */
    public function twofaOff(User $user)
    {
        $this->gate();
        abort_if($user->id === auth()->id(), 422,
            'أطفئه من ملفك الشخصي برمزٍ صحيح — هذا البابُ لمن فقد جهازه');
        $this->guardTouch($user);
        if (RecoveryTerms::holds($user)) return redirect()->route('users.recovery', $user)->with('err', 'هذا حسابٌ ذو صلاحية، فلا يفكّه شخصٌ واحد. افتح له استرداداً يوافق عليه ثانٍ.');
        // إطفاءُ تحقّق غيرِك بابٌ لاختطاف حساب — يتطلب تأكيدَ هويتك أولاً
        if ($resp = hub_require_stepup(route('users.index', absolute: false))) return $resp;

        $user->forceFill(['totp_enabled' => false, 'totp_secret_cipher' => null, 'recovery_codes' => null])->save();
        hub_audit('إطفاء التحقق بخطوتين', 'users', $user->id, $user->name,
            ['after' => ['totp_enabled' => false, 'by' => auth()->user()?->name]]);

        return back()->with('ok', 'أُطفئ التحقّقُ بخطوتين عن «' . $user->name
            . '» — أبلغه ليُعيد تفعيله من ملفه الشخصي فور استعادة جهازه');
    }

    /**
     * **فكُّ قفلِ التخمينِ عن حسابٍ أُقفل بمحاولاتٍ فاشلة.**
     *
     * `AccountLockout::bump` يقفل الحسابَ دقائقَ معدودةً بعد تكرارِ الفشل، وهو
     * حارسٌ صحيحٌ ضروريّ. لكنّه كان **بلا بابِ استرداد**: لا زرَّ ولا مسارَ ولا
     * أمر — فمن أخطأ كلمتَه ثلاثاً ينتظر ساعاتٍ، والمالكُ يرى القفلَ في مركزِ
     * الأمان (`SecurityPosture` يعدّه و`SecurityExposure` يعرضه) **ولا يملك له
     * فعلاً**. والمنتجُ يقيس ويحكم ويعرض ثمّ يُحيل صاحبَه إلى قاعدةِ البيانات.
     *
     * والمبدأُ مكتوبٌ في شقيقةِ هذا الباب أعلاه: «ميزةُ أمانٍ بلا بابِ استرداد
     * ليست أماناً بل فخّاً». وقد بُني البابُ للتحقّقِ بخطوتين ولم يُبنَ للقفل.
     *
     * ويُحرَس بما حُرست به شقيقتُه: رايةُ إدارةِ المستخدمين، وامتيازٌ يعلو الحسابَ
     * الهدف، **وتأكيدُ هويّة** — لأنّ من يفكّ القفلَ مراراً يُبطل حارسَ التخمينِ
     * نفسَه فيصير البابُ ثغرةً — وأثرُ تدقيقٍ باسمِ الفاعلِ والهدف.
     *
     * ولا يُصفَّر `failed_attempts` صمتاً دون القفل: العدّادُ جزءُ الحكمِ نفسِه،
     * فتركُه يعيد القفلَ بأوّلِ خطأٍ تالٍ ويُبطل معنى الفكّ.
     */
    public function unlock(User $user)
    {
        $this->gate();
        $this->guardTouch($user);
        if ($resp = hub_require_stepup(route('users.index', absolute: false))) return $resp;

        if (! $user->locked_until || now()->gte($user->locked_until)) {
            return back()->with('ok', 'الحسابُ غيرُ مقفول — لا شيءَ ليُفكّ');
        }

        $was = (string) $user->locked_until;
        $user->forceFill(['locked_until' => null, 'failed_attempts' => 0])->save();
        hub_audit('فكّ قفل الحساب', 'users', $user->id, $user->name,
            ['before' => ['locked_until' => $was],
             'after'  => ['locked_until' => null, 'by' => auth()->user()?->name]]);

        return back()->with('ok', 'فُكَّ قفلُ «' . $user->name . '» — يستطيع الدخولَ الآن');
    }

    public function destroy(User $user)
    {
        $this->gate();
        $this->guardEscalation(null, $user);
        abort_if($user->id === auth()->id(), 422, 'لا يمكنك حذف حسابك الحالي');
        // معاملةٌ تقفل صفوفَ المالكين النشطين قبل العدّ: عمليتان متزامنتان كانتا
        // تقرآن العدّ نفسَه (٢) فتمرّان معاً وتُصفّران المالكين — قفلٌ دائمٌ لإدارة
        // النظام لا فكاكَ منه إلا بتحرير القاعدة. القفلُ يُسلسلهما فيرى الثاني ١ فيُردّ.
        \Illuminate\Support\Facades\DB::transaction(function () use ($user) {
            abort_if($user->role?->is_owner && self::activeOwnersLocked() <= 1, 422,
                'هذا آخر مالكٍ نشط — عيّن مالكاً آخر قبل حذفه');
            $user->delete();
        });

        return redirect()->route('users.index')->with('ok',
            'حُذف المستخدم — يمكن استعادته من سلّة المستخدمين ما لم يُحرَق بريدُه بحسابٍ جديد');
    }

    /** استعادةُ حسابٍ محذوفٍ ناعماً — إتمامُ وعدِ الرسائل التي تُحيل إلى «السلّة» */
    public function restore(string $id)
    {
        $this->gate();
        $user = User::onlyTrashed()->findOrFail($id);
        $this->guardEscalation(null, $user);

        // لا تعارضَ بريدٍ ممكن: فهرسُ `email` الفريد يشمل المحذوفَ ناعماً، فلا يُنشأ
        // حسابٌ حيٌّ ببريدِ محذوف أصلاً (‏StaffController يُحيل إلى الاستعادة). فالبريدُ
        // محجوزٌ لصاحبه المحذوف، ويعود إليه سليماً.
        $user->restore();
        hub_audit('استعادة مستخدم', 'users', $user->id, $user->name);

        return redirect()->route('users.index')->with('ok', 'استُعيد «' . $user->name . '» — يدخل بكلمة مروره كما كانت');
    }

    /** عدد المالكين النشطين — الحدّ الذي دونه يفقد النظام إدارته */
    public static function activeOwners(): int
    {
        $ids = Role::where('is_owner', true)->pluck('id')->all();

        return $ids ? User::whereNull('deleted_at')->where('status', User::STATUS_ACTIVE)->whereIn('role_id', $ids)->count() : 0;
    }

    /** كسابقتها لكن بقفلٍ صفّيّ — تُستدعى داخل معاملةٍ فتُسلسل العمليات المتزامنة */
    protected static function activeOwnersLocked(): int
    {
        $ids = Role::where('is_owner', true)->pluck('id')->all();

        return $ids ? User::whereNull('deleted_at')->where('status', User::STATUS_ACTIVE)
            ->whereIn('role_id', $ids)->lockForUpdate()->count() : 0;
    }
}
