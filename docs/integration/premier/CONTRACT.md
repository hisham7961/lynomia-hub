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
