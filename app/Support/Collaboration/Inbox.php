<?php

namespace App\Support\Collaboration;

use App\Support\Access\OneCompany;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Ops\ErrorLog;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\RecordCompany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الصندوق الموحّد — ما ينتظر تصرّفي، صفّاً واحداً مرتّباً بالإلحاح.
 *
 * كان الانتظار موزّعاً على أحد عشر جدولاً: موافقةٌ في وحدة، وطلبٌ داخلي في
 * أخرى، وسياسةٌ تنتظر إقراري في ثالثة، والتزامٌ تعاقديّ عليّ في رابعة. البوابة
 * كانت تعرض بعضها في **صناديق منفصلة** لكلٍّ منها سقفُه — فلا تعرف أيُّ الأشياء
 * أعجل: متأخرٌ منذ أسبوع في صندوق، أم ما يستحق بعد شهرٍ في الصندوق المجاور.
 *
 * هذا الجامع يقرأ المصادر كلها، يوحّد شكلها، ويرتّبها بحاويةٍ واحدة:
 * متأخر ← اليوم ← هذا الأسبوع ← لاحقاً ← بلا موعد. والعدّ في الشريط الجانبي
 * من المتأخر والمستحق اليوم وحدهما — عدّادٌ يشمل كل شيء لا يُنظر إليه.
 *
 * وكل مصدرٍ خلف `hub_can` ونطاقه: الصندوق يجمع، ولا يفتح باباً مغلقاً. وما حُجب عن
 * صاحبه من حقول الوحدة يسقط من صفِّه قبل أن يُكتب منه نصٌّ أو يُحسَب منه موعد (`seen`).
 */
class Inbox
{
    public const TTL = 60;

    /** الجداول التي يقرؤها الصندوق — ختمُها جزءٌ من مفتاحه فلا يعرض ما بطل */
    public const TABLES = ['roles', 'users', 'approvals', 'record_acks', 'sign_requests', 'policies', 'policy_acks',
        'kb_articles', 'internal_requests', 'leave_requests', 'tasks', 'decisions',
        // employees: يُقرأ للوثائق الشخصية (إقامةٌ تنتهي) وكان غائباً عن الختم —
        // فتعديلُ الملف لا يُبطل الخبيئة ويبقى المُنجَز معروضاً حتى تنتهي المهلة
        'employees', 'tickets', 'meetings', 'contract_obligations', 'compliance_items',
        // assets: مصدرُ الإقرارات (Acks::pending) يقرأ عهدَ الأصول عبر holder_id،
        // وكان غائباً عن الختم — فعهدةٌ جديدة تنتظر إقراري لا تُبطل الصندوق
        'assets',
        // الخططُ ومراجعاتُها: تسجيلُ مراجعةٍ يُنهي انتظارَها
        'strategic_plans', 'strategic_plan_versions', 'strategic_reviews', 'company_features', ...DutyBook::TABLES];

    /** المصدرُ ⇒ وحدتُه ومفتاحُ موعده: الموعدُ المحجوبُ يُقال محجوباً، لا «بلا موعد» */
    private const DUE = ['approvals' => ['approvals', 'due'], 'policies' => ['policies', 'effDate'], 'requests' => ['requests', 'needBy'],
        'leaves' => ['leaves', 'from'], 'tasks' => ['tasks', 'due'], 'decisions' => ['decisions', 'due'], 'meetings' => ['meetings', 'dt'],
        'obligations' => ['obligations', 'due'], 'compliance' => ['compliance', 'due']];

    /** الحاويات مرتّبةً — الرقم هو الترتيب */
    public const BUCKETS = [
        0 => ['label' => 'متأخر',        'icon' => '🔴', 'tone' => 'bad'],
        1 => ['label' => 'اليوم',        'icon' => '🟠', 'tone' => 'wn'],
        2 => ['label' => 'هذا الأسبوع',  'icon' => '🟡', 'tone' => 'wn'],
        3 => ['label' => 'لاحقاً',       'icon' => '⚪', 'tone' => ''],
        4 => ['label' => 'بلا موعد',     'icon' => '⚫', 'tone' => ''],
    ];

