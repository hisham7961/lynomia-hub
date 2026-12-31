<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\MobileContext;
use App\Models\HubNotification;
use App\Support\Access\CompanyAuthority;
use App\Support\Access\CompanyGrants;
use App\Support\Platform\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * **سياقُ الجوال + الإقلاعُ + المخطّط** — Mobile Readiness · الطور C · §109
 * (C.1 السياق · C.2 الإقلاع · C.4 المخطّط).
 *
 * سطحٌ **مقروءٌ فقط** خلف `mobile.session` (+`mobile.context`): يجيب على «مَن
 * أنا، وما نطاقي، وما شكلُ البيانات؟» عند إقلاع التطبيق البارد. يُعيد استعمالَ
 * سكك المنصّة لا يفرّعها — `hub_scope` (محرّكُ العزل)، `hub_company_ids`/
 * `hub_client_ids` (مجموعتا التنطيق)، `hub_nav` (التنقّلُ المُنطَّق)، `hub_can`/
 * `hub_visible_fields`/`hub_field_mode` (قناعُ الحقول)، `hub_sync_class` (تصنيفُ
 * المزامنة · SF-5)، و`HubNotification` لعدّ غير المقروء.
 *
 * **لا IDOR ولا تسريبُ تنطيق:** كلُّ قائمةٍ تمرّ بـ`hub_scope` — للمقيَّد تُقصّ على
 * مجموعته المسموحة بالضبط (`whereIn`)، ولغير المقيَّد تُعيد ما في نطاقه فقط — فبرهانُ
 * «لا يُرى ما لا يُسمح» بنيويّ لا ادّعائيّ. الهويّةُ من الجلسة وحدَها (`auth()->user()`
 * الذي أرسته `MobileSessionAuth`) — **لا يُوثَق بأيّ هويّةٍ/دورٍ/شركةٍ يرسلها العميل**.
 *
 * **لا تسريبَ بنيةٍ فيزيائية (INVENTORY §7c):** مخطّطُ الجوال — بخلاف
 * `/api/v1/modules` (الذي يبقى كما هو للتوافق) — **يُسقط اسمَ الجدول الفيزيائيّ**
 * (`table`) وعمودَ الحقل (`col`)، ويكتفي بالمفاتيح المنطقيّة، ويضيف تحقّقاً مشتقّاً
 * (`required`/`options`/`readonly`) وتصنيفَ المزامنة وبصمةَ نسخةٍ (ETag/304).
 *
 * كلُّ ردٍّ بغلاف `Api::*` (`data` + `request_id`)، وإصدارُ العقد (`X-API-Version`)
 * تضعه `MobileSessionAuth`. لا أسرارَ ولا مجموعاتٍ ضخمة (سقفٌ + `has_more`).
 */
class MobileContextController extends Controller
{
    /** سقفُ عناصرِ قائمة السياق في C.1 — بوّابةٌ ضدّ المجموعات الضخمة (مالكٌ برؤيةٍ شاملة) */
    private const CONTEXT_CAP = 200;

    /** معاينةٌ أصغر داخل الإقلاع (C.2) كي يبقى مضغوطاً — التفصيلُ الكامل في GET context */
    private const BOOTSTRAP_PREVIEW = 25;

    // ══════════════════════════ C.1 · GET context ══════════════════════════

    /**
     * **C.1 · GET context** — شركاتُ المستخدم وعملاؤه المسموحون + السياقُ النشط.
     *
     * المصدرُ `hub_company_ids()`/`hub_client_ids()` (هويّةُ المستخدم وحدَها)
     * محلولاً عبر `hub_scope` إلى `{id,name}` مرتّبةً حتميّاً — فما لا يراه لا
     * يُذكَر (لا IDOR). `active` = التضييقُ النشطُ من ترويسات SF-4 (أو null).
     */
    public function context(Request $r): JsonResponse
    {
        $u = auth()->user();

        return $this->ok([
            'user'      => ['id' => $u->id, 'is_owner' => hub_is_owner($u)],
            'companies' => $this->contextDimension('companies', MobileContext::company($r), self::CONTEXT_CAP),
            'clients'   => $this->contextDimension('clients',   MobileContext::client($r),  self::CONTEXT_CAP),
            // من لا شركةَ له الآن: القوائمُ كلُّها فارغة، وهذه جملةُ السبب ومتى تُفتح
            'company_notice' => hub_company_ids($u) === [] ? CompanyGrants::none($u) : null,
        ]);
    }

