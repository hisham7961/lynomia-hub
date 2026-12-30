# 04 — الهويّة والمنصّة: جردُ المشروعين

المصدر `/tmp/w/premier-src` (لقطة `bcbd06372`) · الوجهة `lynomia-hub` v2.635.0. قراءةُ كودٍ فقط: لم يُشغَّل اختبارٌ ولا أمرٌ في أيٍّ منهما.
الاختصارات: `P:` = `backend/app/` في Premier، و`H:` = `app/` في Hub، و`helpers:N` = `app/Support/helpers.php` سطر N. المصفوفة: `matrix/04.tsv` (‏`D-###`).

## 0. الخلاصة

1. **الهويّةُ والجلساتُ والقائمةُ والتدقيقُ والإعداداتُ تبقى من Hub.** لا يُنقل Sanctum ولا Inertia ولا Horizon.
2. **ثلاثةُ أشياء في Premier أقوى وتُنقل:** ربطُ الموافقة ببصمة المحتوى مع شخصٍ ثانٍ وانتهاءٍ واستعمالٍ واحد؛ منحُ الشركات المؤرَّخ والصلاحيّةُ لكلّ شركة؛ إعادةُ فحص الصلاحيّة أثناء العمل الطويل.
3. **أخطرُ فرق:** قائمةُ شركاتٍ فارغة تعني في Hub «يرى الكلّ» (`helpers:122`) وفي Premier «لا يرى شيئاً» (`P:Domain/Access/CompanyContext.php:384`). أيُّ كودٍ منقولٍ يفترض الإغلاق سينفتح داخل Hub. هذا يُحسم قبل نقل أيّ بياناتٍ ماليّة أو قانونيّة.
4. **الكيانُ القانونيّ غيرُ موجودٍ في Hub.** يُضاف جدولاً مستقلّاً مرتبطاً بـ`companies`.
5. **لا عاملَ طوابير في Hub.** جدولُ `jobs` موجود (`database/migrations/2026_01_00_000000_create_framework_tables.php`) لكن `.env.example:24` يضبط `sync` ولا صنفَ `ShouldQueue` واحد في `app/`. وهذا مقصود: `docs/ARCHITECTURE.md:48` يفترض استضافةً بلا عمليّةٍ دائمة. مزامنةُ Premier وتصديرُه الطويل بلا بيتٍ حتى يُقرَّر العامل.

## 1. كيف يُحدَّد سياقُ الشركة ويُعزل

### 1.1 Hub خطوةً خطوة
1. **الدخول:** جلسةُ ويب، أو `H:Http/Middleware/MobileSessionAuth.php`، أو مفتاح `lyn_` عبر `H:Http/Middleware/ApiAuth.php`.
2. **كلُّ طلبِ ويب:** `SessionSentry` يعيد فحص الحالة والحذف والانتهاء والعناوين وإبطال الجلسة.
3. **حدُّ الأمن:** `hub_company_ids($user)` (`helpers:122`) يقرأ `users.companies` (JSON). المالك ⇒ `null`. فارغة ⇒ `null`. و`null` = بلا قيد.
4. **تطبيقُه:** `hub_scope($q,$module,$user)` (`helpers:185`)، بالترتيب:
   - نطاقُ المشاريع للأدوار `scope=proj`: مشروعٌ مرئيّ، أو مُسنَدٌ إليّ، أو أنشأتُه بلا مشروع.
   - الشركة: عمودُ الوحدة `hub_company_col`؛ وإلا طريقُ الأب من `config/hub_tenancy.php` (`via`)؛ وإلا إعفاءٌ مكتوب؛ **وإلا `1=0`**.
   - **صفٌّ بلا شركة** يقرؤه كلُّ معزول في الوحدات المعلنة في `null_is_unowned` (مهامّ، تذاكر، عملاء…). فالجداولُ المنقولة تجعل الشركةَ إلزاميّة ولا تدخل هذه القائمة.
   - العميل: `hub_client_ids` (`helpers:308`) من `client_memberships`؛ حسابُ العميل بلا عضويّة ⇒ لا شيء.
   - قيودُ وحدات: فواتيرُ العميل، المهامّ الخاصّة، سرّيّةُ الملفات.
