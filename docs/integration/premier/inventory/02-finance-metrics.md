# 02 — المال والمؤشرات والتقارير

المصدر: لقطة `bcbd06372`. كل ما هنا مقروء من الكود، ولم يُشغَّل اختبار ولا خادم في أي من المشروعين.
مسارات Premier نسبية إلى `backend/`، ومسارات Hub نسبية إلى جذر `lynomia-hub`.
الاختصار `D/` يعني `app/Domain/`.

## 1. الخلاصة

- محرك Premier (`MetricRegistry` + `QueryEngine` + `ComparisonEngine`) أنضج من كل ما في Hub للتحليل، ويُنقل. لكنه يقرأ **مرآة أودو** (بنود أوامر وفواتير ودفتر)، ولا جداول مماثلة في Hub.
- Hub أقوى في **الكتابة**: تسجيل الدفع، والقيد المتوازن، وسير عروض الأسعار. هذه تبقى، ولا نظير لها في Premier القارئ فقط.
- «الإيراد» في Hub و«الإيراد» في Premier رقمان مختلفان. لا يصح جمعهما ولا عرضهما بالاسم نفسه.
- السؤال المطلوب (مبيعات شركة مقابل فترة مماثلة، بالمنتج وبالقناة) يحتاج نواة من نحو 50 ملفاً، بشرط قص خمس وصلات.
- القناة: بُعد `sales_channel` في Premier معلن غير متاح. أما Hub فيعرّف القناة اليوم من أودو نفسه (فريق، وسم، موقع، دفتر). التعريف يؤخذ من Hub والحساب من Premier.

## 2. خريطة المشروعين

### 2.1 Premier

| المجلد | الدور | الحجم التقريبي |
|---|---|---|
| `D/Intelligence` | سجل المؤشرات والأبعاد، المحرك، المقارنة، التوقع، النقد، RFM، ABC، الملاحظات، التدقيق | 300 ملف / 67,000 سطر |
| `D/Analytics` | مؤشرات اللوحات (`Kpi/*Metrics.php`)، السياق، `Metric`/`Unavailable`، الفترات | 12,000 سطر |
| `D/Reporting` | كتالوج التقارير، القوائم المالية، الملفات والتصدير والجدولة | 17,000 سطر |
| `D/Money` | `Money`، الصرف، الدقة، التقويم | 2,000 سطر |
| `D/Tax` | تصنيف الضريبة المسجلة واتساقها | 1,200 سطر |
| `D/Reconciliation` | مطابقة المرآة مع أودو | 1,550 سطر |
| `D/Consolidation` | توحيد قوائم المجموعة والاستبعادات | 7,700 سطر |
| `D/Budgeting` | موازنات مربوطة بسجل المؤشرات، بإصدارات | 2,670 سطر |
| `D/Dashboards` | لوحات قابلة للبناء من السجل | 1,430 سطر |

المداخل: `GET|POST /analytics/query`، `/analytics/metrics`، `/analytics/dimensions`، `/analytics/coverage`، `/analytics/forecast`، `/statistics`، `/dashboards/*`، `/budgets/*`، `/reports/*`، `/exports/*`، `/finance/consolidation/*`، `/tax/*` في `routes/api.php`.

المهام الخلفية: `RunReportExport`، `ReconcileOdooFinancials`، `RunConsolidation`، `RunBooksAudit`، `RunPostSyncPasses`، `ApplyExpenseKinds`.

`docs/KPI_DEFINITIONS.md` في جذر المستودع لا في `backend/`، وهو مطابق للكود في الصيغ التي راجعتها أدناه.

### 2.2 Hub