    // ══════════════════════════ C.2 · GET bootstrap ══════════════════════════

    /**
     * **C.2 · GET bootstrap** (ETag/304) — لقطةٌ مضغوطةٌ لإقلاع التطبيق البارد.
     *
     * تجمع: المستخدمَ (id/name/email/role/is_owner)، خياراتِ السياق (معاينةٌ +
     * عدد)، أعلامَ قدرةٍ آمنةً (own-identity)، الوقتَ/المنطقة، الإصدارات (التطبيق/
     * عقد الجوال/المخطّط)، عدَّ غير المقروء، والتنقّلَ المُنطَّق (`hub_nav`). **لا
     * مجموعاتٍ ضخمة ولا أسرار.**
     *
     * البصمةُ تُحوسَب على **الحمولة الثابتة وحدَها** — `server_time` المتقلّب يُحقَن
     * في جسم ٢٠٠ لا في البصمة، وإلّا لَما طابقت `If-None-Match` أبداً فبطل 304.
     * عدُّ غير المقروء والسياقُ والتنقّلُ **داخل** البصمة عمداً: تغيّرُها تغيّرٌ
     * حقيقيٌّ في اللقطة يستحقّ ٢٠٠ جديدة؛ ثباتُها ⇒ 304 فارغة.
     */
    public function bootstrap(Request $r): JsonResponse
    {
        $u  = auth()->user();
        $sv = self::schemaVersion();

        $stable = [
            'user' => [
                'id'       => $u->id,
                'name'     => $u->name,
                'email'    => $u->email,
                'role'     => $u->role?->name,
                'is_owner' => hub_is_owner($u),
                // نمطُ الحساب من المصنِّف الصلب `users.account_type` (SF-1) — به يختار
                // التطبيقُ غلافَه (داخليّ/عميل) **عرضاً**: الحرسُ خادميٌّ (mobile.portal)
                'account_type' => hub_is_client($u) ? 'client' : 'internal',
            ],
            // عضويّاتُ حساب العميل الفعّالة (منظماتُه وأدوارُه فيها) — للعرض والتنقّل؛
            // الداخليُّ قائمةٌ فارغة. المصدرُ `client_memberships` النشِطة حصراً.
            'memberships' => $this->clientMemberships($u),
            'context' => [
                'companies' => $this->contextDimension('companies', MobileContext::company($r), self::BOOTSTRAP_PREVIEW),
                'clients'   => $this->contextDimension('clients',   MobileContext::client($r),  self::BOOTSTRAP_PREVIEW),
            ],
            // أعلامُ قدرةٍ آمنة — كلُّها **هويّةُ المُنادي نفسِه** لا أسرار: تقود إظهارَ
            // تبويباتِ التطبيق (اعتماداتٌ/مراقبةٌ/أسرار) دون أن تُخوّل شيئاً (الخادمُ
            // يعيد فحصَ الصلاحية في كل نقطةٍ لاحقة — العميلُ غيرُ موثوق).
            'feature_flags' => $this->featureFlags($u),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'versions' => [
                'app'        => (string) config('hub.version', ''),
                'mobile_api' => (string) config('hub.mobile.api_version', Api::VERSION),
                'schema'     => $sv,
            ],
            'unread_notifications' => (int) HubNotification::where('user_id', $u->id)->where('read', false)->count(),
            // حسابُ العميل: لا `hub_nav` ولا شجرةَ IA الداخلية أصلاً (نظيرُ قشرة
            // `layouts.portal` الويبية — لا شريطَ إدارةٍ يُسلسَل ثم «يُخفى») — بل
            // شجرةُ بوّابته الستُّ وجهاتٍ من الخادم (server-driven · §18).
            'nav'                  => hub_is_client($u) ? [] : hub_nav($u),
            'ia'                   => hub_is_client($u)
                ? self::clientIa()
                : \App\Support\Platform\InformationArchitecture::make()->navigationPayload($u),
            'schema_version'       => $sv,
        ];

        $etag = Api::etag($stable);
        $rid  = Api::requestId();

        if (Api::etagMatches($r, $etag)) {
            return response()->json(null, 304, [
                'ETag' => $etag, 'X-Request-Id' => (string) $rid, 'X-API-Version' => Api::VERSION,
            ]);
        }

        return response()->json([
            'data'       => $stable + ['server_time' => now()->toIso8601String()],
            'request_id' => $rid,
        ], 200, ['ETag' => $etag, 'X-Request-Id' => (string) $rid, 'X-API-Version' => Api::VERSION]);
    }