5. **تركيزُ العرض** (ليس أمناً): الشريطُ العلويّ `session('hub.company')` ⇒ `hub_company_scope` (`helpers:2520`)؛ وفي الجوال ترويسة `X-Lynomia-Company` عبر `MobileContext`، تضيّق ولا توسّع.
6. **الصلاحيّة:** `hub_can` (`helpers:417`) من مصفوفة الدور. **واحدةٌ لكلّ الشركات**: من يعدّل في شركةٍ يعدّل في كلّ شركاته.
7. **الحقل:** `hub_field_mode` (`helpers:2241`): `''` / `ro` / `hide`.

### 1.2 ما يجب أن يناديه كلُّ قارئٍ جديدٍ في Hub

| الترتيب | الدالّة | لماذا |
|---|---|---|
| 1 | `hub_can($u,$module,'v')` | فعلُ القراءة |
| 2 | `hub_scope($q,$module,$u)` | العزلُ الصارم؛ مرِّر `$u` صراحةً خارج الطلب |
| 3 | `hub_company_scope` ثم `hub_client_scope` | تركيزُ العرض، ويب فقط |
| 3ب | `MobileContext::apply($q,$module)` | نظيرُه في الجوال |
| 4 | `hub_visible_fields` / `hub_field_mode` | لكلّ عمودٍ يخرج، ومنه CSV والبحث والردّ الذكيّ |
| 5 | `hub_ref_options_scoped` (`helpers:1043`) | قوائمُ الاختيار |
| 6 | `hub_org_analytics_guard()` (`helpers:2452`) | كلُّ مجموعٍ على مستوى المنشأة |
| 7 | `hub_scope_key($prefix)` (`helpers:3552`) | مفتاحُ كلّ خبيئة |

**وللكاتب:** `ModuleTenancy::guardCompany/guardClient/inheritCompany` (`H:Support/Platform/Modules/ModuleTenancy.php`) أو `hub_guard_scope_input` (`helpers:1113`)؛ ثم `hub_needs_approval` (`helpers:2061`) و`hub_block_if_queued` لأزرار المسار؛ ثم `hub_audit`؛ ثم `HubEvents::dispatch`. ولمَسّ الأسرار أو الصلاحيات: `hub_require_stepup` (`helpers:965`).

### 1.3 Premier خطوةً خطوة
1. `EnsureAccountActive` يحذف الرمز إن عُطِّل الحساب.
2. `ResolveCompanyContext` ⇒ `ScopeSelection`: الطلبُ الصامت = الشركةُ المحفوظة أو أوّلُ مسموحة؛ عدّةُ شركات تحتاج `reports.view_combined` وإلا 403.
3. `CompanyContext::resolve` = تقاطعُ المطلوب مع `user_company_access` (أو ارتباط المستشار الخارجيّ). لا منحة ⇒ `[]` ⇒ `1=0`.
4. `ResolveLegalEntityContext` ⇒ `LegalEntityContext`: كيانٌ عبر رابطٍ **مُتحقَّق** بشركةٍ مسموحة، أو منحةٌ مباشرةٌ سارية.
5. العزلُ **نطاقاتٌ عامّة على النماذج** (`P:Models/Scopes/`)، فمن نسي النداء محميّ. وفي Hub النداءُ بيد الكاتب.
6. بُعدٌ ثانٍ بلا نظيرٍ في Hub: اتّصالُ Odoo المشتقّ من الشركات.
7. `runUnscoped` للمزامنة وحدها، و`cacheFingerprint` للخبيئة.

**القرار:** تبقى `hub_scope`. نماذجُ Premier المنقولة (ماليّة، قانون، مزامنة) تحصل على نطاقٍ عامّ رقيق **ينادي `hub_scope` نفسَها**، فلا محرّكَ ثانٍ ولا نسيان.

## 2. الشركة والكيان القانونيّ والوصولُ لعدّة شركات

| | Hub | Premier |
|---|---|---|
| الشركة | `companies` (uuid) وفيها الرقمُ الضريبيّ والسجلّ والشركاء نصّاً | شركةُ Odoo مكتشَفة، `is_active` و`is_selected` |
| الكيان القانونيّ | **غير موجود**، والصفُّ الواحد يلعب الدورين | `legal_entities` + `legal_entity_companies` بتحقّقٍ وتواريخ |
| المجموعة | غير موجودة | `consolidation_groups` |
| منحُ الوصول | `users.companies` JSON بلا مانحٍ ولا مدّة ولا سبب | `user_company_access`، `user_legal_entity_access` (بداية/نهاية/سحب) |
| صلاحيّةٌ لشركةٍ بعينها | لا | `user_company_permissions`، `user_entity_permissions` |
| اتّصال Odoo | `odoo_connections` بلا ربطٍ بشركة | لكلّ شركةٍ اتّصال |