| الملف | الدور |
|---|---|
| `config/hub.php:219-223` | تعريف أنواع الدخل والمصروف والحالات الميتة |
| `resources/registry/modules/fin.php` | وحدة المستندات المالية (رأس المستند فقط، بلا بنود) |
| `app/Support/Finance/JournalPosting.php` | القيد المتوازن بالملّيمات الصحيحة |
| `app/Support/Finance/FinPayment.php` | تسجيل الدفعة وعكسها، ورصيد البنك، والقيد الآلي |
| `app/Support/Finance/Currency.php` | أسعار الصرف اليدوية والمجموع بعملة الأساس |
| `app/Support/Finance/SalesBoard.php` | لوحة عروض الأسعار وخط الأنابيب |
| `app/Support/Finance/{Quote*,Pricing,Engagements}.php` | العروض والتسعير والارتباطات |
| `app/Support/Insights/CeoBoard.php` | طبقة القرار: بانتظارك، تسربات، تركز، مخاطر، اتجاه |
| `app/Support/Insights/{CompanyHealth,ProjectEconomics,OkrCentre,KpiCentre,AttentionQueue,Recommendations}.php` | الصحة، ربحية المشروع، الأهداف، المؤشرات، ما يحتاج انتباهاً |
| `app/Support/Ai/Kpi/KpiInsights.php` | تفسير انحراف المؤشر واقتراح الهدف (مطفأ افتراضاً) |
| `app/Support/helpers.php` | `hub_money_sum_q` 2912، `hub_fin_sum` 3520، `hub_fin_outstanding` 4269، `hub_kpi_metric` 4381، `hub_kpi_value` 4419، `hub_compare` 5893، `hub_budget_actual` 3003 |
| `app/Support/Ops/Odoo.php:300-366` | قنوات البيع حية من أودو |
| `app/Http/Controllers/Web/{ReportController,CeoController,PerformanceController,CurrencyRateController,KpiController}.php` | الشاشات |

## 3. كيف يعمل محرك Premier

### 3.1 `MetricRegistry` (2573 سطراً)
- خريطة ثابتة: معرّف ← `MetricDefinition`، فيها المصدر، ونوع القيمة، وطريقة الجمع (جمعي، شبه جمعي، غير جمعي، نسبة)، والصلاحية، وتعبير SQL، والأساس الضريبي، واتجاه التحسن.
- المؤشر المضاف هنا يظهر تلقائياً في الإحصاءات والتقارير والتصدير وأدوات الذكاء. هذه هي النقطة التي يجب أن يصير فيها Hub محركاً واحداً.
- النسب والفروق تُحسب من مكوّناتها لكل مجموعة، ولا تُجمع. وصلاحية النسبة تشترط صلاحية كل مكوّن.
- `version()` يدخل في مفتاح المخبأ، ولا يغطي محتوى دوال `stateResolver` (قيد موثق في الكود).

### 3.2 `QueryEngine` (1833 سطراً)
1. استعلام واحد لكل مصدر حقائق، ثم دمج المجموعات ببصمة المفتاح.
2. المال يُجمَّع بـ (العملة، اليوم، الشركة) ثم يُحوَّل: في PostgreSQL عبر `SqlMoneyFold`، أو في PHP عبر `MoneyAggregator::fold`. لا يختلط الطريقان في جواب واحد.
3. صف الإجمالي له استعلام مستقل بلا تجميع، فلا يُحسب بجمع الصفوف المعروضة.
4. الحدود: 20,000 مجموعة للجواب، و100,000 صف للطي. تجاوزها يعيد `result_too_large` ولا يقص بصمت.

### 3.3 الاعتماديات
- **الجداول:** `sales_orders`، `sales_order_items`، `invoices`، `invoice_items`، `invoice_taxes`، `payments`، `accounting_entry_lines`، `products`، `units_of_measure`، `currencies`، `currency_rates`، `companies`، `odoo_connections`، `sync_checkpoints`.
- **نطاق الشركة:** `FactSource` يضيف `whereIn('f.company_id', $context->companyIds)` لكل استعلام. القائمة تقاطع المطلوب مع الممنوح (`D/Access/CompanyContext.php`)، ونطاق النموذج `Models/Scopes/CompanyScope.php` يغلق عند الشك.
- **الصلاحية:** `AnalyticsQuery` يفحص المؤشر ومكوّناته (403)، ثم `DimensionPermissions` (بُعد العميل والطرف المقابل يحتاج `sales.view_customers`).
- **الحداثة:** `WhatWasRead` و`HistoricalCoverage` يقرآن نقاط المزامنة.

### 3.4 الصيغ الدقيقة

