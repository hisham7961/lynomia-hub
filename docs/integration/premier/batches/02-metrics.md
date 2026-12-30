# دفعة ٠٢: المال ومؤشّرات المبيعات وشاشتها

الفرع `merge/metrics`. الأصلُ المقروء: premier-dash `bcbd06372`، للقراءة فقط.

## ما يعمل

- **المال** `App\Support\Money`: مبلغٌ بعملته بلا عائم، و«د.ك» وKWD عملةٌ واحدة بثلاث منازل. التحويلُ من `currency_rates` وحدها بسعر يوم المستند؛ والسعرُ الغائبُ أو الأقدمُ من ٣١ يوماً «غيرُ متاح» لا ١.
- **المؤشّرات** `App\Support\Metrics`: `sales.confirmed` و`sales.invoiced` مقابل الفترة السابقة أو العام الماضي، بالمنتج والقناة. الصفوفُ تساوي الرقمَ دائماً: «غير ذلك» و«بلا منتج» و«فرقٌ بين المستندات وبنودها» صفوفٌ معلنة.
- **الشاشة** `/company-sales`: التغيّر، ثم ما صنعه، ثم مصدرُه. و`/company-sales/evidence` المستنداتُ خلف كلِّ رقم، ٥٠ في الصفحة. اسمُ العميل لمن تسمح له `MirrorScope::seesCustomers` وحده.
- **فهارسُ المرآة**: هجرةٌ مضيفة `2026_12_30_200001_index_mirror_for_sales_metrics`، أربعةُ فهارس ولا عمودَ جديداً.

## ما نُقل وما كُتب من جديد

| المصفوفة | في Hub | من premier-dash | القرار |
|---|---|---|---|
| B-001 | `Money/{Money,MoneySum,CurrencyCode,MixedCurrencyException}` | `Domain/Money/{Money,MoneySum,CurrencyPrecision,MixedCurrencyException}` | نُقل، بلا جدول العملات |
| B-002 | `Money/{CurrencyConverter,ExchangeRates,HubExchangeRates,MissingExchangeRateException}` | `Domain/Money/{CurrencyConverter,ExchangeRates,MissingExchangeRateException}` | المحوّلُ منقول، والأسعارُ أسعارُ Hub |
| B-003 | `Finance\Currency::quotes()` | — | محرّكُ Hub باقٍ، وأُضيف قارئٌ خامّ |
| B-004 | — | `DatabaseConversion` | لم يُنقل (PostgreSQL) |
| B-005 | `Metrics/{MetricRegistry,MetricDefinition}` | `Domain/Intelligence/{MetricRegistry,MetricDefinition}` | نُقل بمؤشّرين |
| B-006 · B-007 | `SalesQuestion::BY` و`Metrics/SalesFacts` | `DimensionRegistry` و`{QueryEngine,FactSource}` | جزئيّ: منتجٌ وقناةٌ فقط، والاستعلامُ مكتوبٌ من جديد للمحرّكين |
| B-008 · B-014 | `Metrics/{ComparisonEngine,SalesMetrics,SalesAnswer}` | `Domain/Intelligence/ComparisonEngine` | نُقل، والمجموعاتُ تُقرن قبل القصّ |
| B-009 | `Metrics/Delta` | `Domain/Intelligence/Delta` | نُقل |
| B-010 | `Metrics/DateRange` | `Analytics/Support/DateRange` و`ComparisonMode` | نُقل، وصُحّح ٢٩ فبراير |
| B-011 | `Metrics/{Metric,Unavailable}` | `Analytics/Support/{Metric,Unavailable}` | نُقل بلا التقدير |
| B-012 · B-013 · B-015 | `MetricRegistry` و`SalesFacts` | `Kpi/{SalesMetrics,FinanceMetrics}` | التعريفُ منقول؛ والقناةُ الموقعُ ثم الفريق |

`Metrics/{SalesEvidence,SourceFreshness,CursorFreshness}` والشاشةُ مكتوبةٌ لـHub.

## الاختبارات والنتائج