**التصميم المقترح (هجراتٌ إضافيّة، uuid):**
- `legal_entities` و`legal_entity_companies(entity_id, company_id, verified_at, verified_by, starts_on, ends_on)`. شركةُ Hub تبقى الشركة.
- `user_company_grants(user_id, company_id, starts_at, expires_at, revoked_at, granted_by, reason)`، و`users.company_reach` = `all` أو `listed`. التعبئة: القائمةُ الفارغة ⇒ `all` **فلا يتغيّر سلوكُ أحدٍ يوم الترقية**، ثم يصبح «الكلّ» اختياراً مكتوباً. ويبقى `users.companies` نسخةً مشتقّة حتى تتحوّل قرّاؤه.
- `user_company_permissions(user_id, company_id, module, ops)` **تضيف فوق الدور ولا تنقص منه**، وتُقرأ بـ`CompanyAuthority::holds($u,$module,$op,$companyId)`.

## 3. مفتاحُ ميزةٍ لكلّ شركة

الموجود: `config/hub_features.php` + `H:Support/Platform/FeatureRegistry.php` + `hub_capability($key)` (`helpers:438`). كلُّها عامّة للمنشأة، وكذلك `Settings`. ولا إعدادَ لكلّ شركة.

**الخطوات:**
1. سجِّل القدرة في `config/hub_features.php` بحالةٍ قابلةٍ للتبديل ومفتاحِ إعداد. هذا **السقفُ العامّ**.
2. جدول `company_features(id, company_id, feature_key, enabled, reason, decided_by, decided_at)` فريد على `(company_id, feature_key)`.
3. قارئٌ واحد `App\Support\Platform\CompanyFeatures::on($key,$companyId)` = `hub_capability($key)` **و** صفُّ الشركة. غيابُ الصفّ = مغلقٌ للقدرات المنقولة من Premier. **تنبيه:** `hub_capability` تعيد `true` لمفتاحٍ غير مسجَّل، فالقارئُ الجديد يرفض المجهول.
4. الحارسُ في ثلاثة مواضع: وسيطُ المسار، والمجدول، والأدوات الذكيّة؛ لا الواجهة وحدها.
5. التبديلُ للمالك، بسببٍ وتدقيقٍ و`hub_require_stepup`.
6. من Premier (`P:Domain/Legal/Capabilities/CapabilitySwitches.php`): **الإطفاءُ لا يمحو ولا يخفي السجلّات القائمة**.

`companies.meta` ليس بديلاً: بلا تاريخٍ ولا تحقّقٍ ولا فهرس.

## 4. التنبيه والإشعار والمهمّة في Hub

### 4.1 التنبيه بلا تكرار
- **إشعارُ شخص:** `hub_notify($userId,$kind,$text,$module,$recordId)` (`helpers:3393`) ⇒ `notifications_hub` ثم الدفعُ بعد الالتزام. **لا يمنع التكرار.**
- **تنبيهٌ له دورةُ حياة:** `H:Support/Ops/AlertEngine.php:561` (`upsert`) على `alert_instances`، و`dedup_key` فريدٌ بعرض 191. الحالات triggered ⇒ acknowledged ⇒ resolved مع تبريد وحادثة اختياريّة. **`upsert` محميّة ومربوطةٌ بقاعدة**، فلا بابَ لمحرّكات Premier.
- **حادثة:** `hub_open_incident($title,$severity,$kind,$fingerprint,$meta,$dedupHours)` (`helpers:874`)، تمنع التكرار بالبصمة ما دامت مفتوحة.

**المطلوب إضافةً:** `AlertEngine::raise(string $key, array $finding)` عامّة تقبل `module, record_id, company_id, severity, title, recipients`، و`AlertEngine::settle($key)`. وشكلُ المفتاح: `<محرّك>:<قاعدة>:<company_id>:<module>:<record_id>:<نافذة>`.

