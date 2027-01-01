<?php

namespace App\Support\Platform;

use App\Models\Flow;
use App\Models\HubNotification;
use App\Models\OutboxMessage;
use App\Models\Task;
use App\Models\User;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Database\Eloquent\Model;

/**
 * محرك مسارات العمل: يُستدعى عند إنشاء/تعديل/تغيير حالة أي سجل،
 * يطابق المسارات المفعلة وشرطها ثم ينفذ إجراءاتها.
 * القوالب: {مفتاح_الحقل} و{_display} و{_module} و{_by}
 */
class FlowRunner
{
    /** نوعُ إشعار «فاز العرض» — وهو نفسُه ذاكرةُ عدم التكرار (لا عمودَ جديد) */
    public const QUOTE_WON = 'quote.won';

    /** @param string $event created|updated|status */
    /**
     * نقطة النداء التاريخية من المتحكمات — صارت تُفوِّض للناقل.
     * الناقل يُنادي الويبهوكس ثم المسارات بالترتيب نفسه، فالسلوك القائم لم يتغيّر،
     * ويُضاف فوقه بثُّ الأحداث الدلالية.
     */
    public static function fire(string $event, string $module, Model $m, ?string $statusTo = null): void
    {
        HubEvents::dispatch($event, $module, $m, $statusTo);
    }

    /** تنفيذ المسارات المطابقة — مشتركٌ في الناقل، لا يُنادى مباشرة */
    public static function run(string $event, string $module, Model $m, ?string $statusTo = null): void
    {
        // تسليماتُ النظام المدمجة أولاً — وعدٌ لا ينتظر مساراً يكتبه المستخدم
        self::builtins($event, $module, $m);

        try {
            $flows = Flow::where('enabled', true)->where('module', $module)->where('event', $event)->get();
            if ($flows->isEmpty()) return;

            $def = hub_mod($module);
            if (! $def) return;

            foreach ($flows as $flow) {
                // مطابقة مطبَّعة كطبقة الأحداث الدلالية: status_to يُدخل نصاً حراً،
                // فتنويعة همزة/تاء مربوطة («منجزه» عن «منجزة») كانت تعطّل المسار بصمت
                if ($event === 'status' && trim((string) $flow->status_to) !== ''
                    && hub_ar_norm(trim((string) $flow->status_to)) !== hub_ar_norm(trim((string) $statusTo))) continue;
                if (! self::condPass($flow, $def, $m)) continue;

                $ok = 0; $steps = []; $t0 = hrtime(true);
                foreach ((array) $flow->actions as $a) {
                    // إجراء واحد لا يوقف البقية — لكن عطله يُبلَّغ لا يُبتلع
                    $type = (string) ($a['type'] ?? '?');
                    try {
                        self::act($a + ['_flow' => (string) $flow->name, '_by' => $flow->created_by, '_outward' => in_array($type, ['tg', 'mail'], true) ? \App\Support\Platform\Outward\Outward::of($flow) : []], $def, $module, $m);
                        $ok++; $steps[] = ['type' => $type, 'ok' => true] + ($type === \App\Support\Ai\Workforce\Heard::ACTION ? ['deployment' => (string) ($a['deployment'] ?? '')] : []);
                    } catch (\Throwable $e) {
                        report($e);
                        $steps[] = ['type' => $type, 'ok' => false,
                                    'error' => mb_substr(Redactor::text(Redactor::sql($e->getMessage())), 0, 200)];
                    }
                }
                // سجلُّ التشغيل: الفشلُ يُرى حيث يُدار المسار لا في سجلّ الأخطاء وحدَه (W1)
                FlowMonitor::record($flow, $module, (string) $m->getKey(), $event, $steps, (int) ((hrtime(true) - $t0) / 1e6));
                // «آخر تشغيل: قبل دقيقة» لا تُكتب وكلُّ الإجراءات فشلت —
                // كانت الشاشة تُظهر مساراً معطوباً بمظهر السليم
                if ($ok) {
                    $flow->increment('runs');
                    $flow->forceFill(['last_run_at' => now()])->saveQuietly();
                }
            }
        } catch (\Throwable $e) {
            // المسارات لا تكسر العملية الأصلية أبداً — وعطلها يُبلَّغ كما تفعل HubAutomation
            report($e);
        }
    }