    /** المصادرُ بترتيبها: اسمُها لمن يقرأ، وأكثرُ ما يُقرأ منها — فمصدرٌ بلغه قد يكون وراءه غيرُه */
    public const SOURCES = [
        'approvals' => ['الموافقات', 40], 'acks' => ['الإقرارات', 30], 'signatures' => ['التوقيعات المعلّقة', 20],
        'policies' => ['السياسات', 40], 'mustRead' => ['القراءات الإلزامية', 20], 'requests' => ['الطلبات الداخلية', 20],
        'leaves' => ['طلبات الإجازة', 20], 'tasks' => ['المهام', 30], 'decisions' => ['القرارات', 20], 'tickets' => ['التذاكر', 20],
        'meetings' => ['الاجتماعات', 12], 'obligations' => ['الالتزامات التعاقدية', 20], 'compliance' => ['الالتزامات النظامية', 20], 'plans' => ['مراجعات الخطط', null],
    ];

    /**
     * كل ما ينتظر تصرّف المستخدم، مرتّباً.
     *
     * مخبّأ ببصمة النطاق: هذا القارئ يقرأ ثلاثة عشر مصدراً، وشارةُ الشريط
     * الجانبي تستدعيه في **كل صفحة** — فحسابُه في كل طلبٍ يجعل ثمنَ فتح أي
     * شاشةٍ ثمنَ فتح البوابة كاملةً.
     */
    public static function items($user = null): array
    {
        return self::read($user)['items'];
    }

    /**
     * الصندوقُ وما ينقصه: مصدرٌ تعذّرت قراءتُه، ومصدرٌ بلغ سقفَه وكم قُرئ منه.
     *
     * @return array{items: list<array<string, mixed>>, failed: list<string>, full: array<string, int>} المصادرُ بمفاتيح `SOURCES`
     */
    public static function read($user = null): array
    {
        $user = $user ?? auth()->user();
        if (! $user) return ['items' => [], 'failed' => [], 'full' => []];

        // شارتُه على كلِّ صفحة، فمن لا يجمع بين شركاته لا تجمعها له صفحةٌ لا تسأله عن شركته
        return OneCompany::strictly(fn () => hub_cached('inbox:read:' . ($user->role_id ?? '0') . ':' . $user->id
            . hub_data_stamp(self::TABLES),
            self::TTL, (bool) request()->query('fresh'), fn () => self::build($user)));
    }

    protected static function build($user): array
    {
        $out = $failed = $full = [];
        foreach (self::SOURCES as $src => [, $most]) {
            try {
                $blind = isset(self::DUE[$src]) && FieldMask::hidden(self::DUE[$src][0], self::DUE[$src][1], $user);
                $rows = self::{$src}($user);
                foreach ($rows as $one) {
                    if ($blind) $one = ['veil' => true, 'why' => ltrim($one['why'] . ' · موعدُه ' . FieldMask::TEXT, ' ·')] + $one;
                    $out[] = self::stamp($one);
                }
                if ($most !== null && count($rows) >= $most) $full[$src] = count($rows);
            } catch (\Throwable $e) {
                $failed[] = $src;
                // مصدرٌ سقط لا يُسقط الصندوق كله — البوابة أهمّ من أيّ صفٍّ فيها
                // الصنف `App\Models\ErrorLog` لا وجود له — فكانت المِصْيدة نفسها
                // ترمي `Class not found` وتُسقط الصندوق: حارسٌ يقتل من يحرسه
                ErrorLog::capture('php', "inbox: سقط مصدر {$src} — " . $e->getMessage(),
                    __FILE__, __LINE__);
            }
        }

        // والعنوانُ يفصل المتساوي: بلا موعدٍ ظاهرٍ لا يبقى ترتيبُ القاعدة دليلاً على الأعجل
        usort($out, fn ($a, $b) => [$a['bucket'], $a['due'] ?? '9999', $a['label'], $a['title']]
                              <=> [$b['bucket'], $b['due'] ?? '9999', $b['label'], $b['title']]);

        return ['items' => $out, 'failed' => $failed, 'full' => $full];
    }

    /** سجلُّ العنصرِ من رابطه، أو `null` لما لا سجلَّ وحدةٍ وراءه @return array{module: string, id: string}|null */
    public static function target(?string $url): ?array
    {
        return $url && preg_match('~/m/([a-z0-9_]+)/([0-9a-f-]{8,})~i', $url, $m) ? ['module' => $m[1], 'id' => $m[2]] : null;
    }