| الرقم | الصيغة | الشروط |
|---|---|---|
| مبيعات مؤكدة `revenue` | `SUM(price_subtotal)` من بنود الأوامر | حالة الأمر `sale`/`done`، يوم الأمر بتوقيت الكويت، بلا ضريبة، **بلا مرتجعات** |
| صافي المبيعات المفوترة (بالبند) `invoiced_revenue` | `SUM(price_subtotal * sign)` | مستند عميل مرحّل، `invoice_date`، البنود ذات المنتج فقط |
| صافي المبيعات المفوترة (بالمستند) `invoiced_total` | `SUM(amount_untaxed_signed)` | المستندات المرحّلة، وتشمل `out_receipt` |
| صافي المفوتر في اللوحة `FinanceMetrics::netInvoicedSales` | `SUM(amount_untaxed_signed)` | فواتير وإشعارات دائن فقط، **بلا** `out_receipt` |
| المرتجعات `returned_value` | `SUM(price_subtotal) FILTER (move_type='out_refund')` | رقم موجب، يُطرح مرة واحدة عبر `sign` |
| الضريبة | `SUM(price_tax)` للأوامر، `total_signed − untaxed_signed` للفواتير | مسجلة من أودو، ولا تُطبَّق نسبة أبداً |
| التحصيل `collections` | `SUM(amount)` | دفعات مسواة، واردة، من عميل، غير تحويل داخلي |
| إيراد الدفاتر `ledger_revenue` | `SUM(credit − debit)` | حسابات الدخل المرحّلة |
| الربح الإجمالي (دفاتر) | `ledger_revenue − cost_of_sales` | غير متاح (`no_cost_basis`) إن لم تُرحَّل تكلفة |

**تحويل العملة** (`D/Money/CurrencyConverter.php`): سعر أودو وحدات من العملة لكل وحدة أساس. إلى الأساس قسمة، ومن الأساس ضرب. يؤخذ أحدث سعر لا يتجاوز يوم المستند وعمره 31 يوماً أو أقل، والأولوية لسعر الشركة. إن غاب السعر فالنتيجة `missing_exchange_rate`، ولا يُفترض 1.0 أبداً.

**الفترة المماثلة:**
- «هذا الشهر/الربع/السنة» تقارن بالأيام نفسها من الفترة السابقة، مقصوصة عند نهايتها (`DateRange::previous`).
- غيرها يقارن بالطول نفسه مباشرة قبلها. وهناك أيضاً: السنة الماضية، الشهر، الربع، فترة مخصصة.

**الصفر والمجهول** (`Metric` + `Unavailable`):
- صفر حقيقي: الفترة قُرئت ولا صفوف فيها.
- `never_synced`: لم تُقرأ البيانات بعد. `before_coverage`: قبل بداية التاريخ المستورد.
- `no_activity`: نسبة مقامها صفر. من 0 إلى رقم موجب = `new_activity` لا «100%».
- حالة ثالثة «تقدير» ترافق الرقم وتنتقل إلى كل ما يُشتق منه.

**المساهمة في التغير** (`ComparisonEngine::shareOfChange`): `(تغير المجموعة × 100) ÷ التغير الكلي`، بمنزلة عشرية واحدة. تُحجب للمؤشرات غير الجمعية، وعند تغير كلي صفري. المجموعة التي اختفت في الفترة الحالية تبقى ظاهرة (`present_in`).

## 4. الاسم واحد والمعنى مختلف

