# عقد التنفيذ المشترك

يلزم كل فريق. تغييره قرار القائد وحده.

## القرارات المعتمدة للتنفيذ

خيارات محافظة قابلة للتراجع اتُّخذت كي لا يتوقف العمل. ما يخص المالك منها في `OWNER_DECISIONS.md`.

1. **القاعدة:** MySQL وSQLite. لا PostgreSQL ولا Redis ولا Horizon. تُكتب الاستعلامات محمولة.
2. **التشغيل الخلفي:** أوامر مجدولة محدودة الزمن بمؤشر محفوظ.
3. **أرقام أودو منفصلة** عن `fin_documents` و`journal_entries`. لا تُجمع معها ولا تُنشئ قيداً.
4. **مؤشر المبيعات الأول** `sales.confirmed`: مجموع `price_subtotal` لبنود الأوامر في حالة `sale` أو `done`، قبل الضريبة، بيوم الأمر. الثاني `sales.invoiced`: صافي المفوتر المرحّل قبل الضريبة، فواتير ناقص مرتجعات، بلا إيصالات. لا يُسمى أيٌّ منهما «الإيراد».
5. **القناة:** على الأوامر فقط: الموقع إن وُجد، وإلا فريق المبيعات، وإلا «بلا قناة».
6. **شركة غير مربوطة:** تُستورد ولا تدخل رقماً. الربط للمالك.
7. **بيانات العميل في المرآة:** الاسم والبلد فقط.
8. **المجهول ليس صفراً:** لم يكتمل أول استيراد، أو الفترة قبل بداية البيانات، أو سعر صرف غائب ⇒ «غير متاح» بسببه.
9. **لا كتابة في أودو** من أي مسار، بحارس وقت التشغيل.

## الجداول والأبواب

- الهجرة `2026_12_30_000001_create_odoo_mirror_tables.php` والنماذج `App\Models\Mirror\*`. عمود جديد = هجرة إضافية جديدة لا تعديل هذه.
- **كل قراءة** للمرآة تأخذ شركاتها من `App\Support\Sources\MirrorScope`. اسم العميل يلزمه `seesCustomers`.
- الصفوف ذات `removed_at` خارج الأرقام.
- القدرة لكل شركة: `App\Support\Platform\CompanyFeatures`، ومفتاح المرآة `sources.odoo_mirror`.
- المال: `Brick\Math\BigDecimal` (موجود في القفل 0.14). لا `float` في مسار مال، والجمع في القاعدة يُقرأ نصاً، والطي في PHP بالكسور العشرية لأن SQLite يجمع عائماً.

## الواجهات بين الفرق

| الباب | يبنيه | يستعمله |
|---|---|---|
| `App\Support\Sources\Odoo\*` و`hub:odoo-sync` | المصادر | يملأ المرآة |
| `App\Support\Sources\MirrorFreshness::for(Collection $sources, string $entityGroup): array{state,complete_through,first_completed_at,since_day}` | المصادر | المؤشرات والشاشات |
| `App\Support\Metrics\SalesMetrics::compare(?User $u, SalesQuestion $q): SalesAnswer` | المؤشرات | الشاشة، التنبيه، أداة الذكاء، الجوال |
| `App\Support\Metrics\SalesMetrics::compareForCompany(string $companyId, SalesQuestion $q): SalesAnswer` (مجدول بلا مستخدم) | المؤشرات | كاشف الانخفاض |
| `AlertEngine::raise(string $key, array $finding)` و`settle(string $key)` | المنصة | كاشف الانخفاض |
| `Remediation::open` بلا سباق، ومصدر جديد `sales` | المنصة | اعتماد الاقتراح |
| `App\Support\Ai\Ask\Tools\AskTool` وسجلها، و`FigureCheck` | الذكاء | أداة المبيعات |

`SalesQuestion`: `metric` (`sales.confirmed` أو `sales.invoiced`)، `companyId`، `from`، `to`، `comparison` (`previous`، `last_year`)، `by` (null، `product`، `channel`)، `limit`.
`SalesAnswer`: `state` (`ok` أو سبب عدم الإتاحة)، `reason`، `currency`، `current`، `previous`، `delta`، `pct` (null مع سببه)، `groups[]` بـ`{key,label,current,previous,delta,share}` وصف «غير ذلك» معلن، `complete_through`، `definition`، `source_link`. الأرقام نصوص عشرية، و`toArray()` ثابت الشكل.

## قواعد العمل