    /** عدد ما لا يحتمل التأجيل — للشارة في الشريط الجانبي */
    public static function count($user = null): int
    {
        $user = $user ?? auth()->user();
        if (! $user) return 0;

        // من خبيئة الصفّ نفسه: عدٌّ منفصلٌ كان يعيد بناء الصندوق كاملاً مرةً أخرى
        return collect(self::items($user))->where('bucket', '<=', 1)->count();
    }

    /** ملخّصٌ بالحاويات — للترويسة */
    public static function summary(array $items): array
    {
        $by = collect($items)->groupBy('bucket');

        return collect(self::BUCKETS)->map(fn ($b, $k) => $b + ['n' => $by->get($k, collect())->count()])
            ->filter(fn ($b) => $b['n'] > 0)->all();
    }

    /* ────────── المصادر ────────── */

    /** ما هو باسمه يصله أينما كان. ومن لا يجمع بين شركاته يصله ما في المختارة */
    private static function inOne(string $module, $q, $u)
    {
        return OneCompany::combines($u) ? $q : hub_scope($q, $module, $u);
    }

    /** الصفوفُ كما يراها صاحبُ الصندوق: بلا قيم ما حُجب عنه، وعنوانُها مقنَّعٌ إن حُجب */
    private static function seen(string $module, $rows, $u)
    {
        $title = hub_display_col($module);
        $blind = in_array($title, FieldMask::columns($module, $u), true);
        FieldMask::rows($module, $rows, $u);
        if ($blind) foreach ($rows as $r) $r->{$title} = FieldMask::TEXT;

        return $rows;
    }

    /** موافقاتٌ أنا معتمِدها ولم تُحسم — والحسم من الصندوق مباشرةً */
    protected static function approvals($u): array
    {
        if (! Schema::hasTable('approvals') || ! hub_can($u, 'approvals', 'v')) return [];

        return \App\Support\Platform\TwoPeople::exclude(hub_scope(DB::table('approvals')->whereNull('deleted_at'), 'approvals', $u), $u)
            ->tap(fn ($q) => \App\Support\Platform\Approvals\ApprovalChain::waitingOn($q, (string) $u->id, hub_is_owner($u)))
            ->tap(fn ($q) => hub_open_scope($q, 'status', ['موافق', 'موافقة', 'معتمد', 'معتمدة']))
            ->tap(fn ($q) => \App\Support\Platform\Approvals\ApprovalLife::alive($q))
            ->orderByRaw('due IS NULL, due')->limit(40)
            ->get(['id', 'title', 'type', 'amount', 'currency', 'due', 'mod', 'record_id', 'version',
                ...array_filter(['payload_digest', 'turn_id'], fn (string $c) => \App\Support\Platform\SchemaCache::hasColumn('approvals', $c))])
            ->pipe(fn ($x) => self::seen('approvals', $x, $u))
            ->map(fn ($a) => [
                'kind' => 'approval', 'icon' => '🔏', 'label' => 'موافقة',
                'title' => $a->title, 'due' => $a->due,
                // والحسمُ من هنا بضغطة: من حُجب عنه المبلغُ يُقال له ذلك قبل أن يعتمد
                'why' => trim(($a->type ?: 'طلب اعتماد')
                    . (FieldMask::hidden('approvals', ['amount', 'currency'], $u) ? ' · المبلغ ' . FieldMask::TEXT
                        : ($a->amount ? ' · ' . number_format((float) $a->amount, 0) . ' ' . $a->currency : ''))
                    . ($a->mod ? ' · افتحه لترى ما سيتغيّر' : '')
                    . (self::anothers($a, $u) ? ' · الدورُ عند من لا يستطيع الحسمَ الآن، فافتحه لتأخذ خطوتَه' : '')),
                'url' => route('m.show', ['approvals', $a->id]),
                // الحسم بضغطة: مَن ينتظر منه قرارٌ لا يُفترض أن يتنقّل بين ثلاث شاشات —
                // إلا العمليةَ المحمية: تُنفَّذ باعتمادها، والصندوقُ لا يعرض ما ستغيّره (كما في مركز الإشعارات)،
                // وإلا خطوةَ غيره: يأخذها المالكُ من صفحتها بعد أن يرى لمن هي
                'act' => ! $a->mod && ! self::anothers($a, $u) && (hub_flag($u, 'approve') || hub_is_owner($u))
                    ? ['ok' => route('approvals.approve', $a->id), 'no' => route('approvals.reject', $a->id),
                       'seen' => $a->version, 'digest' => ($a->payload_digest ?? null) === null ? null : \App\Support\Platform\Approvals\ApprovalContent::sent($a->payload_digest)]
                    : null,
            ])->all();
    }