### 4.2 المهمّة المربوطة بسجلّ
`H:Support/Ops/Remediation.php` ‏`open($origin,$input)`: يكتب `tasks.meta.origin = {kind,module,record,key,at}`، ويرث الشركة والمشروع، ويدقّق، ويعيد المهمّة القائمة بالمفتاح نفسه (`:49`). `KINDS` مغلقة: `quality,kpi,okr,sla`. لإضافة مصدر: سطرٌ في `KINDS` ومفتاحٌ ثابت.
**قبل الاعتماد عليه للمحرّكات:** قفلٌ أو عمودٌ فريد، وفتحُ مهمّةٍ جديدة إن كانت السابقة مغلقة (§8).

## 5. الموافقات ونسخةُ الاقتراح

### 5.1 Hub (`H:Support/Platform/ApprovalService.php`)
- **الدخول:** `hub_needs_approval` من الإعداد `approval.rules` (مثل `vault:ed`). المالكُ وحاملُ راية `approve` يتخطّيان الطابور.
- **التقديم `submit` (`:210`):** يخزّن الحمولة و`meta.ver = record.version`.
- **الحسم `decide` (`:58`):** قفلُ الصفّ ⇒ صلاحيّةُ الوحدة ⇒ النطاق ⇒ `decided_at` فارغ ⇒ مطابقةُ النسخة (`:169`) وإلا 409 ⇒ **تنفيذُ الحمولة فوراً**.
- **الذكاء:** `H:Support/Ai/Proposals/ProposalService.php` يربط بالقيمة الحاليّة للحقل وبصلاحيّةٍ زمنيّة، لا بالنسخة.

### 5.2 Premier (`P:Domain/Approvals/ApprovalGate.php`)
- 7 روابط: العمليّة، المحتوى وبصمتُه، الشركة، الولاية، النسخة، المستلم، الانتهاء.
- المعتمِد يرسل البصمة **التي رآها** (`seenDigest`)، وتُفحص ثانيةً عند `consume` (`:449`)، والاستعمالُ مرّة.
- `withdraw`، `supersede`، `takeBack`، وسجلُّ `approval_events` يشمل المحاولات المرفوضة.
- **الاعتمادُ إذنٌ لا تنفيذ**، و`stillGivenBy` (`:576`) يُسقط موافقةَ من سُحبت صلاحيّتُه.

### 5.3 الدمج
محرّكٌ واحد على جدول `approvals` في Hub بأعمدةٍ إضافيّة: `operation, company_id, subject_version, payload_digest, expires_at, consumed_at, consumed_by, consumption_reference, withdrawn_at, superseded_by, decision_note, pending_key` (فريدٌ يقبل NULL، بديلُ الفهرس الجزئيّ) + `approval_events`. ونوعان: `execute` (سلوكُ Hub القائم كما هو) و`authorize` (سلوكُ Premier للأعمال الرسميّة). اقتراحاتُ الذكاء التي تمسّ عملاً محميّاً تمرّ منه.

## 6. أين حمايةُ Premier أقوى

| الحماية | Premier | Hub اليوم |
|---|---|---|
| لا يعتمد المرءُ طلبَه | `ApprovalGate::whyNotTwoPeople` (`:686`)، ويشمل المالك | موجودٌ في الإجازات وحدها (`H:Support/Workforce/LeaveDecision.php`)، وغائبٌ في المحرّك العامّ والمشتريات والرواتب |
| «شخصان» حقّاً | `P:Domain/Access/TwoPeople.php`: من أنشأ حسابَك أو ضبط كلمتَك ليس شخصاً ثانياً | غائب، ولا `password_set_by` |
| المُعدّ والمراجع والمعتمِد | `NamesWhoPrepared`، `KeepsStepsApart` | غائب |
| الموافقة على ما رُئي | بصمةٌ مرّتين | نسخةُ السجلّ فقط |
| انتهاء واستعمالٌ واحد | نعم | لا انتهاء؛ والتنفيذُ الفوريّ يمنع التكرار |
| سحبُ الصلاحيّة أثناء مهمّة | `P:Jobs/RunReportExport.php` يعيد حلّ النطاق؛ `AuthorityMark::stillStands`؛ `SendPushNotification` يفحص عند الإرسال | الدفعُ بنصٍّ عامّ بلا محتوى (`PushService::payloadFor`)، ونصُّ الجرس يُحجب عند العرض؛ لكن لا فحصَ لمهمّةٍ جارية |
| لا أحدَ يمنح ما لا يملك | `P:Domain/Access/Escalation.php` | الحمايةُ لدور المالك وحده |
| سقفٌ للموظّف الرقميّ | `AuthorityCeiling::within` يقيّد حتى المالك | سياساتُ الذكاء حسب القدرة، لا سقفَ على `hub_can` |
| إنهاءُ الأجهزة | `SignedInDevices::end` رموزٌ ودفعٌ معاً | `Sessions::revokeAll` + `MobileSessionService::revokeAllForUser` نداءان منفصلان؛ ومفاتيحُ API منفصلة |
| استردادُ حسابٍ بشخصين | `P:Domain/Access/Recovery/` | مديرٌ واحدٌ يطفئ التحقّقَ بخطوتين بتصعيد |