- كل فريق في نسخة عمل خاصة به وفرع محلي باسمه، ويودع فيه إيداعات صغيرة. **لا دفع إلى GitHub**، ولا لمس لنسخة غيره.
- **لا تلمس:** `VERSION`، `README.md`، `docs/openapi.json`، `docs/mobile-readiness/*`، `tests/Fixtures/structure/*`، `docs/integration/premier/*` عدا ملف تقريرك. القائد يحدّثها عند الجمع.
- `app/Support/helpers.php` بلغ سقفه: لا دوال جديدة، والإصلاح فيه لا يزيد أسطره.
- كل عيب: اختبار يفشل أولاً ثم الإصلاح. كل قارئ جديد يُختبر بمستخدم معزول وحقل محجوب، وبشركتين في حسابين لهما المعرّفات نفسها.
- شغّل ملفات الاختبار التي تخصك على المحرّكين، و`bash tools/phpstan.sh --error-format=raw`. الحزمة الكاملة عند القائد. لا تشغّل أكثر من عملية phpunit واحدة في آن.
- التعليقات والنصوص بالعربية وموجزة. الواجهة Blade من مكونات التصميم القائمة، بلا معالجات مضمّنة.
- ملف منقول من Premier: سطر في رأسه `الأصل: premier-dash bcbd06372 <المسار>`، وصف في تقريرك.
- Premier للقراءة فقط. لا أسرار ولا أسماء عملاء.
- تقريرك `docs/integration/premier/batches/<NN>-<الاسم>.md`: ما نُقل وما وُحّد (بمعرّفات المصفوفة)، الاختبارات ونتائجها الفعلية، ما لم يُنجز، خطوات التعطيل والرجوع.

# عقد الدفعة 2 — المال والعملاء والمخزون

كل ما سبق باقٍ. وهذا فوقه.

## الأساس (كتبه القائد، وتغييره قراره)

- الجداول: `2026_12_31_000001_create_odoo_books_tables.php`، ونماذجها في `App\Models\Mirror`. نقص عمود؟ هجرة إضافية صغيرة من الفريق الذي يحتاجه، ويذكرها في تقريره.
- الباب: `MirrorScope::areaSources('books'|'stock'|'purchases', $user, $only)` و`areaForCompany` للمجدول. والمبيعات من `sources` كما كانت. أسماء الأطراف يلزمها `seesCustomers`، ومن لا يراها يقرأ المجموع بلا أسماء.
- القدرتان `sources.odoo_books` و`sources.odoo_supply` لكل شركة، مطفأتان. الاستيراد لا يطلب من أودو كيانات مجال لا شركة مفعّلة له، ولا يقرأ من شركات الاتصال غيرَ المفعّلة في ذلك المجال.

## أسماء كيانات المؤشّر (`odoo_sync_cursors.entity`)

`accounts`، `journals`، `ledger`، `reconciles`، `payments`، `stock`، `purchases`، `purchase_lines`. ومجموعات `MirrorFreshness`: `books` (ledger وaccounts)، `aging` (ledger وaccounts وreconciles)، `payments`، `stock`، `purchases`. مجموعة لم يكتمل أول استيراد لأي عضو فيها ⇒ `never`.

## المعاني

1. **الدفتر:** `state = posted` و`removed_at is null` وحدهما. الرصيد = مدين − دائن بعملة دفاتر الشركة. شركة بعملتي دفاتر لا تُجمع: «غير متاح».
2. **نوع الحساب** `kind` بأسماء أودو 16+ (`income`، `income_other`، `expense`، `expense_depreciation`، `expense_direct_cost`، `asset_receivable`، `liability_payable`، `asset_cash`، `equity_unaffected`…). حساب بلا نوع يظهر في ميزان المراجعة، والقائمة التي يلزمها نوعه تقول إنها ناقصة وبكم.
3. **الذمم في تاريخ:** رصيد أسطر حسابات الذمم حتى ذلك اليوم ناقص التسويات المؤرخة حتى ذلك اليوم. الأعمار من `due_day` وإلا `entry_day`: غير مستحق، 1–30، 31–60، 61–90، فوق 90. الدفعة غير المطابقة سالبة وتظهر بسطرها. مجموع الأعمار = رصيد الحسابات، ويُفحص كل مرة.
4. **التحصيل:** دفعات `inbound` من `customer`، مرحّلة أو مدفوعة، غير تحويل داخلي. `internal_transfer` مجهول ⇒ يُعدّ ويُذكر عدده.
5. **النقد:** أرصدة حسابات `asset_cash` في الدفتر. لا يُسمى «رصيد البنك».
6. **الأسماء:** «إيراد الدفاتر»، «الربح في الدفاتر»، «التحصيل». لا «الإيراد» مجردة، ولا جمع مع أرقام المبيعات أو مستندات Hub.
7. **مخزون الصنف** = مجموع مواقعه الداخلية. لا قيمة له: أودو لا يخزّنها، فلا تُقدَّر.

## الأبواب بين الفرق

| الباب | يبنيه | يستعمله |
|---|---|---|
| استيراد الكيانات الجديدة، والمطابقة مع أودو، وشاشة جودة المصادر | المصادر 2 | الكل |
| `App\Support\Metrics\Books\*` (الأرصدة، القوائم، الذمم، التحصيل، النقد) | المالية 2 | الشاشات، الذكاء، الجوال، التنبيه |
| `App\Support\Metrics\Commerce\*` (العملاء، الأصناف، الاشتراكات، المخزون) | التجارة 2 | الشاشات، الذكاء، الجوال، التنبيه |
| `tests/Feature/Metrics/MirrorFixture.php` | مشترك: إضافة دوال فقط | المالية والتجارة |

كل قدرة تصل إلى: شاشة ويب، ونقطة `/api/mobile/v1/ops/*` للقراءة موصوفة في `MobileOpenApi`، وأداة في سجل «اسأل Hub» يفحصها `FigureCheck`، وإلا كُتب في التقرير لماذا لا.