    /** أالدورُ في هذا الطلب المتتابع عند غير القارئ؟ */
    private static function anothers(object $a, $u): bool
    {
        return ($a->turn_id ?? null) !== null && (string) $a->turn_id !== (string) $u->id;
    }

    /** توقيعاتٌ أرسلتُها ولم تُوقَّع — انتظارٌ يخصّني أنا لا الموقِّع */
    protected static function signatures($u): array
    {
        if (! Schema::hasTable('sign_requests')) return [];

        return DB::table('sign_requests')
            ->where('created_by', $u->id)->where('status', 'بانتظار التوقيع')
            ->when(! OneCompany::combines($u), fn ($q) => $q->where(fn ($w) => $w->whereIn('company_id', hub_company_ids($u) ?? [])->when(! OneCompany::unpicked(), fn ($x) => $x->orWhereNull('company_id'))))
            ->orderBy('created_at')->limit(20)
            ->get(['id', 'title', 'signer_name', 'created_at', 'opens'])
            ->map(fn ($s) => [
                'kind' => 'sign', 'icon' => '✍️', 'label' => 'توقيع معلّق',
                'title' => $s->title, 'due' => null,
                'why' => ($s->signer_name ?: 'الموقّع')
                    . ($s->opens ? ' فتح الرابط ولم يوقّع' : ' لم يفتح الرابط بعد')
                    . ' — أُرسل ' . Carbon::parse($s->created_at)->diffForHumans(),
                'url' => route('esign.index'),
                // المرسل ينتظر منذ أيام: يُعامَل كمتأخر إن طال — لا كـ«بلا موعد»
                'bucket' => Carbon::parse($s->created_at)->lt(now()->subDays(7)) ? 0 : 3,
            ])->all();
    }

    /** سياسات إقرارها إلزاميّ ولم أُقرّ بنسختها الحالية */
    protected static function policies($u): array
    {
        if (! Schema::hasTable('policies') || ! Schema::hasTable('policy_acks')) return [];
        if (! hub_can($u, 'policies', 'v')) return [];

        // **الإقصاءُ داخل SQL قبل الحدّ** (v2.346): كان يُجلَب أربعون أقدمَ سياسةً
        // ثمّ تُقصى المُقَرّة في PHP — فلو كانت الأربعون كلُّها مُقَرّةً (والترتيبُ
        // بالأقدم) لم تصل السياسةُ الجديدةُ غيرُ المُقَرّة (الحادية والأربعون فصاعداً)
        // صندوقَ المستخدم أبداً، ولوحةُ الامتثال تعدّه مخالفاً. الآن يُطابَق الإقرارُ
        // على (policy_id, ver) داخل الاستعلام فلا يملأ المُقَرُّ النافذةَ.
        // النسخة جزءٌ من المفتاح: سياسةٌ حُدّثت تعود تنتظر إقراراً جديداً.
        return hub_scope(DB::table('policies')->whereNull('deleted_at'), 'policies', $u)
            ->where('ack_required', 1)
            ->where(fn ($w) => $w->whereNull('status')
                ->orWhereNotIn('status', ['مسودة', 'قيد الاعتماد', 'مؤرشفة', 'مؤرشف', 'ملغاة']))
            ->whereNotExists(fn ($q) => $q->from('policy_acks')
                ->whereColumn('policy_acks.policy_id', 'policies.id')
                ->whereRaw("COALESCE(policy_acks.ver, '') = COALESCE(policies.ver, '')")
                ->where('policy_acks.user_id', $u->id)
                ->whereNotNull('policy_acks.ack_at')
                ->whereNull('policy_acks.deleted_at'))
            // فاصلُ تعادلٍ على id: eff_date تاريخٌ بلا وقت، فتساوي القيم قرعةٌ بين المحرّكين
            ->orderByRaw('eff_date IS NULL, eff_date')->orderBy('id')->limit(40)
            ->get(['id', 'title', 'ver', 'cat', 'eff_date'])
            ->pipe(fn ($x) => self::seen('policies', $x, $u))
            ->map(fn ($p) => [
                'kind' => 'policy', 'icon' => '📜', 'label' => 'إقرار سياسة',
                'title' => $p->title, 'due' => $p->eff_date,
                'why' => 'إقرارها إلزاميّ' . ($p->ver ? ' — النسخة ' . $p->ver : '')
                    . ($p->cat ? ' · ' . $p->cat : ''),
                'url' => route('m.show', ['policies', $p->id]),
            ])->values()->all();
    }