**وأقوى في Hub:** مفاتيحُ المرور، قيودُ الحقول العامّة، الدفاعُ عن الحافّة، ساعاتُ العمل، سلسلةُ التدقيق مع الفحص الأسبوعيّ، سجلُّ الأجهزة، مركزُ الإعدادات بالتاريخ والاستعادة، بوّابةُ العميل.

## 7. الإضافة إلى Hub: الملفّات والحرّاس

### 7.1 جدولٌ أو وحدة
1. هجرةٌ إضافيّة بـ`hasTable`/`hasColumn`، أعمدةٌ بعرضٍ صريح، وكلُّ `timestamp` بـ`nullable()` أو `useCurrent()`.
2. `resources/registry/modules/<key>.php` + سطرٌ في القائمة المرتّبة في `config/hub.php`.
3. نموذجٌ بـ`HasUuid, SoftDeletes, Auditable, HasVersions, Searchable`.
4. `config/hub_tenancy.php` إن لم يكن له عمودُ شركة (وإلا أُغلق على كلّ معزول).
5. `config/hub_ia.php` (بيتٌ واحد)، وعند الحاجة `hub_permissions.php` و`hub_field_sec.php` و`hub_roles.php`.
6. `H:Console/Commands/HubBackup.php`: ‏`RAW_TABLES` أو `EPHEMERAL` إن لم يكن وحدة.
7. `php artisan hub:schema-check`.

### 7.2 شاشة
مسارٌ في `routes/web/<مجال>.php` ⇒ متحكّمٌ رقيق في `H:Http/Controllers/Web/` ⇒ منطقٌ في `H:Support/<مجال>/` ⇒ Blade بـ`partials/cc/*` ⇒ وجهةٌ في `config/hub_ia.php` ⇒ رابطٌ في `hub_top_links`/`hub_admin_links` إن كانت مركزاً ⇒ حارسٌ مُسمّى في `InformationArchitecture` مطابقٌ لحارس المتحكّم.

### 7.3 مجدولة
أمرٌ في `H:Console/Commands/` ⇒ سطرٌ في `routes/console.php` بـ`withoutOverlapping()->onFailure(...)` ⇒ `Health::beat` ⇒ مفتاحٌ في `Health::JOBS` (`H:Support/Ops/Health.php:60`). هويّةُ التشغيل تُمرَّر صراحةً لـ`hub_scope`؛ لا `auth()` في المجدول.

### 7.4 ما سيعترض

| الحارس | متى | الحلّ |
|---|---|---|
| `StructureSnapshotTest` | مسارٌ أو وحدةٌ أو صنفٌ أو دالّة | `php artisan hub:structure-snapshot --write` ومراجعةُ الفرق |
| `TechDebtCeilingTest` | `helpers.php` **6028 من سقف 6033**: لم يبقَ إلا 5 أسطر؛ ملفٌّ جديد > 2500 سطر؛ نصُّ تدقيقٍ حرفيّ جديد (سقف 224)؛ `first()` بلا ترتيب (28)؛ `timestamp` بلا تصريح (35) | **الجديدُ أصنافٌ لا دوالّ**؛ وأفعالُ التدقيق ثوابت |
| OpenAPI (CI) | `config/hub.php` أو API أو `VERSION` | `php artisan hub:openapi --out=docs/openapi.json` |
| `MobileOpenApiTest`، `MobileHandoffDocTest` | مسارُ جوال | `hub:mobile-handoff` |
| `StaticAnalysisGateTest` + `tools/phpstan.sh` | مستوى 5، وخطُّ الأساس ≤ 290 | لا يُرفع |
| `UltimateReview/ScopeFailsClosedTest` | وحدةٌ بلا إعلان شركة | `hub_tenancy.php` بسبب |
| `Ia/IaModuleCoverageTest`، `Ia/IaRouteCoverageTest`، `Ia/IaGuardParityTest`، `NavCoverageTest` | وحدةٌ أو مسارٌ بلا بيت، أو حارسٌ مخالف | `hub_ia.php` |
| `ColumnWidthGuardTest`، `MysqlPortabilityTest`، `UltimateReview/SchemaConditionsAreNotSilentlyFalseTest` | عرضُ عمود، لهجةُ قاعدة، شرطٌ على عمودٍ غائب | هجرةٌ محمولة |
| `UltimateReview/BackupRestoresAWorkingSystemTest` | لم يُقرأ محتواه؛ اسمُه يخصّ النسخ | تصنيفُ الجدول |
| `SettingsCenterTest`، `FeatureRegistryIntegrityTest`، `Permissions360CatalogIntegrityTest`، `AuditCoverageTest` | إعدادٌ أو قدرةٌ أو صلاحيّةٌ أو فعلٌ بلا إعلان | الإعلانُ في كتالوجه |
| `CspInlineHandlersGuardTest`، `DesignSystemGuardTest` | Blade | معالجاتٌ بـ`data-*` |
| `.githooks/pre-push` | دفعةٌ بلا نسخة | `VERSION` + سطرُ README + مدخلُ السجلّ |