    // ══════════════════════════ C.4 · GET schema · schema/modules ══════════════════════════

    /**
     * **C.4 · GET schema** (ETag/304) — الوثيقةُ الكاملة: نسخةُ المخطّط + عقدُ
     * الجوال + الوحداتُ المُنطَّقة بحقولها. بصمةٌ لكلِّ مستخدم (على ما يراه فعلاً).
     */
    public function schema(Request $r): JsonResponse
    {
        return Api::etagJson($r, [
            'schema_version'     => self::schemaVersion(),
            'mobile_api_version' => (string) config('hub.mobile.api_version', Api::VERSION),
            'modules'            => $this->buildSchemaModules(auth()->user()),
        ]);
    }

    /**
     * **C.4 · GET schema/modules** (ETag/304) — نظيرُ `/api/v1/modules` الأسلم:
     * الوحداتُ وحقولُها المرئيّة، **دون** اسمِ الجدول/العمود الفيزيائيّ، مع تحقّقٍ
     * مشتقٍّ وتصنيفِ مزامنة. نسخةُ المخطّط ملاصقةٌ للقائمة.
     */
    public function schemaModules(Request $r): JsonResponse
    {
        return Api::etagJson($r, [
            'schema_version' => self::schemaVersion(),
            'modules'        => $this->buildSchemaModules(auth()->user()),
        ]);
    }

    // ══════════════════════════ الطور 9 · GET navigation ══════════════════════════

    /**
     * **الطور 9 · GET navigation** (ETag/304) — تنقّلُ IA المُنطَّق: **نفسُ معماريةِ
     * الويب** (سطوحٌ ومجالاتٌ وأقسامٌ ووجهات) لا `mobile_nav.php` ثانٍ. مع أعلامِ
     * القدرة (كالإقلاع) ونسخةِ المخطّط. مُرشَّحٌ سلفاً بالصلاحية — لا يُسلسَل ما لا يراه
     * المستخدمُ (لا تسريبَ اسمِ وحدةٍ/مركزٍ محجوب). بصمةٌ لكلِّ مستخدمٍ على ما يراه.
     */
    public function navigation(Request $r): JsonResponse
    {
        $u = auth()->user();

        return Api::etagJson($r, [
            'schema_version' => self::schemaVersion(),
            'feature_flags'  => $this->featureFlags($u),
            // العميلُ يتلقّى شجرةَ بوّابته — لا شجرةَ الإدارة الداخلية (نظيرُ الويب)
            'ia'             => hub_is_client($u)
                ? self::clientIa()
                : \App\Support\Platform\InformationArchitecture::make()->navigationPayload($u),
        ]);
    }

    // ══════════════════════════ مساعِداتٌ داخلية ══════════════════════════

    /** غلافُ نجاحٍ موحَّد: `data` + `request_id` (نمطُ ردود `/api` · X-API-Version من الوسيط) */
    private function ok(array $data): JsonResponse
    {
        return response()->json(['data' => $data, 'request_id' => Api::requestId()], 200);
    }