    /**
     * مقالات معرفة موسومة «يجب قراءتها» ولم أُقرّ بنسختها الحالية.
     *
     * كان يقرأ `kb_reads` — جدولٌ **لا يكتب فيه أحد**: `hub_ack_do('kb')` يكتب
     * في `policy_acks`. فالنتيجة: تقول لوحةُ السياسات «١٠٠٪ مُقَرّ» ويبقى البند
     * في صندوق المستخدم **إلى الأبد بلا فعلٍ يُزيله**. القراءة الآن من السكّة
     * التي يُكتب فيها فعلاً، وبالنسخة كما في السياسات.
     */
    protected static function mustRead($u): array
    {
        if (! Schema::hasTable('kb_articles') || ! Schema::hasTable('policy_acks')) return [];
        if (! hub_can($u, 'kb', 'v')) return [];

        return hub_scope(DB::table('kb_articles')->whereNull('deleted_at'), 'kb', $u)
            ->where('must_read', 1)
            ->where(fn ($w) => $w->whereNull('status')
                ->orWhereNotIn('status', ['مسودة', 'قيد المراجعة', 'مؤرشف', 'مؤرشفة']))
            // الإقصاءُ داخل SQL قبل الحدّ كما في السياسات: ما قرأه لا يملأ النافذةَ فيُسقط ما لم يقرأه.
            // والنسخة جزءٌ من المفتاح: نصٌّ حُدّث يُقرأ من جديد
            ->whereNotExists(fn ($q) => $q->from('policy_acks')
                ->where('policy_acks.src_module', 'kb')->whereColumn('policy_acks.record_id', 'kb_articles.id')
                ->whereRaw("COALESCE(policy_acks.ver, '') = COALESCE(NULLIF(kb_articles.ver, ''), '1.0')")
                ->where('policy_acks.user_id', $u->id)->whereNotNull('policy_acks.ack_at')->whereNull('policy_acks.deleted_at'))
            ->orderByDesc('created_at')->orderBy('id')->limit(20)
            ->get(['id', 'title', 'cat', 'ver'])
            ->pipe(fn ($x) => self::seen('kb', $x, $u))
            ->map(fn ($k) => [
                'kind' => 'kb', 'icon' => '📕', 'label' => 'قراءة إلزامية',
                'title' => $k->title, 'due' => null, 'why' => $k->cat ?: 'من قاعدة المعرفة',
                'url' => route('m.show', ['kb', $k->id]),
            ])->values()->all();
    }

    /** طلبات داخلية أنا مقيّمها ولم تُحسم */
    protected static function requests($u): array
    {
        if (! Schema::hasTable('internal_requests') || ! hub_can($u, 'requests', 'v')) return [];

        return self::inOne('requests', DB::table('internal_requests')->whereNull('deleted_at'), $u)
            ->where('reviewer_id', $u->id)
            ->where(fn ($w) => $w->whereNull('decision')->orWhere('decision', ''))
            ->tap(fn ($q) => hub_open_scope($q))
            ->orderByRaw('need_by IS NULL, need_by')->limit(20)
            ->get(['id', 'title', 'req_type', 'need_by', 'est_cost', 'prio_req'])
            ->pipe(fn ($x) => self::seen('requests', $x, $u))
            ->map(fn ($r) => [
                'kind' => 'request', 'icon' => '📨', 'label' => 'طلب داخلي',
                'title' => $r->title, 'due' => $r->need_by,
                'why' => trim(($r->req_type ?: 'طلب') . ($r->prio_req ? ' · ' . $r->prio_req : '')
                    . ($r->est_cost ? ' · تقدير ' . number_format((float) $r->est_cost, 0) : '')),
                'url' => route('m.show', ['requests', $r->id]),
            ])->all();
    }