## 8. عيوبٌ رُصدت (من الكود، بلا تشغيل)

**Hub**
1. **عالٍ:** `helpers:122`: قائمةُ شركاتٍ فارغة = وصولٌ كامل. وإفراغُها من `H:Http/Controllers/Web/UserController.php:172-208` يوسّع الوصول بدل أن يغلقه.
2. **عالٍ:** `UserController.php:29-39` و`:153-233`: حاملُ راية `users` غيرُ المالك يستطيع إسنادَ أيّ دورٍ غير المالك **لنفسه أو لغيره**، ومنه دورٌ يحمل `secrets` أو `approve` لا يملكه، وبلا تصعيد. الحارسُ يمنع دورَ المالك وحده.
3. **عالٍ:** `ApprovalService.php:58-205`: لا منعَ لاعتماد الطالب طلبَه. حاملُ `<mod>.approve` بلا راية `approve` يُصفّ طلبُه ثم يحسمه بنفسه. وكذلك `PurchaseController.php:94` و`PayrollController.php:142` لا يقارنان المعتمِد بالمُعدّ.
4. **متوسّط:** `helpers:1260`: السلسلة «بالترتيب» في الواجهة، لكن أيُّ عضوٍ فيها يحسم وحده.
5. **متوسّط:** `ApprovalService.php` فرعُ الرفض: السببُ يذهب في الإشعار ولا يُحفظ على الطلب.
6. **متوسّط:** `ApprovalService.php:92,118`: ‏`hub_scope` بلا `$approver`، فالنطاقُ نطاقُ صاحب الجلسة (موثَّقٌ في `:50`). يخطئ متى نودي من مجدول.
7. **متوسّط:** `H:Support/Ops/AlertEngine.php:584`: ‏`company_id` يُكتب `null` دائماً، فلا تُعزل التنبيهات حسب الشركة.
8. **متوسّط:** `H:Support/Ops/Remediation.php:49`: فحصٌ ثم إنشاءٌ بلا قفل، والمهمّةُ المغلقة تُعاد فلا تُفتح جديدةٌ عند عودة المشكلة.
9. **عالٍ:** `H:Support/Platform/FlowRunner.php:295`: مهمّةُ المسار بلا `company_id` وبلا رابطٍ للسجلّ. والمهمّةُ بلا شركة يقرؤها كلُّ معزولٍ يعرض المهامّ (`config/hub_tenancy.php:145`)، ووصفُها يحمل اسمَ السجلّ، **فيتسرّب الاسمُ إلى معزولي شركاتٍ أخرى**.
10. **متوسّط:** `H:Http/Middleware/SessionSentry.php:75`: أيُّ استثناء يمرّر الطلب. قرارٌ مقصودٌ ومكتوب، يُراجَع مع بيانات Premier.
11. **منخفض:** `hub_capability` (`helpers:438`) تعيد `true` لمفتاحٍ غير مسجَّل، فخطأٌ إملائيّ يفتح القدرة.
12. **منخفض:** `hub_notify` بلا مفتاح تكرار.
13. **متوسّط:** `attachments.av_status` يُقرأ ويُحجب به (`H:Support/Collaboration/AttachmentService.php:171`)، ولا سطرَ في `app/` يكتبه؛ يبقى `pending` والحجبُ لا يعمل إلا بكتابةٍ خارجيّة.