    /**
     * أعلامُ القدرةِ الآمنة (هويّةُ المُنادي نفسِه — لا أسرار): تقود إظهارَ تبويباتِ
     * التطبيق دون أن تُخوّل شيئاً (الخادمُ يعيد الفحصَ في كلِّ نقطة). موضعٌ واحدٌ
     * يستعمله الإقلاعُ والتنقّل.
     */
    private function featureFlags($u): array
    {
        return [
            'can_approve'        => hub_approver($u) || CompanyAuthority::approver($u),
            'can_monitor'        => hub_monitor($u),
            'can_secrets'        => hub_secrets($u),
            'mfa_enrolled'       => (bool) $u->totp_enabled,
            'restricted_company' => hub_company_ids($u) !== null,
            'restricted_client'  => hub_client_ids($u) !== null,
            // لا يجمع بين شركتين: يُرسل التطبيقُ X-Lynomia-Company في كلِّ طلب، وإلا رُدّ `COMPANY_REQUIRED`
            'one_company'        => ! \App\Support\Access\OneCompany::combines($u),
            // نمطُ الحساب — علمُ عرضٍ (الغلافُ العميليّ)؛ الحرسُ في mobile.portal خادميّاً
            'is_client'          => hub_is_client($u),
            // «اسأل Hub» متاحٌ الآن لهذا المستخدم (الصلاحيّةُ والبوّابةُ معاً) — علمُ عرض، والحرسُ في المسار
            'can_ask'            => ! hub_is_client($u) && \App\Support\Ai\Ask\AskPolicy::ready($u),
            // «ماذا ينتظرني؟» يُجاب من السجلّات ولو كان الذكاءُ مطفأً (`WithoutAModel`)
            'can_ask_waiting'    => ! hub_is_client($u) && \App\Support\Ai\Ask\AskPolicy::canAsk($u),
            // (إضافيّ · طلب الجوال #8) توافرُ القدرتين العابرتين من سجلِّ القدرات (`hub_capability`)
            // — علمُ عرضٍ كي لا يكتشف التطبيقُ الإطفاءَ من ٤٠٤؛ النقاطُ تعيد الفحص. الحضورُ
            // داخليٌّ (`GET presence` يطوي العميلَ ٤٠٤) فعلمُه للعميل false؛ والكتابةُ تتبع
            // القدرةَ وحدَها (نبضةُ DM متاحةٌ لمن يبلغ المحادثة).
            'collab_typing'      => hub_capability('collab.typing'),
            'collab_presence'    => ! hub_is_client($u) && hub_capability('collab.presence'),
        ];
    }

    /**
     * عضويّاتُ حساب العميل الفعّالة — `{client_id, client_name, role}` مرتّبةً
     * حتميّاً. للداخليّ قائمةٌ فارغة (عضويّاتُ العملاء لحسابات العملاء).
     */
    private function clientMemberships($u): array
    {
        if (! hub_is_client($u)) {
            return [];
        }

        return \App\Models\ClientMembership::query()->active()
            ->where('user_id', $u->id)
            ->with('client:id,name')
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->map(fn ($m) => [
                'client_id' => (string) $m->client_id,
                'client_name' => (string) ($m->client->name ?? ''),
                'role' => (string) $m->role,
            ])->values()->all();
    }

    /**
     * شجرةُ بوّابة العميل (server-driven · §18) — الوجهاتُ الستُّ نفسُها التي تخدمها
     * القشرةُ الويبية `layouts.portal`، بنوع `portal` ومفتاحِ وجهةٍ يقرؤه التطبيق.
     * ثابتةٌ للجميع (التنطيقُ الأدقُّ — أيُّ صفوفٍ — في قرّاء البوّابة أنفسِهم).
     */
    public static function clientIa(): array
    {
        $dest = fn (string $key, string $label) => [
            'label' => $label,
            'type' => 'portal',
            'importance' => 'primary',
            'mobile' => 'suitable',
            'portal' => $key,
        ];

        return [
            'surfaces' => [],
            'domains' => [[
                'key' => 'portal',
                'label' => 'مساحتك',
                'icon' => '🤝',
                'plane' => 'client',
                'sections' => [[
                    'key' => 'portal',
                    'label' => 'بوّابة العميل',
                    'destinations' => [
                        $dest('home', 'الرئيسية'),
                        $dest('engagements', 'الارتباطات'),
                        $dest('projects', 'المشاريع'),
                        $dest('documents', 'الوثائق المشتركة'),
                        $dest('invoices', 'الفواتير'),
                        $dest('conversations', 'المحادثات'),
                    ],
                ]],
            ]],
        ];
    }