    /** طلبات إجازة تنتظر بتّي — لمن يملك تعديل وحدة الإجازات */
    protected static function leaves($u): array
    {
        if (! Schema::hasTable('leave_requests') || ! hub_can($u, 'leaves', 'e')) return [];

        $names = Schema::hasTable('employees')
            ? DB::table('employees')->whereNull('deleted_at')->pluck('name', 'id')
            : collect();

        return hub_scope(DB::table('leave_requests')->whereNull('deleted_at'), 'leaves', $u)
            // الحالات المعلّقة من سجل الوحدة: ما قبل «معتمد» و«مرفوض» و«ملغى»
            ->whereIn('status', ['مقدّم', 'مقدم', 'موافقة المدير', 'موافقة الموارد البشرية'])
            ->orderBy('date_from')->limit(20)
            ->get(['id', 'emp_id', 'type', 'date_from', 'days', 'status'])
            ->pipe(fn ($x) => self::seen('leaves', $x, $u))
            ->map(fn ($l) => [
                'kind' => 'leave', 'icon' => '🏖️', 'label' => 'طلب إجازة',
                'title' => ($names[$l->emp_id] ?? FieldMask::text('leaves', 'empId', 'موظف', $u)) . ' — ' . ($l->type ?: 'إجازة'),
                // موعد البتّ هو بدء الإجازة: قرارٌ بعده لا معنى له
                'due' => $l->date_from,
                'why' => $l->days ? $l->days . ' يوم' . ($l->date_from ? ' من ' . substr((string) $l->date_from, 0, 10) : '') : 'بانتظار البتّ',
                'url' => route('m.show', ['leaves', $l->id]),
            ])->all();
    }

    /** مهامي المفتوحة — المستحقة وما تأخر منها */
    protected static function tasks($u): array
    {
        if (! Schema::hasTable('tasks') || ! hub_can($u, 'tasks', 'v')) return [];

        return self::inOne('tasks', hub_open_scope(DB::table('tasks')->whereNull('deleted_at')->where('assignee_id', $u->id)), $u)
            ->orderByRaw('due IS NULL, due')->limit(30)
            ->get(['id', 'title', 'due', 'priority', 'progress', 'status'])
            ->pipe(fn ($x) => self::seen('tasks', $x, $u))
            ->map(fn ($t) => [
                'kind' => 'task', 'icon' => '✅', 'label' => 'مهمة',
                'title' => $t->title, 'due' => $t->due,
                'why' => trim(($t->status ?: '') . ($t->priority ? ' · ' . $t->priority : '')
                    . ($t->progress !== null ? ' · ' . (int) $t->progress . '٪' : '')),
                'url' => route('m.show', ['tasks', $t->id]),
            ])->all();
    }

    /** قرارات أنفّذها ولم تُنجز */
    protected static function decisions($u): array
    {
        if (! Schema::hasTable('decisions') || ! hub_can($u, 'decisions', 'v')) return [];

        return hub_scope(DB::table('decisions')->whereNull('deleted_at'), 'decisions', $u)
            ->where('exec_id', $u->id)
            ->whereIn('status', ['لم يبدأ', 'قيد التنفيذ', 'متعثر'])
            ->orderByRaw('due IS NULL, due')->limit(20)
            ->get(['id', 'title', 'due', 'status'])
            ->pipe(fn ($x) => self::seen('decisions', $x, $u))
            ->map(fn ($d) => [
                'kind' => 'decision', 'icon' => '🧭', 'label' => 'قرار أنفّذه',
                'title' => $d->title, 'due' => $d->due, 'why' => (string) $d->status,
                'url' => route('m.show', ['decisions', $d->id]),
            ])->all();
    }