    /**
     * **تسليماتٌ مدمجةٌ على المحرّك نفسِه** — لا محرّكَ أحداثٍ ثانياً.
     *
     * آثارٌ يَعِد بها النظامُ نفسُه عبر حدود الوحدات، لا ينتظر أن يكتبها المستخدمُ
     * مساراً: تُنفَّذ من `run` فتصل من **كل** بابٍ يُطلق الحدث (أزرارُ مسار العرض،
     * النموذجُ العامّ، الكانبان، التغييرُ الجماعيّ، API) لا من متحكّمٍ واحدٍ يُنسى
     * إخوتُه. وتُقرأ على **الاسم الدلاليّ** المُصرَّح في `config('hub.events')`،
     * فمفرداتُ الحالة تبقى في السجل لا في الشيفرة. عطلُها لا يكسر العمليةَ
     * الأصلية ولا بقيةَ المسارات — يُبلَّغ ولا يُبتلع (نمطُ `act`).
     */
    protected static function builtins(string $event, string $module, Model $m): void
    {
        try {
            if ($module === 'quotes' && $event === 'quote.accepted') self::quoteWon($m);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * **(الجولة 2 · G4) فوزُ العرض يُشعر مَن سيُنفّذ.**
     *
     * كان القبولُ حدثاً صامتاً: مديرةُ المشروع المعيَّنة في العرض (`pm_id`) لا تعلم
     * أنّ عليها بدءَ التسليم — لا إشعارَ ولا بندٌ في بوّابتها — فينقطع الخيطُ بين
     * المبيعات والتنفيذ رغم أنّ كلَّ خطوةٍ تعمل وحدَها. يُشعَر مديرُ التنفيذ وصاحبُ
     * العرض (إن اختلف)، والنصُّ يقول **ما المطلوبُ فعلُه** لا الخبرَ وحدَه.
     *
     * ثلاثةُ حرّاسٍ لا يُخلّ بها:
     *  ١) **الفاعلُ لا يُشعر نفسَه** بما فعله (نمطُ `ModuleController::notifyAssignee`).
     *  ٢) **الأهليّة** كمستلمِ المسار المسمّى: رؤيةُ الوحدة + نطاقُ السجل
     *     (`eligibleExplicitRecipient`) — فلا يحمل الإشعارُ اسمَ العرض ومبلغَه
     *     إلى معزولٍ عنه.
     *  ٣) **مرّةً واحدةً لكل مستلم**: الذاكرةُ إشعارُه القائمُ نفسُه
     *     (`kind=quote.won` على هذا السجل) — فنقرةُ قبولٍ ثانيةٌ أو حفظٌ يعيد
     *     الحالةَ نفسَها لا يُضاعف الإشعار، وpm==owner لا يُشعَر مرّتين.
     */
    protected static function quoteWon(Model $q): void
    {
        $actor = (string) (auth()->id() ?? '');
        $title = trim((string) ($q->title ?? ''));
        $text = fn (bool $noSum) => '🏆 فاز العرض ' . (string) ($q->doc_no ?? '') . ($title !== '' ? ' — ' . $title : '')
            . ($noSum ? ': ' : ' (' . \App\Support\Finance\Currency::text($q->total ?? 0, (string) ($q->currency ?? '')) . '): ')
            . 'ابدأ التسليم — حوّله لمشروعٍ وارتباط من صفحة العرض، وراجِع جدولَ الدفعات لإصدار الدفعة المقدّمة.';

        foreach ([$q->pm_id ?? null, $q->owner_id ?? null] as $uid) {
            $uid = (string) ($uid ?? '');
            if ($uid === '' || $uid === $actor) continue;
            if (! self::eligibleExplicitRecipient($uid, 'quotes', $q)) continue;
            if (HubNotification::where('user_id', $uid)->where('kind', self::QUOTE_WON)
                ->where('module', 'quotes')->where('record_id', $q->getKey())->exists()) continue;

            hub_notify($uid, self::QUOTE_WON, $text(FieldMask::hiddenFrom($uid, 'quotes', ['total', 'currency'])), 'quotes', (string) $q->getKey(), ['repeat_key' => self::QUOTE_WON . ':' . $q->getKey()]);
        }
    }

    /**
     * تجربة جافة: يقيّم المسار على سجل حقيقي ويصف ما **سيحدث** دون تنفيذ أي
     * إجراء — لا إشعار يُرسل ولا مهمة تُنشأ ولا حقل يُكتب. أمان تكامل n8n:
     * ترى أثر المسار قبل أن تفعّله على بياناتك.
     */
    public static function simulate(Flow $flow, string $module, Model $m, ?string $statusTo = null): array
    {
        $def = hub_mod($module);
        if (! $def) return ['ok' => false, 'why' => 'وحدة غير معروفة', 'actions' => []];

        // مطابقة الحالة (الحدث مضمون: المسار مُختار لحدثه في الواجهة)
        $statusMatch = true; $statusWhy = '';
        if ($flow->event === 'status' && trim((string) $flow->status_to) !== '') {
            $statusMatch = hub_ar_norm(trim((string) $flow->status_to)) === hub_ar_norm(trim((string) $statusTo));
            $statusWhy = "الحالة المطلوبة «{$flow->status_to}»، والمُختبَرة «" . ($statusTo ?: '—') . '»';
        }

        // الشرط
        $condPass = self::condPass($flow, $def, $m);
        $condWhy = '';
        if ($flow->cond_field) {
            $field = collect($def['fields'])->firstWhere('key', $flow->cond_field);
            $cur = $field ? $m->{$field['col']} : null;
            $cur = is_array($cur) ? implode('،', $cur) : (string) $cur;
            $ops = ['eq' => 'يساوي', 'has' => 'يحوي', 'gt' => 'أكبر من', 'lt' => 'أصغر من'];
            $condWhy = ($field['label'] ?? $flow->cond_field) . " («{$cur}») "
                . ($ops[$flow->cond_op] ?? '=') . " «{$flow->cond_value}»";
        }

        $wouldRun = $statusMatch && $condPass;

        // وصف الإجراءات بقوالبها محلولةً — بلا تنفيذ
        $actions = [];
        foreach ((array) $flow->actions as $a) {
            $actions[] = self::describe($a, $def, $module, $m);
        }

        return [
            'ok' => $wouldRun,
            'statusMatch' => $statusMatch, 'statusWhy' => $statusWhy,
            'condPass' => $condPass, 'condWhy' => $condWhy,
            'actions' => $actions,
            'record' => self::display($def, $module, $m),
        ];
    }

    /** وصف إجراء واحد بقالبه محلولاً — انعكاس act() بلا آثار جانبية */
    protected static function describe(array $a, array $def, string $module, Model $m): array
    {
        $text = self::tpl((string) ($a['text'] ?? ''), $def, $module, $m);
        $type = $a['type'] ?? '';

        return match ($type) {
            'notify' => ['icon' => '🔔', 'label' => 'إشعار داخلي',
                'detail' => (($a['to'] ?? 'owners') === 'owners' ? 'إلى المالكين' : 'إلى مستخدم محدد')
                    . ': ' . ($text ?: 'حدث في ' . $def['label'])],
            'tg' => ['icon' => '📨', 'label' => 'رسالة تلجرام', 'detail' => $text ?: '—'],
            'mail' => ['icon' => '✉️', 'label' => 'بريد إلكتروني',
                'detail' => 'إلى ' . ($a['to_email'] ?? '—') . ': ' . ($text ?: '—')],
            'task' => ['icon' => '✅', 'label' => 'إنشاء مهمة',
                'detail' => $text ?: ('متابعة: ' . self::display($def, $module, $m))],
            'set' => ['icon' => '✏️', 'label' => 'تعيين حقل',
                'detail' => (collect($def['fields'])->firstWhere('key', $a['field'] ?? '')['label'] ?? ($a['field'] ?? '—'))
                    . ' ← «' . ($a['value'] ?? '') . '»'],
            'digital' => ['icon' => '🤖', 'label' => 'عمل لموظف رقمي',
                'detail' => trim((string) ($a['text'] ?? '')) . '، وما تشابه في دقائق عمل واحد'],
            default => ['icon' => '❓', 'label' => 'إجراء غير معروف', 'detail' => $type],
        };
    }

    /* ── الشرط ── */
    protected static function condPass(Flow $f, array $def, Model $m): bool
    {
        if (! $f->cond_field) return true;
        $field = collect($def['fields'])->firstWhere('key', $f->cond_field);
        // حقلٌ اختفى من التعريف (أُعيدت تسميته، أو بُدّلت وحدة المسار): الشرط
        // لا يُقيَّم فلا يمرّ — المرورُ المفتوح كان يحوّل مساراً مشروطاً
        // بـ«المبلغ أكبر من ١٠٠٠» إلى مسارٍ يطلق على كل سجل بصمت
        if (! $field) return false;
        $v = $m->{$field['col']};
        if (is_array($v)) $v = implode('،', $v);
        $v = (string) $v;
        $want = (string) $f->cond_value;

        return match ($f->cond_op) {
            'has'   => $want !== '' && mb_stripos($v, $want) !== false,
            'gt'    => is_numeric($v) && is_numeric($want) && (float) $v > (float) $want,
            'lt'    => is_numeric($v) && is_numeric($want) && (float) $v < (float) $want,
            // تطبيع عربي كمطابقة الحالة — التنويعة الإملائية لا تعطّل الشرط
            default => hub_ar_norm(trim($v)) === hub_ar_norm(trim($want)),
        };
    }

    /**
     * **أهليّةُ المستلمِ المسمّى** (Permissions 360 · 18.2): معرّفٌ مكتوبٌ في تعريفِ
     * المسارِ ليس تفويضاً — يُشعَر فقط إن كان مستخدماً قائماً يملك رؤيةَ الوحدةِ
     * والسجلُّ ضمنَ نطاقِه (نظيرَ فرعِ «owners» عبر hub_approvers_for). وإلا `[]`
     * فيُتخطّى الإجراءُ لهذا المستلمِ بصمت (المسارُ نفسُه يبقى يعمل لغيرِه).
     */
    protected static function eligibleExplicitRecipient(string $uid, string $module, Model $m): array
    {
        if ($uid === '') return [];
        $u = User::whereNull('deleted_at')->find($uid);
        if (! $u || ! hub_can($u, $module, 'v')) return [];

        $md = hub_mod($module);
        if ($md && ! hub_scope(
            \Illuminate\Support\Facades\DB::table($md['table'])->whereNull('deleted_at')->where('id', $m->getKey()),
            $module, $u)->exists()) {
            return [];
        }

        return [(string) $uid];
    }

    /**
     * مهمّةُ المسار بشركة سجلّها ورابطِه. كانت بلا شركة، والمهمّةُ بلا شركةٍ يقرؤها كلُّ معزول —
     * فيبلغ اسمُ السجلّ موظفي شركةٍ أخرى. وسجلٌّ لا تُعرف شركتُه وهو محجوبٌ عن المعزولين
     * لا يُذكر اسمُه في المهمّة: من يملك فتحَه يبلغه من الرابط (`TaskOrigin`).
     */
    protected static function openTask(array $a, string $text, array $def, string $module, Model $m): void
    {
        $company = RecordCompany::of($module, $m);
        $named = $company !== null || hub_company_null_is_unowned($module) || hub_tenancy_exempt($module);
        if (! $named && str_contains((string) ($a['text'] ?? ''), '{')) $text = '';
        $what = $named ? self::display($def, $module, $m) : 'سجلٌّ بلا شركة — افتحه من الرابط';

        // مُكلَّفٌ لا يرى شركةَ السجلّ لا تُسنَد إليه مهمّةٌ لن يراها ولا يُشعَر باسمها
        $to = User::whereNull('deleted_at')->find((string) ($a['assignee'] ?? ''));
        $cos = $to ? hub_company_ids($to) : null;
        $barred = $to && $company !== null && $cos !== null && ! in_array($company, $cos, true);

        Task::create([
            'title' => mb_substr($text ?: ('متابعة: ' . $what), 0, 290),
            'project_id' => $m->project_id ?? null,
            'company_id' => $company,
            'assignee_id' => $barred ? null : ($to?->id),
            'status' => 'جديدة',
            'description' => 'أُنشئت آلياً بمسار عمل من ' . $def['label'] . ': ' . $what
                . ($barred ? "\nبلا مسؤول: المكلَّفُ في المسار لا يرى شركةَ هذا السجلّ." : ''),
            'meta' => ['origin' => ['kind' => 'flow', 'module' => $module, 'record' => (string) $m->getKey(),
                'at' => now()->toDateTimeString()]],
        ]);
    }

    /* ── الإجراءات ── */
    protected static function act(array $a, array $def, string $module, Model $m): void
    {
        $text = self::tpl((string) ($a['text'] ?? ''), $def, $module, $m);
        $severity = $module === 'incidents' ? $m->getAttribute('severity') : null;   // حادثٌ حرج لا ينتظر نهايةَ الهدوء

        switch ($a['type'] ?? '') {
            case 'notify':
                // «owners» = المعتمِدون الذين يرون هذا السجل (نطاقٌ لكلّ مستلم) —
                // فلا يُسرَّب اسمُ السجل عبر حدّ العزل من مسار عمل.
                // Permissions 360 · 18.2 — والمستلمُ **المسمّى** في تعريفِ المسار يمرّ
                // بالبوّابتين نفسِهما (رؤيةُ الوحدةِ + نطاقُ السجل) وإلا يُتخطّى: تعريفُ
                // مسارٍ قديمٌ لا يمنح مستخدماً فَقَد صلاحيتَه نصّاً يحمل اسمَ السجل.
                $targets = ($a['to'] ?? 'owners') === 'owners'
                    ? hub_approvers_for($module, $m->id)
                    : self::eligibleExplicitRecipient((string) $a['to'], $module, $m);
                foreach (array_unique($targets) as $uid) {
                    if (! $uid) continue;
                    // قيمُ الحقول في النصّ بحقول **مستلمه** هو: المحجوبُ عنه يُكتب «••••» كالحسّاس
                    $text = self::tpl((string) ($a['text'] ?? ''), $def, $module, $m, User::with('role')->find($uid));
                    HubNotification::create([
                        'user_id' => $uid, 'kind' => 'flow',
                        // نصُّ إجراء المسار يصل بلا حدٍّ من شاشة المسارات، والعمود
                        // ٦٠٠ — والفشل هنا **صامت** لأن act() ملفوفةٌ بـcatch
                        'text' => hub_fit($text ?: ('حدث في ' . $def['label']),
                            hub_col_max('notifications_hub', 'text') ?? 590),
                        'module' => $module, 'record_id' => $m->id,
                        'read' => false, 'created_at' => now(), 'severity' => $severity,
                    ]);
                }
                break;

            case 'tg':
                OutboxMessage::create([
                    'urgent' => \App\Support\Collaboration\NotificationUrgency::is('flow', $severity),
                    'kind' => 'flow', 'channel' => 'tg', ...($a['_outward'] ?? []), 'text' => hub_fit($text, hub_col_max('outbox', 'text') ?? 790),
                    'state' => 'queued', 'created_at' => now(),
                ]);
                break;

            case 'mail':
                OutboxMessage::create([
                    'urgent' => \App\Support\Collaboration\NotificationUrgency::is('flow', $severity),
                    'kind' => 'flow', 'channel' => 'mail', ...($a['_outward'] ?? []),
                    'target' => hub_fit((string) ($a['to_email'] ?? ''), hub_col_max('outbox', 'target') ?? 290),
                    'text' => hub_fit($text, hub_col_max('outbox', 'text') ?? 790),
                    'state' => 'queued', 'created_at' => now(),
                ]);
                break;

            case 'task':
                self::openTask($a, $text, $def, $module, $m);
                break;

            case \App\Support\Ai\Workforce\Heard::ACTION:
                \App\Support\Ai\Workforce\Heard::hear((string) ($a['deployment'] ?? ''), \App\Support\Ai\Workforce\Heard::author($a, $a['_by'] ?? null));
                break;

            case 'set':
                $field = collect($def['fields'])->firstWhere('key', $a['field'] ?? '');
                if ($field && ! in_array($field['type'], ['file', 'img', 'sec'], true)) {
                    $old = $m->{$field['col']};
                    $m->{$field['col']} = (string) ($a['value'] ?? '');
                    try {
                        \App\Support\Finance\Closing\PeriodLock::check($m);   // الحفظُ الصامت لا يبلغه قفلُ الفترة
                        $m->saveQuietly();   // بلا إطلاق مسارات جديدة — حماية من الحلقات
                    } catch (\Throwable $e) {
                        // ردّه حارسُ السجلّ: يُعاد كما كان كي لا يحفظه إجراءٌ تالٍ، ويظهر الرفضُ في سجلّ المسار
                        $m->{$field['col']} = $old;
                        throw $e;
                    }
                    // **لكن بأثرٍ تدقيقيّ** (v2.399): الحفظُ الصامت كان يغيّر سجلَّ أعمالٍ بلا قيدٍ
                    // يقول ماذا تغيّر ولماذا — فتاريخُ السجل يناقض حالتَه.
                    if ((string) $old !== (string) $m->{$field['col']} && method_exists($m, 'writeAudit')) {
                        try {
                            request()->merge(['_reason' => 'مسار عمل: ' . ($a['_flow'] ?? '')]);
                            $m->writeAudit('تعديل', [$field['col'] => $old], [$field['col'] => $m->{$field['col']}]);
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                }
                break;
        }
    }

    /* ── القوالب ── */
    protected static function tpl(string $t, array $def, string $module, Model $m, ?User $to = null): string
    {
        if ($t === '') return '';

        // **تمريرةٌ واحدة على القالب الأصلي وحده.** كانت {_display}/{_by} تُستبدل
        // أولاً ثم يمرّ الناتج كله على حلّال رموز الحقول — فسجلٌّ سُمّي «{secret}»
        // أو مستخدمٌ اسمه «{salary}» يُحلّ رمزُه المحقون إلى قيمة الحقل الفعلية
        // ويخرج في إشعارٍ أو تلجرام أو بريد: تسريبٌ لا يحتاج صلاحية مالك.
        return preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/u', function ($mm) use ($def, $module, $m, $to) {
            switch ($mm[1]) {
                case '_display': return self::display($def, $module, $m);
                case '_module':  return $def['label'];
                case '_by':      return auth()->user()->name ?? 'النظام';
            }
            $f = collect($def['fields'])->firstWhere('key', $mm[1]);
            if (! $f) return $mm[0];
            // الحقول السرية والملفات لا تُحلّ قالباً: النموذج يستثنيها من القوائم
            // والكتابة ترفضها — وكان القالب وحده يسرّبها خامّةً خارج الخزنة
            if (in_array($f['type'] ?? '', ['sec', 'file', 'img'], true)) return $mm[0];

            /*
             * **وأمنُ الحقلِ يسري هنا كما يسري في الشاشات** (مجلس الخبراء · AUT-07).
             *
             * كان الاستثناءُ **بالنوع** وحدَه، و«الراتب الأساسي» نوعُه `num` —
             * فيُحَلُّ خامّاً في نصِّ إشعار. وأُثبت حيّاً: «راتب حسين علي: 1401.000».
             * وطبقةُ الأتمتةِ بذلك تُخرج من الحقلِ ما منعته طبقةُ الصلاحيّات، **بلا
             * علمِ صاحبةِ المجال** التي لا تملك `/admin/flows` أصلاً — والإشعارُ
             * الناتجُ قد يبلغ **حسابَ بوّابةِ عميل**، فوجهاتُه لا تُميّزها.
             *
             * **والتقنيعُ ضبطٌ لا تعطيل:** القالبُ يعمل والإشعارُ يصل، وتُحجَب
             * القيمةُ وحدَها — نظيرَ ما تفعله الشاشةُ حين تقنّع الحقلَ نفسَه. ومن
             * أراد الرقمَ فتحه في وحدتِه بصلاحيّتِه، حيث يُحاسَب عليه.
             *
             * ولا يُقرأ هنا `hub_field_mode` (المستخدمِ الحاليّ): المسارُ قد يُشغَّل
             * من مهمّةٍ مجدولةٍ بلا مستخدم، **ومن يقرأ النصَّ ليس من كتبه** — فالحكمُ
             * على **تصنيفِ الحقل** لا على قارئٍ بعينه.
             */
            if (hub_field_sensitive($module, (string) ($f['key'] ?? ''))) return '••••';
            if ($to && FieldMask::hidden($module, (string) $f['key'], $to)) return '••••';

            $v = $m->{$f['col']};

            return is_array($v) ? implode('،', $v) : (string) $v;
        }, $t);
    }

    protected static function display(array $def, string $module, Model $m): string
    {
        return \Illuminate\Support\Str::limit((string) ($m->{hub_display_col($module)} ?? $m->id), 60);
    }
}
