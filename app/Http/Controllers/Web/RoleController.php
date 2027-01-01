<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    /** أعلام الدور كما يقرؤها hub_flag — المصدر الوحيد للنموذج والحفظ معاً */
    public const FLAGS = [
        'users'   => 'إدارة المستخدمين',
        'audit'   => 'سجل التدقيق',
        'approve' => 'اعتماد الطلبات والموافقات',
        // D-016: من سُحبت منه يقرأ شركةً واحدةً في كلِّ مرّة (`OneCompany`)
        'combine' => 'الجمع بين الشركات — تقاريرُ ولوحاتٌ لأكثرَ من شركةٍ معاً، وبدونها شركةٌ واحدةٌ في كلِّ مرّة',
        'monitor' => 'اللوحات التحليلية والمراقبة (الجامعة — تمنح المجموعاتِ كلَّها)',
        // Permissions 360 · 01.2/11.4/20.5 — تفكيكُ المراقبةِ إلى ثلاثِ مجموعاتٍ أدقّ:
        // إضافةٌ لا كسر (monitor تبقى تمنح الكلَّ)، وكلُّ مفتاحٍ يمنح مجموعتَه وحدَها.
        'opsAnalytics' => 'لوحاتُ الأداءِ والتشغيل (أداء/KPI/قدرات/قوى عاملة/جودة)',
        'finAnalytics' => 'لوحاتُ الماليّةِ والتكاليف (تكاليف/عروض وفرص/تكلفة خدمات)',
        'secOps'       => 'الأمنُ والنقاطُ الطرفيّةُ والتنبيهاتُ والتحكّم',
        'secrets' => 'كشف أسرار الخزنة',
        // الاسم القديم «نسخ السرّ دون كشفه» كان يَعِد بحاجزٍ لا وجود له: منفذ
        // الكشف واحد، والنصّ يصل جهاز المستخدم في الحالين — والفرق عرضٌ لا منع.
        'copySec' => 'نسخ السرّ للحافظة — نصّه يصل الجهاز',
        // Permissions 360 · 14.2 — فصلُ «نشرِ روابطِ المشاركةِ الخارجيّة» عن «كشفِ
        // أسرارِ الخزنة»: كانت رايةُ secrets وحدَها بوّابةَ غرفةِ البيانات، فمن أُريد
        // له النشرُ نال كشفَ الخزنةِ كلِّها معه. إضافةٌ لا كسر: secrets تبقى تدخل.
        'dataroomShare' => 'غرفة البيانات — نشرُ روابطِ مشاركةٍ خارجيّة',
        'exp'     => 'تصدير البيانات',
        'mobile'  => 'منصّة تطبيق الهاتف — إدارةٌ وتشغيل',
        // رقابةُ الاتصالات: بابٌ يُسنَد صراحةً لدورٍ (غيرِ المالك) لمراجعةِ خيوطِ التواصل
        // — بديلُ التوثيقِ باسمِ الدور (Permissions 360 · 02.1/20.1)، غيرُ موروثٍ للمالكِ آليّاً.
        'oversight' => 'رقابةُ الاتصالات — مراجعةُ خيوطِ التواصل',
        // الذكاءُ الاصطناعيّ (v2.559 · المرحلة ١): رايتان مفترقتان عمداً —
        // **الإدارةُ ليست الاستعمال**. `aiAdmin` يضبط البوّابةَ والمزوّدين
        // والمفاتيح (وصولٌ واسعٌ فيُوسَم)، و`aiAssistant` يستعمل المساعدَ وحدَه.
        // **ولا واحدةَ منهما تمنح بيانات**: من يدير النماذجَ لا يقرأ بها ما لا
        // يقرؤه بحسابِه، ومن يسأل المساعدَ لا يرى إلّا ما يراه في الشاشات.
        'aiAdmin'     => 'مركزُ الذكاء الاصطناعيّ — البوّابةُ والمزوّدون والمفاتيح',
        // **الرايةُ الجديدةُ الوحيدةُ في المرحلة ٢** (§١٠): قراءةٌ لا كتابة.
        // ولمَ لا نُفتِّت `aiAdmin` إلى تسع؟ التفتيتُ يبدو أدقَّ ويُنتج أدواراً
        // لا أحدَ يفهمها. **والحدُّ الحقيقيُّ ليس علماً بل `hub_require_stepup`**
        // على كلِّ كتابةِ اعتمادٍ أو توجيه — مهما كان العلم.
        // **ولا ترى حالةَ الاعتماد**: القارئُ يرى أنّ المزوّدَ يعمل أو لا يعمل،
        // ولا يرى **لماذا** — فحالةُ الاعتمادِ خريطةُ من يملك المفاتيح.
        'aiView'      => 'مركزُ الذكاء الاصطناعيّ — اطّلاعٌ فقط (بلا كتابةٍ ولا حالةِ اعتماد)',
        // **ورايةُ استعمالِ المساعد** — أُجّلت في المرحلة ١ بقاعدةٍ صريحة:
        // «رايةٌ تُمنَح اليومَ لا تفتح شيئاً وعدٌ في شاشةِ الأدوار لا قدرة.
        // تُضاف يومَ تُبنى». **وقد بُنيت (المرحلة ٣)، فأُضيفت.**
        //
        // **ولا تمنح بيانات:** تفتح بابَ السؤالِ لا بابَ البيانات. حاملُها
        // يسأل ويُجاب **من نطاقِه هو**؛ ومن لا يملك وحدةً لا يراها بالسؤالِ
        // كما لا يراها بالنقر — `AI permissions ≤ current user permissions`.
        // ولذلك هي **خارج** `RISKY_FLAGS`: لا وصولَ واسعاً يترتّب على منحِها.
        'aiAssistant' => 'اسأل Hub — سؤالُ المساعدِ عن بياناتِك (بصلاحيّتِك أنت)',
        // رايةٌ مستقلّة (C-027): التسجيلُ يخرج إلى مزوّدٍ وله ميزانيتُه، ومن يسأل كتابةً لا يرثها
        'askVoice' => 'اسأل Hub بالصوت، ومعها «اسأل Hub»: يخرج التسجيل إلى مزوّد ثم يُمحى',
    ];

    /** رايات يترتّب على منحها وصولٌ واسع — تُوسَم في الشاشة لا تُدسّ بين البقية */
    public const RISKY_FLAGS = ['users', 'secrets', 'copySec', 'exp', 'audit', 'mobile', 'oversight', 'dataroomShare', 'aiAdmin'];

    protected array $ops = ['v' => 'عرض', 'a' => 'إضافة', 'e' => 'تعديل', 'd' => 'حذف'];

    protected function gate(): void
    {
        abort_unless(hub_is_owner(), 403, 'إدارة الأدوار لمالك النظام فقط');
    }

    /**
     * تجميع الوحدات كما يراها المستخدم في تنقّله اليومي — مجموعات الشريط
     * الجانبي نفسها. ما لا مجموعة له يُجمع في «أخرى» بدل أن يسقط من الشاشة.
     */
    public static function groupedModules(): array
    {
        $mods = hub_modules();
        $out = [];
        $seen = [];

        foreach ((array) config('hub_nav', []) as $g) {
            $items = [];
            foreach ((array) ($g['items'] ?? []) as $k) {
                if (! isset($mods[$k])) continue;
                $items[$k] = $mods[$k];
                $seen[$k] = 1;
            }
            if ($items) $out[$g['g']] = ['icon' => $g['icon'] ?? '📁', 'items' => $items];
        }

        /*
         * **و`users` خارج المصفوفة** (v2.338): خاناتُها الأربع كانت **عقيمةً
         * تماماً** — `ModuleController::resolve` يردّ ٤٠٤ على `users`،
         * و`UserController::gate` يحرس بعَلَم «إدارة المستخدمين» لا بالمصفوفة.
         * فمن يُفرغ الخانات يظنّ أنه سحب إدارةَ المستخدمين ولم يسحب شيئاً،
         * وأخطرُ مكانٍ لضابطٍ لا يضبط هو شاشةُ الصلاحيات نفسُها.
         * إدارةُ المستخدمين تُمنح وتُسحب من العَلَم أعلاه، وهو المكانُ الوحيد.
         */
        $rest = array_diff_key($mods, $seen + ['users' => 1]);
        if ($rest) $out['أخرى'] = ['icon' => '📎', 'items' => $rest];

        return $out;
    }

    public function index()
    {
        $this->gate();
        $roles = Role::withCount('users')->orderByDesc('is_owner')->orderBy('name')->get();

        // **والسؤالُ المقلوب معه** (M-F12): الجدولُ أعلاه يقول «كم وحدةً يبلغ
        // هذا الدور؟»، ولا موضعَ في المنتجِ يقول «مَن يكتب في هذه الوحدة؟».
        // فقاست محاكاةُ الشهرِ ٦١ وحدةً من ٨٥ كاتبُها واحدٌ أو اثنان من ٣١،
        // و٤٩ منها فارغةٌ بعد شهرٍ كامل — وما لا يُرى لا يُقرَّر فيه.
        $coverage = collect(\App\Support\Security\PermissionInspector::moduleCoverage())
            ->sortBy([fn ($a, $b) => $a['writers'] <=> $b['writers'],
                      fn ($a, $b) => $a['label'] <=> $b['label']]);

        /*
         * **والعددُ وحدَه لا يُفرَز** (قرارُ المالك · بعد v2.539.0): «٥٥ ضيّقة»
         * رقمٌ صادقٌ لا يُفعَل به شيء — فيه ما ضيقُه حارسٌ مقصود، وما لا يُستعمل
         * أصلاً، والمعطَّلُ حقّاً. فيُصنَّف كلُّ ضيّقٍ بدليله، ويبقى الحكمُ للقارئ.
         * والتصنيفُ **للضيّقِ وحدَه** فلا يُقرأ جدولُ الوحداتِ كلِّها.
         */
        $triage = $coverage->filter(fn ($c) => $c['thin'])
            ->map(fn ($c, $mk) => \App\Support\Security\PermissionInspector::narrowness($mk));

        return view('roles.index', ['roles' => $roles, 'reach' => $roles->mapWithKeys(
            fn ($r) => [$r->id => self::reach($r)]), 'coverage' => $coverage, 'triage' => $triage]);
    }

    /**
     * مدى الدور بالأرقام: كم وحدةً يرى ويكتب ويحذف، وكم قيد حقل.
     * كان الجدول يقول «حسب المشروع» ولا يقول ماذا يبلغ الدور فعلاً.
     */
    public static function reach(Role $role): array
    {
        if ($role->is_owner) {
            return ['v' => count(hub_modules()), 'e' => count(hub_modules()),
                    'd' => count(hub_modules()), 'fields' => 0, 'owner' => true, 'opens' => []];
        }

        $mx = is_array($role->matrix) ? $role->matrix : (json_decode($role->matrix ?? '[]', true) ?: []);
        $fr = is_array($role->field_rules) ? $role->field_rules : (json_decode($role->field_rules ?? '[]', true) ?: []);
        // ما يفتحه فعلاً لحاملٍ لا قيدَ على حسابه: خانةُ وحدةٍ على مستوى الشركة لا تنفع دوراً محصوراً بمشاريعه
        $holder = (new User)->setRelation('role', $role)->setRelation('memberships', collect());
        foreach ($mx as $m => $ops) $mx[$m] = array_filter((array) $ops, fn ($x, $op) => ! empty($x) && hub_can($holder, (string) $m, (string) $op), ARRAY_FILTER_USE_BOTH);
        $count = fn (string $op) => count(array_filter($mx, fn ($m) => ! empty($m[$op])));

        return ['v' => $count('v'), 'e' => $count('e'), 'd' => $count('d'), 'owner' => false, 'opens' => $mx,
                'fields' => collect($fr)->sum(fn ($f) => count(array_filter((array) $f)))];
    }

    public function create(Request $r)
    {
        $this->gate();

        return view('roles.form', ['role' => null, 'ops' => $this->ops,
            'groups' => self::groupedModules(), 'templates' => (array) config('hub_roles.templates', []),
            'others' => Role::where('is_owner', false)->orderBy('name')->get()]);
    }

    public function store(Request $r)
    {
        $this->gate();

        // التحقّقُ أوّلاً: خطأُ الإدخالِ يعيد للنموذجِ محفوظَ الحقولِ قبلَ أيِّ تصعيد
        // (وإلا ضاعت المصفوفةُ المبنيّةُ خلفَ صفحةِ التأكيد).
        $data = $this->data($r);

        // Permissions 360 · 01.6 — تصعيدُ الهويّة عند إنشاءِ دورٍ حسّاس، كنظيرِه في update():
        // كان بالإمكان سكُّ دورٍ يحمل رايةً حسّاسةً (users/secrets/exp/audit/copySec/oversight…)
        // في طلبٍ واحدٍ بلا تأكيدِ هوية، فيتجاوز التصعيدَ الذي يفرضه تعديلُ الدورِ نفسِه.
        $newFlags = array_keys(array_filter((array) $r->input('flags', [])));
        if (array_intersect($newFlags, self::RISKY_FLAGS)
            && ($resp = hub_require_stepup(route('roles.index', absolute: false)))) {
            return $resp;
        }

        $role = Role::create($data);
        $this->trail('إضافة دور', $role);

        return redirect()->route('roles.index')->with('ok', 'أُضيف الدور');
    }

    /**
     * أثرُ تدقيقٍ لكل مسٍّ بالأدوار.
     *
     * `Role` لا يستعمل سمة Auditable، فالشاشة **التي تمنح الصلاحيات كلها**
     * كانت الوحيدة غير المرئية للتدقيق: تُوسَّع صلاحيات دورٍ فلا يبقى أثرٌ
     * لمن وسّعها ولا متى — وهو أوّل ما يُسأل عنه بعد أي حادث.
     */
    protected function trail(string $action, Role $role, ?array $before = null): void
    {
        $after = $this->snapshot($role);
        $extra = ['after' => $after];

        // «قبل» متاحٌ عند التعديل: التدقيقُ يعرض **ما تغيّر** لا الحصيلةَ وحدها —
        // الرايةُ التي أُضيفت، والوحدةُ التي فُتحت صلاحيتُها. كان after وحده يقول
        // «للدور الآن ١٢ وحدةً وراية users» ولا يقول ماذا كان قبلُ.
        if ($before !== null) {
            $extra['before'] = $before;
            // ملخّصُ التغيير داخل «after» (عمودُ JSON) — «changed» ليس عموداً
            // فيُجرَّد لو وُضع في الجذر؛ ووضعُه هنا يُبقيه ضمن اللقطة المختومة.
            $after['_changed'] = self::changeSummary($before, $after);
            $extra['after'] = $after;
        }

        hub_audit($action, 'roles', $role->id, $role->name, $extra);
    }

    /** لقطةٌ حبيّةٌ للدور: النطاق والرايات وصلاحيةُ كل وحدةٍ بأحرفها — للمقارنة */
    protected function snapshot(Role $role): array
    {
        $mx = is_array($role->matrix) ? $role->matrix : (json_decode($role->matrix ?? '[]', true) ?: []);
        $mods = [];
        foreach ($mx as $mod => $ops) {
            $letters = implode('', array_keys(array_filter((array) $ops)));
            if ($letters !== '') $mods[$mod] = $letters;
        }
        ksort($mods);

        // قيودُ مستوى الحقل جزءٌ من اللقطة (v2.399): إزالةُ «إخفاء الراتب» كانت تُدوَّن «لا تغيير جوهري»
        $fr = is_array($role->field_rules) ? $role->field_rules : (json_decode($role->field_rules ?? '[]', true) ?: []);
        $rules = [];
        foreach ($fr as $mod => $fields) {
            foreach ((array) $fields as $fk => $mode) if ($mode !== '' && $mode !== null) $rules[$mod . '.' . $fk] = (string) $mode;
        }
        ksort($rules);

        return [
            'scope' => $role->scope,
            'flags' => array_values(array_keys(array_filter((array) ($role->flags ?? [])))),
            'modules' => $mods,
            'fields' => $rules,
        ];
    }

    /** ما الذي تغيّر بين لقطتين: رايات ووحدات أُضيفت أو نُزعت أو بُدّلت */
    protected static function changeSummary(array $b, array $a): array
    {
        $out = [];
        if (($b['scope'] ?? null) !== ($a['scope'] ?? null)) {
            $out[] = 'النطاق: ' . ($b['scope'] ?? '؟') . ' ← ' . ($a['scope'] ?? '؟');
        }
        foreach (array_diff($a['flags'] ?? [], $b['flags'] ?? []) as $f) $out[] = 'راية+ ' . $f;
        foreach (array_diff($b['flags'] ?? [], $a['flags'] ?? []) as $f) $out[] = 'راية− ' . $f;

        $bm = $b['modules'] ?? []; $am = $a['modules'] ?? [];
        foreach ($am as $mod => $ops) {
            if (! isset($bm[$mod])) $out[] = "وحدة+ {$mod} ({$ops})";
            elseif ($bm[$mod] !== $ops) $out[] = "وحدة~ {$mod}: {$bm[$mod]} ← {$ops}";
        }
        foreach ($bm as $mod => $ops) {
            if (! isset($am[$mod])) $out[] = "وحدة− {$mod} ({$ops})";
        }
        $bf = $b['fields'] ?? []; $af = $a['fields'] ?? [];
        foreach ($af as $k => $mode) {
            if (! isset($bf[$k])) $out[] = "حقل+ {$k} ({$mode})";
            elseif ($bf[$k] !== $mode) $out[] = "حقل~ {$k}: {$bf[$k]} ← {$mode}";
        }
        foreach ($bf as $k => $mode) {
            if (! isset($af[$k])) $out[] = "حقل− {$k} ({$mode})";
        }

        return $out ?: ['لا تغيير جوهري'];
    }

    public function edit(Role $role)
    {
        $this->gate();
        // دور المالك يتجاوز المصفوفة كلها، فتحريره وهمٌ خالص: كل مربّعٍ فيه بلا أثر
        abort_if((bool) $role->is_owner, 422, 'دور المالك يتجاوز كل الصلاحيات — لا معنى لتحريره');

        return view('roles.form', ['role' => $role, 'ops' => $this->ops,
            'groups' => self::groupedModules(), 'templates' => (array) config('hub_roles.templates', []),
            'others' => Role::where('is_owner', false)->where('id', '!=', $role->id)->orderBy('name')->get()]);
    }

    public function update(Request $r, Role $role)
    {
        $this->gate();
        // **حارس الملكية**: `data()` يكتب is_owner=false في كل حفظ، والمسار مفتوح
        // ولو أخفت الشاشة زرّه — فطلبٌ واحد كان يجرّد دور المالك من ملكيته، وإن
        // كان الوحيد أُقفلت الأدوار والإعدادات والأمان إلى الأبد: إعادة الملكية
        // نفسها تحتاج مالكاً.
        abort_if((bool) $role->is_owner, 422, 'لا يُعدَّل دور المالك — ولا تُنزع ملكيته');

        // اللقطةُ قبل الحفظ: التدقيقُ يحمل «قبل» و«بعد» لا «بعد» وحده — فتُقرأ
        // الصلاحيةُ المُضافة والمنزوعة، لا مجرّد الحصيلة النهائية.
        $before = $this->snapshot($role);

        // **تصعيدُ المصادقة عند التصعيد فقط**: تعديلٌ يمنح رايةً حسّاسة (users/
        // secrets/exp/audit/copySec) أو يوسّع النطاق (proj ← all) فعلٌ حرج يتطلب
        // تأكيدَ الهوية. أما التسميةُ وقواعدُ الحقول وإضافةُ عرضٍ فلا احتكاكَ لها —
        // فلا يُثقَل العملُ اليوميّ بتأكيدٍ لا يحرس شيئاً.
        $newFlags = array_keys(array_filter((array) $r->input('flags', [])));
        $riskyAdded = array_diff(array_intersect($newFlags, self::RISKY_FLAGS), $before['flags']);
        $scopeBroadened = ($before['scope'] ?? 'all') === 'proj' && $r->input('scope') === 'all';
        if (($riskyAdded || $scopeBroadened) && ($resp = hub_require_stepup(route('roles.index', absolute: false)))) {
            return $resp;
        }

        $role->update($this->data($r, $role));
        $this->trail('تعديل دور', $role, $before);

        return redirect()->route('roles.index')->with('ok', 'حُفظ الدور');
    }

    /** استنساخ دور: البناء من قريبٍ قائم أسرع من البناء من الصفر */
    public function clone(Role $role)
    {
        $this->gate();
        abort_if((bool) $role->is_owner, 422, 'لا يُستنسخ دور المالك');

        $copy = Role::create([
            'name' => \Illuminate\Support\Str::limit($role->name . ' — نسخة', 78, ''),
            'scope' => $role->scope, 'is_owner' => false,
            'matrix' => $role->matrix, 'flags' => $role->flags, 'field_rules' => $role->field_rules,
        ]);

        $this->trail('استنساخ دور', $copy);

        return redirect()->route('roles.edit', $copy)->with('ok', 'استُنسخ الدور — عدّله ثم احفظ');
    }

    public function destroy(Role $role)
    {
        $this->gate();
        abort_if((bool) $role->is_owner, 422, 'لا يُحذف دور المالك');
        abort_if(User::where('role_id', $role->id)->exists(), 422, 'انقل مستخدمي هذا الدور أولاً');
        $this->trail('حذف دور', $role);
        $role->delete();

        return redirect()->route('roles.index')->with('ok', 'حُذف الدور');
    }

    /**
     * قالبٌ جاهز → مصفوفةٌ ورايات. القالب **بداية لا قيد**: يملأ الشبكة ثم
     * تُعدَّل بحرية قبل الحفظ.
     */
    public static function fromTemplate(string $key): array
    {
        $t = config("hub_roles.templates.$key");
        if (! $t) return [];

        $matrix = [];
        $apply = function (string $mod, string $letters) use (&$matrix) {
            if ($letters === '') { unset($matrix[$mod]); return; }
            $row = [];
            foreach (str_split($letters) as $op) if (in_array($op, ['v', 'a', 'e', 'd'], true)) $row[$op] = 1;
            if ($row) { $row['v'] = 1; $matrix[$mod] = $row; }      // لا كتابة بلا عرض
        };

        foreach (self::groupedModules() as $gLabel => $g) {
            $letters = (string) ($t['groups'][$gLabel] ?? '');
            if ($letters === '') continue;
            foreach (array_keys($g['items']) as $mod) $apply($mod, $letters);
        }
        foreach ((array) ($t['mods'] ?? []) as $mod => $letters) {
            if (hub_mod((string) $mod)) $apply((string) $mod, (string) $letters);
        }

        return ['matrix' => $matrix, 'flags' => (array) ($t['flags'] ?? []),
                'scope' => (string) ($t['scope'] ?? 'all'), 'field_rules' => (array) ($t['hide'] ?? [])];
    }

    protected function data(Request $r, ?Role $role = null): array
    {
        $d = $r->validate(['name' => 'required|string|max:80', 'scope' => 'required|in:all,proj']);

        // قالبٌ مُختار يبني الأساس، وما أرسله النموذج يعلو عليه
        $tpl = $r->input('template') ? self::fromTemplate(hub_str($r->input('template'))) : [];

        // **«لم يُرسَل» غير «أُفرِغ عمداً»**: مربّع الاختيار غير المؤشَّر لا يصل
        // في الطلب، فبلا علامةٍ صريحة لا يُفرَّق بين مصفوفةٍ مُفرَّغةٍ عمداً وقسمٍ
        // لم يُرسَل أصلاً — وكان القالب يُعيد ما أزاله المالك بيده.
        $matrixSent = $r->has('matrix') || $r->boolean('matrix_submitted');
        $prevMatrix = (array) ($role?->matrix ?? []);
        $matrix = $matrixSent ? [] : $prevMatrix;
        if ($matrixSent) {
            // الصلاحياتُ الدقيقةُ المُعلَنةُ في الكتالوج (Permissions 360 · م1) — تُجمَع من
            // النموذجِ وتُحفَظ في نفسِ الصفّ، فلا يمحوها إعادةُ بناءِ المصفوفةِ صمتاً.
            $fine = hub_fine_perms();
            $fineKeys = array_keys($fine);
            foreach (array_keys(hub_modules()) as $mod) {
                $row = [];
                foreach (array_keys($this->ops) as $op) {
                    if ($r->boolean("matrix.$mod.$op")) $row[$op] = 1;
                }
                // مفاتيحُ الكتالوجِ المنطبقةُ على هذه الوحدة — مربّعُ اختيارٍ لكلٍّ (النموذجُ حاكم)
                foreach ($fine as $fk => $def) {
                    $mods = (array) ($def['modules'] ?? []);
                    $applies = in_array('*', $mods, true) || in_array($mod, $mods, true);
                    if ($applies && $r->boolean("matrix.$mod.$fk")) $row[$fk] = 1;
                }
                // **لا محوَ لمفتاحٍ مسمّى غيرِ مُعلَن**: صلاحيةٌ دقيقةٌ قديمةٌ لا يعرضها النموذجُ
                // تُحمَل كما هي من الصفّ السابق (وإلا مُحيت صمتاً عند أيِّ حفظٍ للدور).
                foreach ((array) ($prevMatrix[$mod] ?? []) as $k => $v) {
                    if ($v && ! array_key_exists($k, $this->ops)
                        && ! in_array($k, $fineKeys, true)) {
                        $row[$k] = 1;
                    }
                }
                // **الكتابة تستلزم العرض**: دورٌ يعدّل ولا يرى حالةٌ لا تُستعمل —
                // كل قارئ يمرّ بـhub_can(...,'v') أولاً، فالإضافة بلا عرض صمتٌ محض.
                if ($row) { $row['v'] = 1; $matrix[$mod] = $row; }
            }
        }
        if (! $matrixSent && ! $matrix && ! empty($tpl['matrix'])) $matrix = $tpl['matrix'];

        // الأعلام السبعة التي يقرؤها النظام فعلاً (hub_flag). ومربّع الاختيار
        // غير المؤشَّر لا يُرسَل أصلاً، فلا يُفرَّق بين «أُلغيت كلها» و«لم يُرسَل
        // القسم» إلا بعلامةٍ صريحة: `flags_submitted`.
        $flagsSent = $r->has('flags') || $r->boolean('flags_submitted');
        $flags = (array) ($role?->flags ?? []);
        if ($flagsSent) {
            $flags = [];
            foreach (array_keys(self::FLAGS) as $f) {
                if ($r->boolean("flags.$f")) $flags[$f] = 1;
            }
        }
        if (! $flagsSent && ! $flags && ! empty($tpl['flags'])) $flags = $tpl['flags'];
        // تُكتب صراحةً: غيابُها دورٌ سبقها فيجمع كما كان، والدورُ الجديد لا يجمع حتى يُختار له
        if ($flagsSent || $role === null) $flags += [\App\Support\Access\OneCompany::FLAG => 0];

        /*
         * صلاحيات مستوى الحقل — **لا تُبنى من الصفر إلا إن أُرسل قسمُها**.
         *
         * كان القسم يرسل قائمةً منسدلة لكل حقلٍ في النظام (١٢٢٠ قائمة) فيتجاوز
         * الطلبُ `max_input_vars` الافتراضي (١٠٠٠)، وPHP **يقصّ** الزائد بلا
         * خطأ — ثم يُعاد البناء من المقصوص فتُمحى كل قيود الذيل: يحفظ المالك
         * تعديلاً في اسم الدور فيُكشف الراتب لعشرات الأدوار صمتاً.
         * الآن: النموذج لا يرسل إلا القيود القائمة، والعلامة `fr_submitted`
         * تفرّق بين «أُفرِغت عمداً» و«لم يصل القسم».
         */
        $frSent = $r->has('fr') || $r->boolean('fr_submitted');
        $fieldRules = (array) ($role?->field_rules ?? []);
        if ($frSent) {
            $fieldRules = [];
            foreach ((array) $r->input('fr', []) as $mod => $fields) {
                if (! hub_mod((string) $mod)) continue;
                foreach ((array) $fields as $fk => $mode) {
                    if (in_array($mode, ['ro', 'hide'], true)) $fieldRules[$mod][$fk] = $mode;
                }
            }
        }
        if (! $frSent && ! $fieldRules && ! empty($tpl['field_rules'])) $fieldRules = $tpl['field_rules'];

        return $d + ['matrix' => $matrix, 'flags' => $flags, 'is_owner' => false,
                     'field_rules' => $fieldRules ?: null];
    }
}