    /**
     * بُعدٌ من أبعاد السياق (companies|clients): يحلّ المجموعةَ المسموحة إلى
     * `{id,name}` **عبر `hub_scope`** — محرّكُ العزل نفسُه، فالقصُّ على المسموح
     * (للمقيَّد) أو النطاقِ الكامل (لغير المقيَّد) بنيويٌّ لا ادّعائيّ (لا IDOR).
     * مرتَّبٌ حتميّاً (اسمُ العرض ثم id · C13)، ومسقوفٌ بـ`$cap` مع `has_more`.
     */
    private function contextDimension(string $module, ?string $active, int $cap): array
    {
        // Permissions 360 · 15.3 — العميلُ لا يرى قائمةَ الشركاتِ الداخليّة: تنطيقُ الشركةِ
        // لا يقيّد حسابَ العميل (لا `hub_company_ids` له)، فبعثُ البُعدِ خامّاً يسرّب كلَّ الشركات.
        // بُعدُ «clients» يبقى (سجلّاتُه الخاصّة)، أمّا «companies» فبُعدٌ فارغٌ لحساب العميل.
        if ($module === 'companies' && hub_is_client(auth()->user())) {
            return ['restricted' => true, 'active' => null, 'count' => 0, 'has_more' => false, 'items' => []];
        }

        $def   = hub_mod($module);
        $class = '\\App\\Models\\' . ($def['model'] ?? '');
        $ids   = $module === 'companies' ? hub_company_ids() : hub_client_ids();
        $col   = $this->displayCol($def, $class);

        // hub_scope: للمقيَّد whereIn(المسموح) بالضبط، ولغير المقيَّد كلُّ ما في نطاقه — لا IDOR
        $q     = hub_scope($class::query(), $module);
        $total = (clone $q)->count();
        $rows  = $q->orderBy($col)->orderBy('id')->limit($cap)->get(['id', $col]);

        return [
            'restricted' => $ids !== null,
            'active'     => $active,   // التضييقُ النشطُ من ترويسة SF-4 (محقَّقٌ ⊆ المسموح) أو null
            'count'      => (int) $total,
            'has_more'   => $total > $rows->count(),
            'items'      => $rows->map(fn ($x) => [
                'id'   => (string) $x->id,
                'name' => (string) ($x->{$col} ?? ''),
            ])->values()->all(),
        ];
    }

    /** عمودُ اسمِ العرض للوحدة: من تعريفها (`display`→`col`)، فثابتِ الموديل، فـ`id` */
    private function displayCol(?array $def, string $class): string
    {
        $displayKey = $def['display'] ?? null;
        foreach (($def['fields'] ?? []) as $f) {
            if (($f['key'] ?? null) === $displayKey && ! empty($f['col'])) return (string) $f['col'];
        }
        if (defined("$class::DISPLAY")) return (string) constant("$class::DISPLAY");

        return 'id';
    }

    /**
     * الوحداتُ التي يراها المستخدمُ (‏`hub_can(...,'v')` — نظيرُ `V1Controller::modules`
     * دون فحصِ `tokenAllows`: لا مفتاحَ API في الجوال، فالصلاحيةُ الكاملةُ للمستخدم
     * تحت `hub_can` وحدَه). لكلٍّ: المفتاحُ/التسمية، تصنيفُ المزامنة، مصفوفةُ
     * القدرة (v/a/e/d)، والحقولُ **المرئيّة** (`hub_visible_fields` يُسقط `hide`)
     * مع تحقّقٍ مشتقٍّ — **بلا `table`/`col`** (تسريبُ V1Controller.php:33 لا يُكرَّر).
     */
    private function buildSchemaModules($user): array
    {
        $out = [];
        // حسابُ العميل: المخطّطُ مقصوصٌ بنيوياً على وحدات سطحه (نظيرُ سياج
        // mobile.portal) — دورٌ مُساءُ الضبط يمنح `servers:v` لا يُسرّب حتى
        // **شكلَ** الوحدة الداخلية (تسمياتٍ وحقولاً) في المخطّط.
        $isClient = hub_is_client($user);
        $reads = hub_flag($user, 'audit') ? \App\Support\Access\RecordReads::modules() : [];
        foreach (hub_modules() as $key => $def) {
            if ($isClient && ! \App\Http\Middleware\MobilePortalGuard::clientModuleAllowed($key)) continue;
            if (! hub_can($user, $key, 'v') || ! \App\Support\Platform\Modules\ModuleGate::isOn($user, $key)) continue;

            $fields = [];
            foreach (hub_visible_fields($user, $key, $def) as $f) {
                $fields[] = [
                    'key'      => $f['key'],
                    'label'    => $f['label'] ?? $f['key'],
                    'type'     => $f['type'] ?? 'text',
                    'required' => (bool) ($f['required'] ?? false),   // تحقّقٌ مشتقّ
                    'ref'      => $f['ref'] ?? null,                  // الوحدةُ المرجعُ (مفتاحٌ منطقيّ لا جدول)
                    'multi'    => (bool) ($f['multi'] ?? false),
                    'options'  => $f['options'] ?? null,             // خياراتُ sel — تحقّقٌ مشتقّ
                    'hint'     => ($ordered = \App\Support\Platform\Approvals\ApprovalChain::asks($key, $f)) ? \App\Support\Platform\Approvals\ApprovalChain::HINT
                        : ((isset($f['hint']) && $f['hint'] !== '') ? $f['hint'] : null),
                    'ordered'  => $ordered,                           // متعدّدٌ يُكتب بترتيبه، فيُختار بترتيب
                    // locked (كلُّ الأدوار) ∪ field_rules[ro] لدور المستخدم — قراءةٌ فقط
                    'readonly' => hub_field_mode($user, $key, (string) $f['key']) === 'ro',
                ];
            }

            $out[] = [
                'key'        => $key,
                'label'      => $def['label'] ?? $key,
                'sync_class' => hub_sync_class($key),   // SF-5 — يقود سلوكَ المزامنة (الطور G)
                'can'        => [
                    'v' => hub_can($user, $key, 'v'),
                    'a' => hub_can($user, $key, 'a'),
                    'e' => hub_can($user, $key, 'e'),
                    'd' => hub_can($user, $key, 'd'),
                ],
                'reads'  => isset($reads[$key]),        // تُعرض «من قرأ السجل» لهذا المستخدم على سجلّات الوحدة
                'fields' => $fields,
                // أفعالٌ له في شركاتٍ بعينها فوق `can`، ولا يُرسل المفتاحُ لمن لا منحةَ له. والحكمُ على السجلّ من `actions` وبابِ الكتابة
                ...(($in = CompanyAuthority::onlyIn($user, $key)) === [] ? [] : ['can_in' => $in]),
            ];
        }

        return $out;
    }