**Premier**
1. **متوسّط:** `P:Domain/Access/CompanyContext.php:377`: الموظّفُ يرى شركةً أُرشفت والمالكُ لا يراها (معترَفٌ به في التعليق).
2. **منخفض:** `P:Jobs/RunReportExport.php:57`: مهلةُ المحاولة 660 ثانية تُحسب من الإرسال، ومهلةُ التنفيذ 720؛ فتصديرٌ ينتظر 11 دقيقة في الصفّ يفشل بلا تشغيل.
3. **منخفض:** أسبابُ الفشل في `RunReportExport` إنجليزيّةٌ مكتوبةٌ في الكود.

## 9. أسماءٌ متشابهة ومعانٍ مختلفة

| الاسم | Hub | Premier |
|---|---|---|
| Company | الكيانُ التجاريّ والقانونيّ معاً | صفٌّ مكتشَف من Odoo |
| Scope | `role.scope` = كلّ المشاريع أو مشاريعي؛ و`hub_scope` مُرشِّح | الشركاتُ المختارة للطلب |
| Approval | تنفيذٌ مؤجَّل | إذنٌ موقَّعٌ يُستهلَك |
| Owner | `role.is_owner` | `users.is_owner` + `actsAsOwner()` المقيَّد بالسقف |
| Capability | ميزةٌ في السجلّ (عامّة) | جزءٌ من المركز القانونيّ لكلّ كيان |
| Permission | خانةٌ في مصفوفة وحدة × فعل | مفتاحٌ نصّيّ في كتالوج `Permissions.php` |
| Client | عميلٌ أو مساحةُ عمله | تطبيقُ العميل (واجهة) |
| Escalation | تصعيدُ تنبيه، وStep-up للمصادقة | منعُ منح ما لا تملك؛ و`NoticeEscalation` للتنبيه |
| Page registry | `hub_ia.php` للتنقّل | `PageRegistry` للحراسة وروابط الأرقام |
| Notification rule | `alert_rules` | `notification_rules` لكلّ مستخدمٍ وشركة |

## 10. ما يحتاج قرارَ المالك

| # | السؤال | توصيتي |
|---|---|---|
| Q1 | «بلا شركات» = الكلّ أم لا شيء؟ | `company_reach` صريح؛ الحاليّون يبقون كما هم، والجددُ لا شيء حتى يُختار |
| Q2 | هل يلزم المالكَ شخصٌ ثانٍ؟ | نعم في الأعمال الرسميّة والدفع والرواتب، مع إعدادٍ لمنشأةٍ بمالكٍ واحد يُسجَّل استعمالُه |
| Q3 | صلاحيّةٌ لكلّ شركة؟ | نعم، إضافةً فوق الدور |
| Q4 | الافتراضُ: شركةٌ واحدة أم المجموع؟ | شاشاتُ Hub كما هي؛ والماليّةُ والقانون شركةٌ واحدة، والمجموعُ بصلاحيّة |
| Q5 | الاعتمادُ ينفّذ أم يأذن؟ | النوعان معاً في محرّكٍ واحد |
| Q6 | عاملُ طوابير على الخادم؟ | نعم: طابور `database` يُصرَف من المجدول كلّ دقيقة (`queue:work --stop-when-empty`)، فلا يلزم Redis ولا عمليّةٌ دائمة. التقديرُ يُعاد مع حجم مزامنة Odoo |
| Q7 | السلسلةُ متتابعةٌ فعلاً؟ | نعم للطلبات الجديدة |
| Q8 | هل تُعفي راية `approve` صاحبَها من الطابور؟ | لا في العمليّات المحميّة |

## 11. ترتيبُ النقل