| الكلمة | في Hub | في Premier | الفرق |
|---|---|---|---|
| الإيراد | `SUM(total)` لنوعي «فاتورة مبيعات» **و«دفعة واردة»**، غير ملغاة ولا مسودة | `invoiced_total` صافي مفوتر، و`ledger_revenue` دفتري، و`collections` نقدي: ثلاثة أرقام منفصلة | Hub يخلط المفوتر بالنقد، شامل الضريبة، بلا نوع مرتجع |
| المبيعات | عروض مقبولة/محوّلة (`SalesBoard`) | أوامر مؤكدة | عرض مقابل أمر |
| الربح / صافي الشهر | أنواع الدخل − أنواع المصروف من المستندات | دخل الدفتر − مصروفه | مستندات بالضريبة مقابل استحقاق محاسبي |
| الهامش | متوسط هوامش العروض؛ وفي الأداء (دخل − مصروف)/دخل | الربح ÷ الإيراد من المجاميع | متوسط نسب مقابل نسبة مجاميع |
| الإيراد المتكرر | `hub_mrr` من الخدمات، و`quotes.mrr` للعروض | اشتراكات أودو الفعالة | ثلاثة مصادر |
| المستحق لنا | `total − paid` الآن | المتبقي حسب التسويات في تاريخ محدد | لا تاريخ سابق في Hub |
| إيراد القيد الآلي | يُرحَّل **عند القبض** بكامل المبلغ | يُرحَّل عند الفاتورة | نقدي مقابل استحقاق |
| مبيعات القناة | `amount_total` شامل الضريبة، بلا فترة وبلا مرتجعات | فريق المبيعات على بنود الأوامر، صافي الضريبة | راجع §5 |
| النمو | نسبة صحيحة مقسومة على القيمة المطلقة للأساس | تُحجب لأساس سالب، وبالنقاط للنسب | نتائج مختلفة للأساس السالب |
| KPI | عدد/مجموع/متوسط أي عمود رقمي | مؤشر معرّف في السجل | مرن بلا وحدة مقابل مقيد بمعنى |
| الموازنة الفعلية | مصروف مستندات بلا تحويل عملة | مؤشر من السجل بأساس تاريخ | راجع العيب H9 |

## 5. أصغر مجموعة مغلقة: مبيعات شركة مقابل فترة مماثلة

الإغلاق الآلي لمراجع الأصناف من `ComparisonEngine` و`AnalyticsQuery` بلا قص يجر 1,545 ملفاً. بقص النماذج والصلاحيات والأعمال و`Told` والضريبة والحداثة يبقى 95 ملفاً (21,000 سطر). ومنها نحو 38 يجرها `WhatWasRead` ← `Sync/MapperRegistry` ← كل المحولات. باستبدال هذه الوصلة بواجهة صغيرة تبقى **نواة من نحو 50 ملفاً**:

- `D/Money/`: `Money`، `MoneySum`، `CurrencyConverter`، `CurrencyPrecision`، `ExchangeRates` والاستثناءان. (`DatabaseConversion`، `RateCalendar` و`SqlMoneyFold` لا تُنقل: PostgreSQL فقط.)
- `D/Analytics/Support/`: `Metric`، `Unavailable`، `DateRange`، `BusinessTime`، `AnswerUnits`، `CommercialBasis`، `OrderLineBasis`، `UnitBasis`، `UnitKinds`، `ProductUnit`، `ExpenseBasis`.
- `D/Analytics/Kpi/`: `MetricContext`، `MoneyAggregator`، `GoodsWithoutCost`، `CompaniesOfTheCenter`، وواجهة بدل `WhatWasRead`.
- `D/Intelligence/`: `QueryEngine`، `ComparisonEngine`، `ComparisonMode`، `Delta`، `AnalyticsQuery`، `Aggregation`، `ValueType`، `Grain`، `QueryResult`، `ResultRow`، `InvalidAnalyticsQuery`، `MetricDefinition`، `DimensionDefinition`، `TaxPresentation`، `TaxBase`، `CustomerKind`، `HistoricalCoverage`، وأجزاء من `MetricRegistry`، `DimensionRegistry`، `FactSource`.
- `D/Support/`: `ReadOnce`، `DataVersion`، `LastCounted`، `Figures`، `PeriodName`.
- تُستبدل: `D/Access/{AuthorityCeiling,CompanyContext,DimensionPermissions,Permissions}` بمحوّل واحد فوق `hub_can` و`hub_scope` و`hub_field_mode`.
- الجداول: الأوامر والفواتير وبنودهما، المنتجات والوحدات، العملات وأسعارها، نقاط المزامنة، وربط شركة أودو بشركة Hub.

**التفصيل بالمنتج** جاهز على الأساسين: بنود الأوامر وبنود الفواتير.

**التفصيل بالقناة** له ثلاثة مصادر، ولا واحد منها يغطي كل شيء:

| المصدر | ما يتوفر اليوم | النقص |
|---|---|---|
| فريق المبيعات في أودو | بُعد `sales_team` على **بنود الأوامر** (`DimensionRegistry.php:449`) | غير معرّف على بنود الفواتير، فلا قناة لصافي المفوتر |
| تعريف Hub | `Odoo::channelStats`: فريق، وسم، موقع، دفتر، لكل مشروع | حي بلا فترة ولا منتج؛ والوسم والموقع لا يستوردهما `SalesOrderMapper` |
| تغذية المتاجر | `store_channel` (`Told/ToldDimensions.php:111`) | تحتاج جداول `fabric_*` ونطاقها، وهي «مطلوب» لا «مفوتر» |

المقترح: جدول ربط قنوات في Hub (اتصال، طريقة، معرّف أودو ← قناة)، وأول نسخة على أساس **الأوامر المؤكدة** حيث المنتج والقناة متاحان معاً. ثم يُضاف الفريق والدفتر إلى رأس الفاتورة ليصير الجواب على صافي المفوتر.

## 6. عيوب وجدتها

درجة الثقة: **مؤكد** = يظهر من نص الكود. **مشروط** = يقع عند بيانات معينة ذُكرت. لم يُشغَّل شيء لإثباتها.

### 6.1 Hub

| # | الموضع | العيب | الثقة |
|---|---|---|---|
| H1 | `config/hub.php:220-221` | الفاتورة والدفعة كلتاهما دخل (ومثلها المصروف). من سجّل فاتورة ثم مستند «دفعة واردة» لها عُدّ البيع مرتين في كل لوحة. زر «دفع» لا ينشئ مستنداً، فلا يسبب ذلك وحده | مشروط |
| H2 | `CeoController.php:50,86` | `SUM(total)` بلا تحويل عملة، بينما `ReportController.php:36` يحوّل: رقمان لشهر واحد | مشروط بتعدد العملات |
| H3 | `ReportController.php:37,53` | يأخذ `['total']` ويترك العملة. شهر كله بعملة أجنبية يُعرض ويُقارن كأنه بالأساس (`Currency::sum` لا يحوّل العملة الواحدة) | مشروط |
| H4 | `fin.php:131` و`purchases.php:25` | «د.ك» و«KWD» خياران، ويقارنهما `Currency::rate` كنصين: الدينار نفسه يصير عملتين «مخلوطتين» بلا سعر. و«ريال» لا يحدد أي ريال | مؤكد |
| H5 | `CeoBoard.php:300-324`، `PerformanceController.php:61-67` | شهر جارٍ ناقص يُقارن بشهر سابق كامل، فيظهر هبوط كاذب أول الشهر | مؤكد |
| H6 | `CompanyHealth.php:42-48` | «المستحق المتأخر» بلا فلتر نوع، ففواتير الموردين تدخل فيه. والأرقام على مستوى المجموعة بلا نطاق ولا عملة | مؤكد |
| H7 | `CeoController.php:118`، `ReportController.php:58` | قائمتا غير المسدد بلا فلتر نوع، بينما بطاقة CEO صُحّحت (سطر 63) | مؤكد |
| H8 | `helpers.php:4275` | `whereNotIn('state')` يسقط المستند بلا حالة، عكس قاعدة `hub_fin_not_dead` | مؤكد |
| H9 | `helpers.php:3014` | مصروف الموازنة مجموع خام بلا عملة، ويجمع «فاتورة مشتريات» مع «دفعة صادرة» | مشروط |
| H10 | `helpers.php:4381-4440` | KPI: مجموع عملات مختلطة بلا علامة، ومجموع بلا صفوف = 0، وتقريب لمنزلتين يفقد الفلس | مؤكد |
| H11 | `FinPayment.php:234` | القيد الآلي مؤرخ باليوم لا بـ`payDate`: دفعة مؤرخة بالشهر الماضي تقع في الشهر الحالي | مؤكد |
| H12 | `FinPayment.php:216-250` | القيد لا يفصل الضريبة ولا يحمل عملة: مبلغ بالدولار يُرحَّل رقماً بلا وحدة | مؤكد |
| H13 | `FinPayment.php:154,204` | سجل التدقيق يطبع المبلغ بمنزلتين، والدينار بثلاث | مؤكد |
| H14 | `Currency.php:78-105` | لا حد لعمر السعر: سعر قديم جداً يُستعمل بصمت | مؤكد |
| H15 | `SalesBoard.php:149-158` | قيم العملاء تُجمع بلا عملة، وترجيحها عائم | مؤكد |
| H16 | `Odoo.php:334-360` | مبيعات القناة بلا فترة، شاملة الضريبة، بلا مرتجعات، وتجمع عملات الأوامر | مؤكد |