    /**
     * **نسخةُ المخطّط** (SF · C.4) — بصمةٌ قصيرةٌ حتميّةٌ على **شكل العقد العامّ**
     * (لا مُنطَّقةٌ بمستخدم): مفاتيحُ الوحدات + تسمياتُها + تصنيفُ مزامنتها + شكلُ
     * كلِّ حقلٍ (key/type/required/ref/multi/options/locked) + إصدارُ عقد الجوال.
     * تتغيّر متى تغيّر السجلُّ أو التصنيفُ أو العقد — فيعرف التطبيقُ أن يعيد الجلب.
     *
     * **الفصلُ عن ETag مقصود:** هذه نسخةُ العقد العامّة (واحدةٌ للجميع)، أما البصمةُ
     * (ETag) فمُنطَّقةٌ لكلِّ مستخدمٍ على ما يراه فعلاً — فتغيّرُ صلاحيةِ حقلٍ لدور
     * ما يبدّل بصمتَه (٢٠٠) دون أن يمسّ نسخةَ العقد العامّة. تُحوسَب مرّةً وتُخبَّأ.
     *
     * **`public static` (الطور G · G.1):** مصدرٌ واحدٌ لنسخةِ العقد — يعيد استعمالها
     * محرّكُ المزامنة كـ`sync_version` في كلِّ ردّ (`MobileSyncController`)، فيحمل
     * العميلُ مفهومَ نسخةٍ واحداً عبر الإقلاعِ والمخطّطِ والمزامنة (لا نظامَ نسخٍ ثانٍ).
     */
    public static function schemaVersion(): string
    {
        static $v = null;
        if ($v !== null) return $v;

        $desc = ['api' => (string) config('hub.mobile.api_version', Api::VERSION), 'modules' => []];
        foreach (hub_modules() as $key => $def) {
            $fields = [];
            foreach (($def['fields'] ?? []) as $f) {
                $fields[] = [
                    'key'      => $f['key'] ?? null,
                    'type'     => $f['type'] ?? null,
                    'required' => (bool) ($f['required'] ?? false),
                    'ref'      => $f['ref'] ?? null,
                    'multi'    => (bool) ($f['multi'] ?? false),
                    'options'  => $f['options'] ?? null,
                    'locked'   => (bool) ($f['locked'] ?? false),
                ];
            }
            $desc['modules'][$key] = [
                'label'  => $def['label'] ?? null,
                'sync'   => hub_sync_class($key),
                'fields' => $fields,
            ];
        }
        ksort($desc['modules']);   // حتميّةٌ لا تتبع ترتيبَ الملف

        return $v = substr(hash('sha256', (string) json_encode($desc, JSON_UNESCAPED_UNICODE)), 0, 12);
    }
}