| الدفعة | المحتوى | من Premier | إلى Hub | تعتمد على | ما يمنع النقل الحرفيّ |
|---|---|---|---|---|---|
| **B0 تحصين** | منعُ اعتماد النفس ومنح ما لا تملك؛ حفظُ سبب الرفض؛ `$approver` في النطاق؛ شركةُ التنبيه؛ قفلُ `Remediation` | `Escalation`, `TwoPeople` (المنطق) | `ApprovalService`, `UserController`, `AlertEngine`, `Remediation`, `FlowRunner` | لا شيء؛ حدُّ المالك ينتظر Q2 | لا مانع؛ اختبارٌ يفشل أوّلاً لكلّ عيب |
| **B1 الوصول** | المنحُ المؤرَّخة، `company_reach`، صلاحيّةٌ لكلّ شركة | `StandingGrant`, `CompanyAuthority`, `AuthorityMark` | `H:Support/Access/` + قراءةُ `hub_company_ids` من المنح | Q1، Q3 | مفاتيحُ bigint ⇒ uuid؛ `StandingGrant` يُفحص بلهجتَي SQL |
| **B2 الكيان** | الكياناتُ وروابطها والمجموعات | هجرة `2026_12_30_092000`, `LegalEntityContext` | هجراتٌ جديدة + وحدةُ سجلّ | B1 | CHECK ومُشغِّلات وjsonb ⇒ حرّاسُ نموذجٍ واختبارات |
| **B3 الموافقات** | البصمة والانتهاء والاستعمال الواحد والتاريخ | `CanonicalJson`, `ApprovalDigest`, `DecisionRule(s)`, `ApprovalGate` | `ApprovalService` + `approval_events` | B0، B1، Q2، Q5 | الفهرسُ الجزئيّ ⇒ `pending_key`؛ وترتيبُ مفاتيح JSON يتغيّر في MySQL فالبصمةُ من الترميز القانونيّ |
| **B4 المفاتيح** | ميزةٌ لكلّ شركة | `CapabilitySwitches` | `CompanyFeatures` | B1 | مرتبطٌ بنماذج قانونيّة ⇒ يُعاد كتابةً |
| **B5 العمل الطويل** | عاملُ `database`، إعادةُ فحص الصلاحيّة، تصديرٌ في الخلفيّة | `RunReportExport`, `WorkTurns` | `H:Jobs/`، `Health::JOBS` | B1، Q6 | Horizon وRedis؛ openspout غير مثبَّت |
| **B6 التنبيهات** | كواشفُ Premier على محرّكٍ واحد | `Detectors/*`, `Candidate`, `NoticeEscalation` | `AlertEngine::raise` | B0، B5، وبياناتُ فرق الماليّة والقانون | الكواشفُ تقرأ مرآةَ Odoo |
| **B7 الباقي** | الاستردادُ بشخصين، سقفُ الذكاء، المستشارون الخارجيّون | `Recovery/*`, `AuthorityCeiling`, `Engagement*` | `H:Support/Security/`، بوّابةُ المستخدم | B1، B3 | — |

### قيودُ PHP 8.2 وLaravel 12 (قِيست على `backend/app` كلِّه)
- 440 ثابتَ صنفٍ مُنمَّط (`const string X`) ⇒ يُحذف النوع. لا شيءَ منها في مجلّدات نطاقي.
- `array_any/all/find/find_key` (نحو 880 استعمالاً): `symfony/polyfill-php84` موجودٌ في `composer.lock`؛ يُصرَّح به مباشرةً قبل الاعتماد عليه.
- PostgreSQL فقط: `pg_advisory_xact_lock` (`P:Domain/Access/AuditTrail.php:140`, `SwitchOfACenter.php:36`)، `jsonb` (`TrailReaders.php:80`, `GroupView.php:62`)، `unnest` (`LastOnTheTrail.php:43`)، `P:Domain/Support/AccountVersion.php`، وكلّ `P:Domain/Platform/Upgrade/`.
- 501 هجرة لا تُنقل؛ يُستخرج منها المخطّط ويُكتب إضافيّاً.
- المعرّفات: كلُّ `int $id` في Premier يصبح `string` uuid؛ وأخطرُها `array_map(intval(...))` كما في `TwoPeople::whyNot`، فهي تُفسد uuid بصمت.
- حزمٌ غير موجودة في Hub: openspout، google2fa (لا حاجة، عند Hub `Totp`)، brick/math (قرارُ فريق الماليّة).

## 12. ما لم يُفحص
- لم يُشغَّل أيُّ اختبار؛ «tested» في المصفوفة تعني وجودَ ملفِّ اختبارٍ يخصّ القدرة في Premier لا نتيجتَه.
- `P:Domain/Navigation/PageRegistry` والبحث `P:Domain/Business/GlobalSearch.php` نُظر إلى بنيتهما لا إلى كلّ سطر.
- محتوى وسائط Premier الخاصّة بالمؤسّسة والاستراتيجيّة والموظّفين الرقميّين لفرقها.