### 6.2 Premier

| # | الموضع | العيب | الثقة |
|---|---|---|---|
| P1 | `FactSource.php:531,539` مقابل `FinanceMetrics.php:76` | السجل يعدّ `out_receipt` واللوحة تستبعده. منشأة تصدر إيصالات ترى رقمين لـ«المفوتر» | مشروط، وفي الكود تعليق يقر بالفرق |
| P2 | `Sync/Mappers/InvoiceLineMapper.php:268` | بنود الفاتورة بلا منتج لا تُستورد، فمجموع التفصيل بالمنتج قد يقل عن `invoiced_total` بلا بند «غير مصنف» | مشروط |
| P3 | `ComparisonEngine::emptyLike` و`QueryEngine.php:1504` | حارس التغطية على محور الزمن فقط. فترة مقارنة أقدم من التاريخ المستورد تعطي صفراً ثم «نشاط جديد» أثناء الاستيراد الأول | مشروط |
| P4 | `ComparisonMode.php:72` | `subYear()` بلا `NoOverflow`: 29 فبراير يصير 1 مارس | مستنتج من سلوك Carbon |
| P5 | `InvoiceLineMapper.php:163`، `InvoiceTaxMapper.php:127`، `PurchaseOrderLineMapper.php:88` | عملة غائبة تُكتب `KWD` صلبة، والمحولات الأخرى تقرأ الإعداد | مؤكد |
| P6 | `AnalyticsQuery.php:661` | `page()` لا يمرر وحدة المنتج، فقد تتغير الوحدة بين الصفحات | كامن |

### 6.3 الحساب العائم للمال
- **Hub:** موجود في صلب المال: `FinPayment.php:115-141,170-191`، `Currency.php:65,89,107-146`، `Engagements.php:34-83`، `SalesBoard.php:50-56,98,155`، `Pricing.php:84-133`، `QuoteActions.php:38-45`، `ProjectEconomics.php:109-165`، و`helpers.php` (`hub_fin_sum`، `hub_kpi_*`، `hub_money_*`)، `Odoo.php:255,350`. الاستثناء السليم: `JournalPosting::mills` يحسب بأعداد صحيحة من النص.
- **Premier:** لا حساب مال عائم وجدته في النطاق. الاستعمالات العائمة للترتيب أو فحص الإشارة أو نسب العرض، مثل `Tax/TaxClassification.php:83`. والأعمدة `numeric`.

## 7. قرارات تحتاج المالك

1. **أي رقم اسمه «الإيراد»؟** المقترح: صافي المفوتر قبل الضريبة، وبجانبه بأسمائها: الأوامر، النقد المحصل، إيراد الدفاتر.
2. **الإيصالات (`out_receipt`)** داخل صافي المبيعات أم خارجه؟ المقترح: خارجه كما في لوحة Premier، مع سطر يذكر قيمتها.
3. **مصدر الحقيقة** لشركة مربوطة بأودو: أودو أم مستندات Hub؟ المقترح: مصدر واحد معلن لكل شركة، ولا يُجمعان أبداً.
4. **تعريف القناة:** فريق، وسم، موقع، دفتر، أم متجر؟ ومن يملك جدول الربط.
5. **عملة العرض والأسعار:** رمز ISO بدل النص العربي، ومصدر السعر (أودو أو يدوي)، وحد العمر 31 يوماً. هذا قد يحوّل أرقاماً ظاهرة اليوم إلى «سعر ناقص».
6. **القيد الآلي:** نقدي كما هو أم استحقاق؟ التغيير يمس الدفاتر، فلا يُعمل دون محاسب.
7. **أسماء الجداول:** في النطاق تتصادم `companies`، `products`، `currency_rates`، `budgets`، `dashboards`، `odoo_connections`، `users` (وخارجه `tasks`، `approvals`، `roles`، `ai_budgets`، `ai_models`، `ai_providers`). المقترح: بادئة موحدة لجداول المرآة وجدول ربط، بلا لمس جداول Hub.