    /** تذاكري المفتوحة */
    protected static function tickets($u): array
    {
        if (! Schema::hasTable('tickets') || ! hub_can($u, 'tickets', 'v')) return [];

        return hub_scope(hub_open_scope(DB::table('tickets')->whereNull('deleted_at')->where('assignee_id', $u->id)), 'tickets', $u)
            // الأقدمُ أوّلاً: هو المتأخّر، والأحدثُ أوّلاً كان يُسقطه حين تزيد على السقف
            ->orderBy('created_at')->orderBy('id')->limit(20)
            ->get(['id', 'subject', 'customer', 'priority', 'status', 'created_at'])
            ->pipe(fn ($x) => self::seen('tickets', $x, $u))
            ->map(fn ($t) => [
                'kind' => 'ticket', 'icon' => '🎫', 'label' => 'تذكرة',
                // لا استحقاق للتذكرة — لكن «عاجلة منذ أسبوع» ليست «بلا موعد»
                'title' => $t->subject, 'due' => null,
                'bucket' => Carbon::parse($t->created_at)->lt(now()->subDays(3)) ? 0 : 3,
                'why' => trim(($t->customer ?: '') . ($t->priority ? ' · ' . $t->priority : '')
                    . ' · فُتحت ' . Carbon::parse($t->created_at)->diffForHumans()),
                'url' => route('m.show', ['tickets', $t->id]),
            ])->all();
    }

    /** إقرارات تنتظرني: محضرٌ لم أعتمده، عهدةٌ لم أستلمها، قرارٌ لم أُقرّ به */
    protected static function acks($u): array
    {
        $ids = OneCompany::combines($u) ? null : hub_company_ids($u);

        return collect(\App\Support\Collaboration\Acks::pending($u))
            ->filter(fn ($a) => $ids === null || ($ids !== [] && in_array(RecordCompany::of($a['module'], (string) $a['id']), [null, ...$ids], true)))->map(fn ($a) => [
            'kind' => 'ack', 'icon' => '🖊️', 'label' => $a['label'],
            'title' => $a['title'], 'due' => null, 'why' => $a['why'],
            'url' => route('m.show', [$a['module'], $a['id']]),
            // إقرارٌ معلّق ليس «لاحقاً»: قيمته في وقته، وبعده يصير جدلاً
            'bucket' => 1,
        ])->all();
    }

    /** اجتماعاتي القادمة — التزامُ وقتٍ لا يقلّ عن التزام عمل */
    protected static function meetings($u): array
    {
        if (! Schema::hasTable('meetings') || ! hub_can($u, 'meetings', 'v')) return [];

        return hub_scope(DB::table('meetings')->whereNull('deleted_at'), 'meetings', $u)
            ->where('parts', 'LIKE', '%"' . $u->id . '"%')
            ->where('dt', '>=', now()->startOfDay())
            ->orderBy('dt')->limit(12)
            ->get(['id', 'title', 'dt', 'link'])
            ->pipe(fn ($x) => self::seen('meetings', $x, $u))
            ->map(fn ($m) => [
                'kind' => 'meeting', 'icon' => '📅', 'label' => 'اجتماع',
                'title' => $m->title, 'due' => $m->dt,
                'why' => ($m->dt ? Carbon::parse($m->dt)->translatedFormat('l j F · H:i') : '')
                    . ($m->link ? ' · عن بُعد' : ''),
                'url' => route('m.show', ['meetings', $m->id]),
            ])->all();
    }

    /** التزامات تعاقدية أنا مالكها ولم تُنجز */
    protected static function obligations($u): array
    {
        if (! Schema::hasTable('contract_obligations') || ! hub_can($u, 'obligations', 'v')) return [];

        return [...self::judged('obligations', $u), ...hub_scope(hub_open_scope(DutyBook::unjudged(DB::table('contract_obligations')->whereNull('deleted_at'), 'obligations', $u)
                ->where('owner_id', $u->id)), 'obligations', $u)
            ->orderByRaw('due IS NULL, due')->limit(20)
            ->get(['id', 'title', 'due', 'amount', 'currency', 'status'])
            ->pipe(fn ($x) => self::seen('obligations', $x, $u))
            ->map(fn ($o) => [
                'kind' => 'obligation', 'icon' => '📑', 'label' => 'التزام تعاقدي',
                'title' => $o->title, 'due' => $o->due,
                'why' => trim(($o->status ?: 'قائم')
                    . ($o->amount && ! FieldMask::hidden('obligations', 'currency', $u) ? ' · ' . number_format((float) $o->amount, 0) . ' ' . $o->currency : '')),
                'url' => route('m.show', ['obligations', $o->id]),
            ])->all()];
    }