- `tests/Feature/Metrics`: ٣٣ اختباراً و١٩٢ تأكيداً، خضراءُ على SQLite وMariaDB 10.11.
- مع حرّاس المعمارية والتنقّل والتصميم والمرآة والعملة: ١٧٣ خضراءُ على SQLite. وعلى MariaDB نجح ١٧٢ وسقط واحدٌ لعيبٍ في بيانات الاختبار، أُصلح وأُعيد تشغيلُ مجلّد `Metrics` وحده. **MySQL 8 لم يُجرَّب هنا**.
- `tools/phpstan.sh`: نظيف.
- `StructureSnapshotTest` يسقط عمداً: مساران وأصنافٌ جديدة، ولقطتُها للقائد.
- الأرقامُ المتوقَّعة من اختبارات premier نفسِها (`ComparisonRankingTest`، `ChangeSemanticsTest`، `DateRangeTest`) أو محسوبةٌ باليد في الاختبار. لم يُشغَّل premier نفسُه على البيانات ذاتها.
- عددُ الاستعلامات لا يتغيّر من مستندٍ إلى ٦١.

**الزمن** على ٢٠١ ألف بند أوامر ومثلِها فواتير، MariaDB بذاكرةٍ ١٢٨ م.ب على جهازٍ مشغول. القياسُ مرّةٌ واحدة بعد إحماء، فهو تقريبيّ:

| السؤال | قبل الفهارس | بعدها |
|---|---|---|
| المؤكّدة بالمنتج، شهر | 2.3 ث | 0.3 ث |
| المؤكّدة بالمنتج، سنة | 8.5 ث | 1.9 ث |
| المفوترة بالمنتج، سنة | 6.3 ث | 1.7 ث |
| مستنداتُ سنة | 4.9 ث | 0.5 ث |

الشاشةُ عُوينت في المتصفّح: ١٢٨٠ فاتحاً وداكناً و٣٧٥ فاتحاً، وLTR بقلب الاتجاه يدوياً؛ بلا تمريرٍ أفقيّ ولا أخطاءِ متصفّح. زوجُ الألوان (أزرق ومرجانيّ) اجتاز فاحصَ عمى الألوان في الوضعين.

## قراراتٌ يحسن معرفتُها

- الفترةُ المقصوصة: إن وقف الاستيرادُ قبل نهاية السؤال قُصّت الفترتان عند آخر يومٍ كامل وقيل ذلك.
- ما قبل أوّل مستندٍ مستورد «غيرُ متاح» لا صفر، كما عرّفه فريقُ المصادر. فشركةٌ بدأت منتصفَ الشهر لا نسبةَ لها في شهرها الأوّل.
- مجهولةُ المقارنة وحدها: `current` معلومٌ و`state` يحمل السبب.
- مصادرُ بعملاتٍ مختلفة: تُجمع بعملة Hub الأساس.
- المفوترُ من رؤوس الفواتير، ومجموعاتُه من البنود، والباقي صفٌّ معلن.

## ما لم يُنجز

- ربطُ `Sources\MirrorFreshness` مكان `CursorFreshness`: صنفٌ من سطرٍ واحد وتبديلُ الربط في `AppServiceProvider`.
- المفوترُ بالقناة: الفاتورةُ في المرآة تحمل الفريقَ لا الموقع، فلا تُقارَن بقناة الأوامر. الجوابُ `dimension_not_available`.
- لا تفصيلَ بالعميل، ولا ذِممَ ولا تحصيل، ولا ترجمةَ إنجليزيّة للنصوص.
- رابطٌ في `hub_nav_catalog`: `helpers.php` عند سقفه. الشاشةُ في مساحة المالية وخريطة النظام والبحث وزرٍّ في لوحة المبيعات.

## الإيقاف والتراجع

- **إيقافٌ لشركة**: أوقِف القدرةَ `sources.odoo_mirror` لها؛ تختفي أرقامُها فوراً، وتختفي الشاشةُ عمّن لا شركةَ أخرى له.
- **تراجع**: `php artisan migrate:rollback --path=database/migrations/2026_12_30_200001_index_mirror_for_sales_metrics.php` يحذف الفهارسَ وحدها، ثم `git revert` لالتزامات الفرع. لا بياناتٍ تُفقد: لا كتابةَ في هذه الدفعة إلا الفهارس.