## 8. ترتيب النقل المقترح

**الدفعة 1 — النواة الصافية (بلا قاعدة بيانات)**
- الملفات: `Money`، `MoneySum`، `CurrencyPrecision`، `CurrencyConverter` بواجهة أسعار، `Metric`، `Unavailable`، `DateRange`، `BusinessTime` (جزء PHP)، `ComparisonMode`، `Delta`، `Aggregation`، `ValueType`، وخريطة «نص العملة ← ISO».
- الاختبارات: `tests/Unit/Money/{MoneyTest,CurrencyConverterTest}.php`، `tests/Unit/Analytics/DateRangeTest.php`، `tests/Feature/Intelligence/ChangeSemanticsTest.php`.
- المانع: `const` بأنواع (PHP 8.3) في `CurrencyConverter`؛ إضافة `brick/math` صراحة (0.14.8 موجودة ضمناً وفيها `HalfUp`، وPremier مقفول على 1.0.0). يُصلح P4 هنا.

**الدفعة 2 — الجداول والربط**
- جداول المرآة ببادئة، وربط شركة أودو بشركة Hub، ونقاط المزامنة، وجدول القنوات.
- التبعية: فريق مزامنة أودو. المانع: القرارات 3 و4 و7، ومفاتيح رقمية مقابل UUID.

**الدفعة 3 — المحرك**
- `MetricRegistry`/`DimensionRegistry`/`FactSource` (بيع وفواتير فقط)، `QueryEngine` بطي PHP وحده، ومحوّل الصلاحيات.
- المانع: SQL خاص بـPostgreSQL يعاد كتابته للمحركين: `FILTER (WHERE)` (37 موضعاً في `MetricRegistry`) ← `SUM(CASE WHEN)`، و`::date`، `date_trunc`، `AT TIME ZONE`، `STRING_AGG`، `bool_and`، `COUNT(DISTINCT (a,b))`. الدالتان `array_any`/`array_all` متاحتان عبر polyfill الموجود. النوع الثابت في `FactSource` يُحذف.
- في SQLite مجموع الأعمدة العشرية عائم: يُحسم في هذه الدفعة (أعداد صحيحة أو جمع في PHP) وإلا اختلف المحركان.

**الدفعة 4 — السؤال الأول كاملاً**
- `ComparisonEngine` + شاشة + نقطة قراءة للجوال + أداة للذكاء المركزي، بالمنتج ثم القناة. يُصلح P2 (سطر «بلا منتج») وP3.

**الدفعة 5 — توحيد أرقام Hub**
- لوحات CEO والتقرير المالي والأداء والصحة وKPI تقرأ من السجل بأسماء صادقة. تُعالج H1–H10. كل رقم يتغير يُذكر للمالك قبل النشر مع القيمتين.

**الدفعة 6 — التقارير والموازنات**
- القوائم المالية، كتالوج التقارير، التصدير والجدولة، الموازنات بالإصدارات، المطابقة مع أودو. المانع: `openspout` ومولّد PDF مختلفان عن Hub.

**الدفعة 7 — المتقدم**
- التوقع، النقد، ABC، RFM، الملاحظات، المحاكاة، تدقيق الدفاتر، التوحيد.

عيبا الكتابة H11 وH13 في Hub مستقلان عن الدمج ويمكن إصلاحهما فوراً.

## 9. ما لم أتحقق منه
- لم يُشغَّل اختبار. حالة `tested` في المصفوفة تعني وجود اختبار للقدرة في اللقطة، لا أنه شُغّل.
- `Consolidation` و`Budgeting` و`Dashboards` و`Reporting/Files` قُرئت بنيتها ومداخلها، لا كل أسطرها.
- لم أفحص بيانات حقيقية، فأثر العيوب المشروطة على أرقام المالك غير معروف.