    /** ما أنا صاحبُه في شركةٍ تُحسب حالتُها من الدليل: بحكمه وموعده المحسوب، وما ثبت بدليله لا يُطلب */
    private static function judged(string $module, $u): array
    {
        $duty = $module === 'compliance';
        $out = [];
        $mine = DutyBook::everywhere($module, $u, (string) $u->id);
        // من حُجب عنه الموعدُ لا يصله الحكم، وما أثبته لا يُطلب منه ثانيةً لذلك
        $done = in_array(DutyJudge::WITHHELD, array_column($mine, 'state'), true) ? DutyBook::settled($module, $u, (string) $u->id) : [];
        foreach ($mine as $d) {
            if (in_array($d['state'], [DutyJudge::OK, DutyJudge::CLOSED], true) || in_array($d['id'], $done, true) || ($duty && ($d['days'] === null || $d['days'] > 60))) continue;
            $out[] = ['kind' => $duty ? 'compliance' : 'obligation', 'icon' => $duty ? '⚖️' : '📑', 'label' => $duty ? 'التزام نظامي' : 'التزام تعاقدي', 'title' => $d['title'], 'due' => $d['deadline'],
                'why' => DutyJudge::STATES[$d['state']] . ': ' . $d['why'], 'url' => route('m.show', [$module, $d['id']])];
        }

        return array_slice($out, 0, 20);
    }

    /** بنود امتثال أنا مالكها ويقترب استحقاقها */
    protected static function compliance($u): array
    {
        if (! Schema::hasTable('compliance_items') || ! hub_can($u, 'compliance', 'v')) return [];

        return [...self::judged('compliance', $u), ...hub_scope(hub_open_scope(DutyBook::unjudged(DB::table('compliance_items')->whereNull('deleted_at'), 'compliance', $u)
                ->where('owner_id', $u->id)->whereNotNull('due')), 'compliance', $u)
            ->where('due', '<=', now()->addDays(60)->toDateString())
            ->orderBy('due')->limit(20)
            ->get(['id', 'title', 'due', 'kind', 'authority', 'status'])
            ->pipe(fn ($x) => self::seen('compliance', $x, $u))
            ->map(fn ($c) => [
                'kind' => 'compliance', 'icon' => '⚖️', 'label' => 'التزام نظامي',
                'title' => $c->title, 'due' => $c->due,
                'why' => trim(($c->kind ?: '') . ($c->authority ? ' · ' . $c->authority : '')),
                'url' => route('m.show', ['compliance', $c->id]),
            ])->all()];
    }

    /** خطةٌ أنا صاحبُها حان موعدُ مراجعتها أو يحين خلال أسبوع */
    protected static function plans($u): array
    {
        return collect(PlanPage::toReview($u, today()->addDays(7)->toDateString()))->map(fn ($x) => [
            'kind' => 'plan', 'icon' => '🧭', 'label' => 'مراجعة خطة', 'title' => $x['name'], 'due' => $x['on'],
            'why' => 'سجّل أين نحن منها', 'url' => route('strategy.show', $x['id']) . '#review',
        ])->all();
    }

    /* ────────── داخلي ────────── */

    /** توحيد الشكل: الحاوية والأيام المتبقية من الاستحقاق */
    protected static function stamp(array $i): array
    {
        $due = $i['due'] ?? null;
        $days = null;
        $bucket = $i['bucket'] ?? 4;

        if ($due) {
            $d = Carbon::parse(substr((string) $due, 0, 10))->startOfDay();
            $days = (int) now()->startOfDay()->diffInDays($d, false);
            $bucket = $days < 0 ? 0 : ($days === 0 ? 1 : ($days <= 7 ? 2 : 3));
        }

        return array_merge(['act' => null, 'why' => ''], $i,
            ['bucket' => $bucket, 'days' => $days, 'due' => $due]);
    }
}
