# جرد 05 — الاستراتيجية والمؤسسة والأعمال والقوة الذكية والقانون

> المصدر `/tmp/w/premier-src` لقطة `bcbd06372` (قراءة فقط) · الوجهة Hub v2.635.0. مسارات Premier نسبة إلى `backend/app/Domain/`.
> قيس بـ`find`/`wc` وتحليل `use` في الملفات. لم تشغل أي حزمة اختبارات في أي من المشروعين.
> الجدول المرافق: `../matrix/05.tsv` (100 قدرة، `E-001` إلى `E-100`).

## 1. الخلاصة

1. **الحجم الفعلي نحو 375 ألف سطر** (لا 390): قانون 201,762 · قوة ذكية 53,197 · مؤسسة 58,045 · استراتيجية 53,880 · أعمال 7,753. منها كود بلا تعليق ولا فراغ نحو 245 ألفا. يضاف خارج المجلدات: طبقة HTTP نحو 79 ألفا، واختبارات نحو 265 ألفا، وواجهات Vue/JS نحو 167 ألفا.
2. **لا يصلح النسخ مجلدا مجلدا.** القانون دورة اعتماد واحدة من 32 مجلدا (195 ألف سطر)، ومثلها المؤسسة (19 مجلدا، 50 ألفا)، والقوة الذكية (20 مجلدا، 53 ألفا)، والاستراتيجية (18 مجلدا، 46 ألفا). أي مدخل إلى القانون يجر 241 ملفا و60 ألف سطر على الأقل.
3. **القانون كله كود لا بيانات.** لا نسبة ولا موعد ولا نص قانون فيه؛ ما وجد قائمة أماكن فارغة (`Legal/Packs/FirstPlaces.php`) وتجمعات جغرافية (`Legal/Modules/Records/Places.php`). المنفعة لا تبدأ قبل أن يكتب مختص مؤهل القواعد ويعتمدها شخص ثان. البيانات المرجعية الحقيقية الوحيدة: `backend/resources/workforce` (2,919 سطرا: 53 دورا وطرق عمل ومهارات).
4. **Premier أقوى** في: القرارات بنتائجها، الأدلة، الالتزامات النظامية، تعرض المخاطر، الإجراءات بنسخ، شروط العقود الرقمية، حوكمة الموظف الذكي، الموافقة ببصمة المحتوى. **Hub أقوى** في: الموارد البشرية والرواتب والإجازات والحضور، العهد والجرد وترحيل المخزون والمشتريات، التوقيع الإلكتروني وقوالب العقود، قراءة OKR الآلية، المهام والمشاريع، العربية والجوال.
5. **التوصية:** إعادة كتابة رفيعة خلف منافذ على سكة سجل الوحدات، لا نقل المجلدات. من 100 قدرة: 38 نقل، 37 جمع، 23 تبقى لـHub، 1 تعارض ينتظر المالك، 1 مرفوضة.

## 2. خريطة Premier بالمجلدات

«داخل الدورة» = يعتمد على مجلدات تعتمد عليه، فلا يرفع وحده. الأسطر بعدد الأسطر في كل ملف، ومجموعها أكبر من `wc` بأقل من 1٪. النجمة = عائلة جداول. كل ما يلي كود، والبيانات المضمنة مذكورة حيث وجدت.

### 2.1 الاستراتيجية `Strategy` (103 جداول، 135 ملف اختبار)

| المجلد | الأسطر | الغرض | الجداول | الاستقلال |
|---|---|---|---|---|
| `(root)` | 247 | كلمات الثقة وحال القول | — | خارج الدورة |
| `Approval` | 370 | عرض موافقات المركز على البوابة المشتركة | approvals | داخل الدورة |
| `Board` | 4,163 | القرارات بنسخ وخطوات، مجلس الآراء، النتائج والمعايرة والدروس | strategy_decisions(+versions/steps) board_* outcomes calibrations lessons | يرفع خلف منافذ |
| `Center` | 1,023 | تشغيل المركز لكل شركة وصندوق الوارد | strategy_companies inbox_marks | داخل الدورة |
| `Chances` | 3,732 | الفرص ومراحلها وأوراق الجدوى المنسوخة | strategy_opportunities* papers paper_versions | خارج الدورة |
| `Contracts` | 899 | واجهات PHP بين الأجزاء (لا عقود قانونية) | — | داخل الدورة |
| `Discovery` | 2,977 | تشغيلات بحث الويب وما وجد وما استبعد | strategy_research_runs/steps/exclusions | داخل الدورة |
| `Evidence` | 525 | دفتر الأدلة: مصدر وتاريخ ومشاهدة لكل قول | strategy_evidence(+links/sightings) | **يرفع وحده** |
| `Figures` | 775 | الباب الوحيد إلى أرقام الشركة من Intelligence | — | داخل الدورة |
| `Group` | 2,368 | مقارنات بين الشركات وخيارات رأس المال | strategy_group_views* capital_options/ties | خارج الدورة |
| `Guard` | 5,556 | حراس وحوادث وخطط علاج وتوقعات | strategy_guardians* incidents* remedies forecasts | داخل الدورة |
| `Markets` | 3,609 | الأسواق وحقائقها وفجواتها وأوراق الدخول والشركاء | strategy_markets market_facts/gaps/entries* partners | داخل الدورة |
| `Office` | 2,687 | الموجز التنفيذي والاجتماعات | strategy_briefs brief_marks meetings | داخل الدورة |
| `Officer` | 1,764 | مسؤول استراتيجية ذكي بتفويض وجولات | strategy_officer_mandates/runs/steps | خارج الدورة |
| `Parties` | 1,151 | دفتر الأطراف الخارجية العامة | strategy_parties party_roles | داخل الدورة |
| `Planning` | 4,255 | الخطط والأهداف والنتائج والمبادرات والتحليلات | strategy_plans* objectives key_results initiatives analyses | يرفع خلف منافذ |
| `Ports` | 1,440 | فحص كلام النموذج وأرقامه قبل عرضه | — | داخل الدورة |
| `Presence` | 4,487 | المواقع والقنوات والذكر والسمعة | strategy_presence_* site_checks mentions scores | داخل الدورة |
| `Profile` | 4,713 | حقائق الشركة وعلاماتها وعروضها وأصولها | strategy_profile_* brands offers assets | داخل الدورة |
| `Rivals` | 4,816 | المنافسون وأصنافهم وأسعارهم وتوقعاتهم | strategy_rivals rival_* item_matches | داخل الدورة |
| `Scoring` | 673 | نماذج درجات موزونة بنسخ | strategy_score_models score_proposals | **يرفع وحده** |
| `Spend` | 481 | ميزانيات البحث | ai_budgets | خارج الدورة |
| `Watching` | 1,548 | قوائم المراقبة وتغيراتها | strategy_watchlists watch_items watch_changes | داخل الدورة |
| `Work` | 65 | أنواع المهام الاستراتيجية | tasks | خارج الدورة |

الاعتماد: Intelligence (الأرقام) وResearch (الويب) وAnalytics. أصغر ما يرفع فعلا: `Scoring` مع تبعياته 16 ملفا/1,329 سطرا، `Evidence` 20/1,927، `Planning` 54/5,321، `Board` 65/6,112.

### 2.2 المؤسسة `Enterprise` (34 جدولا، 232 ملف اختبار)

| المجلد | الأسطر | الغرض | الجداول | الاستقلال |
|---|---|---|---|---|
| `Assurance` | 1,460 | مال ناقص وتسربات | enterprise_leaks | داخل الدورة |
| `Center` | 478 | مفتاح المركز ومجالاته | enterprise_switches | داخل الدورة |
| `Commerce` | 2,234 | هامش الطلب والمنتج وقواعد الأسعار | enterprise_price_rules | داخل الدورة |
| `Connecting` | 964 | شاشات الأنظمة الموصولة والباني (فوق Connect) | — | داخل الدورة |
| `Continuity` | 1,875 | ما تعتمد عليه الشركة وخطط التعافي والتمارين | enterprise_essentials dependencies recovery_plans* exercises | خارج الدورة |
| `Contracts` | 322 | واجهات PHP | — | داخل الدورة |
| `Guard` | 2,217 | أسئلة حراس المؤسسة | — | خارج الدورة |
| `Marketing` | 4,806 | الحملات والتجارب والمواسم | enterprise_experiments creative_themes | داخل الدورة |
| `Metrics` | 721 | قاموس مؤشرات المؤسسة | — | داخل الدورة |
| `Operations` | 4,697 | تنقيب العمليات والأهداف والفرضيات والهدر | enterprise_processes process_looks targets hypotheses | داخل الدورة |
| `Planning` | 3,063 | ميزانيات منسوخة وتوقعات والتزامات | budget_versions* budget_outlooks* | داخل الدورة |
| `Procedures` | 1,143 | إجراءات عمل بنسخ واعتماد شخص ثان | enterprise_procedures procedure_versions | خارج الدورة |
| `Reconciled` | 524 | حالات المطابقة (فوق Fabric) | fabric_cases | خارج الدورة |
| `Search` | 60 | بحث المركز | — | خارج الدورة |
| `Supply` | 5,792 | المخزون والشحنات والموردون تحليليا | enterprise_supply_rules stock_looks | داخل الدورة |
| `Technology` | 4,700 | كلفة السحابة والرخص والمشاريع | enterprise_cost_rules project_plans* | داخل الدورة |
| `Terms` | 3,078 | شروط العقود الرقمية ومقارنتها بما جرى | enterprise_terms term_prices term_credits | خارج الدورة |
| `Things` | 1,504 | نظرة 360 على طلب أو دفعة أو منتج | — | داخل الدورة |
| `Tower` | 4,466 | صحة المؤسسة والتنبيهات والأولويات | — | داخل الدورة |
| `Treasury` | 3,655 | المركز النقدي والقيود على النقد | enterprise_restrictions movement_words account_journals | داخل الدورة |
| `Trust` | 1,816 | مدى الثقة بالرقم وأصله | — | داخل الدورة |
| `Value` | 2,157 | التحسينات والقيمة المتحققة فعلا | enterprise_improvements* values | داخل الدورة |
| `Views` | 3,066 | محرك عرض واحد وتصدير | — | داخل الدورة |
| `WhatIf` | 3,330 | سيناريوهات وتوقعات | what_if_scenarios enterprise_forecasts | داخل الدورة |
| `Written` | 484 | آلية «مسودة ثم نافذ» المشتركة | — | داخل الدورة |

الاعتماد: Intelligence هو الأثقل (Guard وWhatIf في 81 موضعا لكل منهما) ثم Fabric وConnect ومرآة أودو. بلا هذه الأربعة تكون الشاشات فارغة.

### 2.3 الأعمال `Business`

| المجلد | الأسطر | الغرض | الجداول | الاستقلال |
|---|---|---|---|---|
| `(root)` | 3,357 | بحث شامل، أدوار حسابات، تصنيف إيراد ومصروف، وثائق مرتبطة (232 سطرا قوائم) | account_roles expense/revenue_account_categories | يتبع مرآة أودو |
| `ExpenseKinds` | 361 | أنواع المصروف | expense_kind_classifications | يتبع مرآة أودو |
| `Practice` | 28 | علامة الدفاتر المخترعة | — | يتبع مرآة أودو |
| `Profiles` | 1,091 | أنشطة الشركة | company_business_activities | يتبع مرآة أودو |
| `Subscriptions` | 2,946 | إيراد اشتراكات الزبائن من طلبات أودو (MRR، أفواج، تجديد) | subscription_plans subscription_observations* | يتبع مرآة أودو |

كلها قراءة من مرآة أودو. مكانها دفعة المالية والمرآة (الفريق المالي)، لا هذه.

### 2.4 القوة الذكية `Workforce` (62 جدولا، 176 ملف اختبار)

| المجلد | الأسطر | الغرض | الجداول | الاستقلال |
|---|---|---|---|---|
| `(root)` | 188 | Actor وActingFor وWho: من الفاعل وعمن ينوب | — | خارج الدورة |
| `Academy` | 5,060 | تدريب الموظف الذكي واختباره | workforce_curricula exercises trials lessons materials | داخل الدورة |
| `Contracts` | 700 | واجهات PHP | — | داخل الدورة |
| `Costs` | 2,510 | محافظ وميزانيات ودفتر كلفة | workforce_budgets purses cost_shares paid_answers | داخل الدورة |
| `Events` | 191 | دفتر أحداث المكتب | workforce_events | خارج الدورة |
| `Governance` | 3,071 | الأفعال والمحكم والمنح والسياسات والإيقاف | workforce_policies grants holds | داخل الدورة |
| `Knowledge` | 2,601 | ذاكرة ذات نطاق وسريان | workforce_knowledge* preferences public_knowledge | داخل الدورة |
| `Missing` | 454 | تنفيذ فارغ لأجزاء مطفأة | — | داخل الدورة |
| `Office` | 5,577 | مكتب ثلاثي الأبعاد: مقاعد وغرف | workforce_layouts room_sets seats | داخل الدورة |
| `Offices` | 877 | سياق المكتب وعزله | workforce_offices office_members | داخل الدورة |
| `Orders` | 3,232 | أوامر العمل فوق لوحة المهام الواحدة | workforce_orders order_aims/notes/needs tasks | داخل الدورة |
| `Plans` | 3,034 | مشاريع وكبير مخططين ذكي | workforce_projects plans plan_steps | داخل الدورة |
| `Quality` | 4,660 | مراجعة مستقلة ومقاييس | workforce_reviews checks measures quality_rules | داخل الدورة |
| `Recovery` | 462 | إنذار الكلفة والدوران والعمل العالق | — | داخل الدورة |
| `Rhythm` | 2,173 | جداول ومشغلات | workforce_schedules heard | داخل الدورة |
| `Search` | 108 | بحث المكتب | — | داخل الدورة |
| `Skills` | 5,143 | سجل المهارات والباب الوحيد لها | workforce_skills skill_uses | داخل الدورة |
| `Staff` | 4,143 | الموظفون والتعيينات والنسخ والأشخاص والأقسام | workforce_employees deployments deployment_versions people departments | داخل الدورة |
| `Studio` | 1,955 | باني الموظف والقوالب | workforce_templates* staffing_proposals | داخل الدورة |
| `Talk` | 3,266 | رسائل واجتماعات ومحاضر | workforce_messages meetings meeting_items | داخل الدورة |
| `Tower` | 741 | أعداد المكتب ونهاية اليوم | — | داخل الدورة |
| `Work` | 3,528 | تشغيل خطوة بخطوة ونتائج وملفات | workforce_runs run_steps deliverables | داخل الدورة |

الاعتماد: Ai، ثم Legal عبر `Legal/Work/TaskBoard.php` وحده تقريبا. هذا الملف لوحة مهام عامة لكنه يستورد 25 نموذجا قانونيا، فيجر القانون كله خلف أي أمر عمل (386 ملفا/75,898 سطرا لتشغيل واحد).

### 2.5 القانون `Legal` (142 جدول `legal_*` عدا `compliance_*` و`product_*`، 396 ملف اختبار)

| المجلد | الأسطر | الغرض | الجداول | الاستقلال |
|---|---|---|---|---|
| `(root)` | 8,532 | سجلات الكيان والبلد والقاعدة والمصدر وبرج التحكم | legal_entities legal_rules legal_sources legal_authorities | داخل الدورة |
| `Advisers` | 2,265 | مستشارون خارجيون وما كتبوه | adviser_assignments legal_advice_notes advisor_standings | خارج الدورة |
| `Audit` | 4,011 | تدقيق تاريخي للدفاتر | legal_audit_runs/periods/findings | داخل الدورة |
| `Books` | 2,762 | دفاتر شركة ليست على أودو | legal_book_* legal_accounting_entries | داخل الدورة |
| `Calendar` | 2,952 | تقويم وعطل وأيام عمل | legal_holidays holiday_years | داخل الدورة |
| `Capabilities` | 1,690 | سجل القدرات ومفاتيحها وحال كل بلد | legal_module_decisions entity_module_switches | داخل الدورة |
| `Cases` | 1,374 | القضايا | legal_cases case_changes case_risks | خارج الدورة |
| `Closing` | 7,337 | إقفال الفترة بالتوقيع | legal_closing_* | داخل الدورة |
| `CrossBorder` | 7,649 | بين الشركات واستقطاع ومعاهدات وتسعير تحويل | intercompany_* related_parties tax_treaties transfer_pricing_* | داخل الدورة |
| `DataRooms` | 1,185 | غرف بيانات قانونية بسحب | legal_data_rooms data_room_documents/links | خارج الدورة |
| `Derived` | 6,480 | أرقام مشتقة وحدود تجاوز | — | داخل الدورة |
| `Discovery` | 2,001 | البحث عن مصادر القانون | legal_discoveries research_errands host_rules | داخل الدورة |
| `Documents` | 11,346 | وثائق ومراسلات ونصوص عقود وقراءتها | legal_documents* correspondence* contract_texts | داخل الدورة |
| `Exchange` | 577 | أسعار صرف منشورة | legal_exchange_rates rate_lists | خارج الدورة |
| `Expansion` | 5,504 | دراسات التوسع | expansion_studies expansion_facts | داخل الدورة |
| `Fetch` | 1,278 | جلب نص المصدر | legal_source_searches source_finds | داخل الدورة |
| `Filings` | 7,918 | إقرارات ونماذج وتقديم | legal_filings filing_submissions taxonomies | داخل الدورة |
| `Governance` | 5,204 | محاضر وأرباح وفتح بنوك وتعاقب | legal_governance_acts dividend_payments lifecycle_cases | داخل الدورة |
| `Guardrails` | 5,082 | بوابة سياسات قبل الفعل | legal_guardrail_policies/decisions/releases | داخل الدورة |
| `Industries` | 745 | القطاع وما يلزمه | — | داخل الدورة |
| `Intake` | 1,048 | استيراد سجلات من ملف | — | خارج الدورة |
| `Modules` | 16,449 | وحدات امتثال: عملاء وعقوبات وجمارك وعمل وتأمين وخصوصية | compliance_* sanctions_* | داخل الدورة |
| `Monitoring` | 5,568 | رصد تغير القانون وأثره | legal_source_changes change_impacts monitoring_runs | داخل الدورة |
| `Obligations` | 8,702 | محرك الالتزامات وسجلها | legal_obligations obligation_contributions/escalations | داخل الدورة |
| `Officer` | 2,770 | مسؤول قانوني ذكي وفهرس استقلاله | legal_officer_mandates/runs/proposals | داخل الدورة |
| `Outward` | 1,100 | الباب الوحيد للخارج | legal_outward_attempts/outcomes | داخل الدورة |
| `Packs` | 4,459 | حزم البلدان (فارغة) وبحث القواعد | country_packs* legal_rule_research_* | داخل الدورة |
| `Products` | 6,834 | امتثال المنتج والاستدعاء | product_compliance_* product_recalls* product_labels | داخل الدورة |
| `Profile` | 5,191 | حقائق مؤرخة وتسجيلات وفروع | legal_entity_facts establishments registrations | داخل الدورة |
| `Registry` | 249 | مفاتيح وحدات الامتثال | legal_module_switches | خارج الدورة |
| `Restore` | 725 | استعادة كيان محذوف | — | خارج الدورة |
| `Risk` | 5,314 | سجل المخاطر والتعرض والغرامات | legal_risks risk_changes penalty_estimates | داخل الدورة |
| `Rules` | 9,375 | لغة القواعد ومقيمها | — | داخل الدورة |
| `Simulation` | 12,894 | محاكاة تغير قانون أو قرار | legal_rule_versions | داخل الدورة |
| `Status` | 3,255 | حال الالتزام وأدلته وتجاوزه | legal_obligation_evidence/evaluations/overrides | داخل الدورة |
| `Tax` | 20,703 | أرصدة ومخصصات وتسويات ومطالبات | legal_tax_* | داخل الدورة |
| `Tower` | 4,047 | أرقام برج التحكم | — | داخل الدورة |
| `Work` | 3,118 | TaskBoard: الكاتب الوحيد لجدول المهام | tasks legal_standing_tasks | داخل الدورة |
| `Workspace` | 5,050 | أدوات قراءة قانونية للذكاء | — | داخل الدورة |

الاعتماد: Access وApprovals وAnalytics وMoney وSupport. لا يعتمد على Ai ولا Intelligence ولا Odoo مباشرة.

## 3. خريطة Hub المقابلة

| المجال | الوحدات في `resources/registry/modules/` | الكود | مع Premier |
|---|---|---|---|
| القرارات | `decisions` `meetings` | `app/Support/Insights/CeoBoard.php` | يجمع: Premier أقوى |
| الأهداف | `okrs` `krs` | `app/Support/Insights/OkrCentre.php` | يجمع: Hub يقود الشاشة |
| المخاطر والمشاكل | `issues` (`kind` = مشكلة/خطر) | `CeoController` | يجمع: Premier أقوى في التعرض والإغلاق |
| الامتثال | `compliance` | `app/Support/Insights/Compliance.php` | يجمع: Premier أقوى |
| العقود | `contracts` `obligations` | `app/Support/Documents/*` و`EsignController` | يجمع: Hub أقوى في التوقيع، Premier في الشروط الرقمية |
| السياسات | `policies` `policyacks` | `PolicyController` | يجمع: الإقرار من Hub والنسخ من Premier |
| الموارد البشرية | `hr` `hrlog` `leaves` `payroll` `attend` `skills` `recruit` | `app/Support/Workforce/*` | Hub وحده |
| الأصول والعهد والجرد | `assets` `assetlog` `stations` `stock` `stockmv` | `app/Support/Assets/*` | Hub وحده في الترحيل؛ Premier تحليل فقط |
| المشتريات والموردون | `purchases` `suppliers` | `app/Support/Assets/PurchaseFlow.php` | يجمع التحليل |
| اشتراكاتنا | `subs` `services` | — | يجمع مع `Enterprise/Technology` |
| الاعتماديات | `deps` | `CapacityController` | يجمع مع `Enterprise/Continuity` |
| التطبيقات والأصول الرقمية | `apps` `code` `deploys` | `app/Support/Apps/*` `Assets/DigitalAssets.php` | Hub وحده |
| التوصيات والانتباه | — | `app/Support/Insights/Recommendations.php` `AttentionQueue.php` | Hub المركز، والحراس منتجو إشارات |

لا رواتب ولا إجازات ولا حضور ولا عهد في Premier، ووثائقه تقول ذلك صراحة.

## 4. الموظف الذكي والموظف البشري

### كيف يفصل Premier

- **ثلاثة أنواع فاعل لا غير:** `person` و`employee` و`platform` (`Workforce/Actor.php`).
- **الموظف الذكي ليس صفا في `users`** ولا دخول له. البشر في `users` و`workforce_people` (والثاني لا يعطي حقا)، والذكي في `workforce_employees` ثم `workforce_deployments` ثم `workforce_deployment_versions`.
- **دائما شخص مسؤول:** `responsible_user_id` مع قيد `somebody_answers_for_it`، والنسخة المعتمدة يعتمدها مستخدم ولا تعدل بعدها (مشغل). الهجرة `2027_07_01_092000_*`.
- **نيابة عن شخص بسقف:** `Workforce/ActingFor.php` يحمل الشخص والمكتب والتعيين والأمر، والمسموح = تقاطع حقوق الشخص الآن مع سقف النسخة.
- **عشرون فعلا مغلقة وقائمة محظورات أبدية** في `Workforce/Governance/Acts.php`: لا كتابة في أودو، ولا نشر، ولا مراسلة خارج، ولا شراء، ولا دفع، ولا توقيع، ولا تقديم لجهة، ولا تغيير حقوق، ولا رفع ميزانيته، ولا اعتماد.
- **الحكم يعاد عند كل فعل** من القاعدة (`Workforce/Governance/Resolver.php`): الإيقاف ثم المكتب ثم حقوق الشخص ثم الشروط ثم المستوى ثم السياسة.
- **مهمة واحدة، مسند واحد:** في `tasks` عمود `assigned_deployment_id` مع قيد يمنع مسندين معا، والإنجاز بفاعل واحد (`2027_07_01_093000_*`).
- **لا مراقبة للبشر:** `Workforce/Staff/PeopleDesk.php`.

### ما يوافقه في Hub اليوم

`app/Support/Ai/Auditor/AuditorIdentity.php` هوية خدمة خارج `users` عمدا، و`app/Support/Ai/Proposals/ProposalService.php` اقتراح بأنواع مغلقة يطبقه إنسان. المبدأ نفسه موجود، والناقص هو السجل والتعيين والأوامر.

### كيف يحفظ في Hub (المقترح)

1. ثلاثة جداول جديدة `ai_employees` و`ai_deployments` و`ai_deployment_versions` بمفاتيح UUID. **لا صف أبدا** في `users` ولا `employees`. وحدة `hr` للبشر وحدهم.
2. `tasks.assignee_deployment_id` فارغ افتراضيا، ومعه حارس نموذج يمنع اجتماعه مع `assignee_id`، لأن Hub لا يستعمل قيود CHECK ولا مشغلات.
3. في `audits`: نوع الفاعل ومعرف التعيين ومن ناب عنه، من غير تغيير سلسلة البصمات القائمة (قرار تصميم مع فريق التدقيق).
4. الاستبعاد يثبت باختبار على: الحضور، الإجازات، الرواتب، `ExecutionStats`، `DailyWorkCompliance`، `TeamDirectory`، المقاعد، وقوائم الإسناد البشرية.
5. قائمة المحظورات تنقل حرفيا وتختبر فعلا فعلا.
6. الاسم في الواجهة «موظف ذكي» دائما، ولا كلمة «موظف» وحدها له.

## 5. متشابه في الاسم مختلف في المعنى

| الاسم | في Hub | في Premier |
|---|---|---|
| اشتراك | `subs`: ما ندفعه نحن | `Business/Subscriptions`: ما يدفعه زبائننا |
| شركة `companies` | الشركة نفسها | صف مرآة أودو؛ والشركة القانونية `legal_entities` |
| موظف / Workforce | إنسان | موظف ذكي |
| مهارة | شهادة وقدرة إنسان | قدرة ذكاء ذات نسخة |
| مشروع | مشروع عمل حقيقي | `workforce_projects` عمل يقسمه الذكاء |
| التزام | `contract_obligations`: بند عقد | `legal_obligations`: واجب نظامي |
| سياسة | سياسة موارد بشرية يقر بها الموظف | قاعدة تمنع فعلا آليا |
| حادثة | عطل تقني | أمر رصده حارس |
| خطة `plans` | خطة أسعار | خطة استراتيجية أو خطة عمل |
| ميزانية | ميزانية مشروع أو قسم | ميزانية شركة منسوخة، وميزانية ذكاء |
| أدلة `Evidence` | أدلة التوقيع الإلكتروني | مصدر القول وتاريخه |
| Contracts | عقود قانونية | واجهات PHP |
| غرفة بيانات | رابط مشاركة وثائق | غرفة قانونية بنسخ وسحب |
| مدقق | مدقق عمل الفريق | مدقق الدفاتر |
| منتج | منتج برمجي غالبا | صنف أودو أو ملف امتثال مادي |

تصادم أسماء جداول حقيقي في 21 جدولا، ومنها في نطاقي: `approvals` `budgets` `companies` `dashboards` `products` `tasks` `users` `ai_budgets` `ai_models` `ai_providers`.

## 6. قرارات تحتاج المالك

1. **محرك القاعدة.** Premier يحمي قواعده بـPostgreSQL (1,134 سطر CHECK و80 مشغلا). التوصية: البقاء على MySQL وSQLite وتحويل القيود إلى حراس نموذج مختبرين. الثمن: الحماية تنزل من القاعدة إلى الكود.
2. **الشركة والكيان القانوني.** التوصية: `legal_entities` جدول جديد مرتبط بـ`companies` في Hub، ولا يدمج الاثنان.
3. **القرار في سجل واحد.** التوصية: توسيع `decisions` في Hub ولا يفتح سجل استراتيجي ثان.
4. **الموافقات في محرك واحد.** التوصية: محرك Hub مع بصمة المحتوى والفصل بين المعد والمعتمد. **هذا يغير سلوكا قائما:** من يعد ويعتمد وحده اليوم سيحتاج شخصا ثانيا. هل يستثنى المالك؟
5. **الموظف الذكي مسندا إليه في `tasks`.** التوصية: نعم بعمود مستقل (القسم 4).
6. **الضريبة والإقفال والإقرارات والتسعير التحويلي والمحاكاة** (نحو 56 ألف سطر في خمسة مجلدات). التوصية: تأجيل، لأنها بلا مرآة أودو وبلا قانون يكتبه مختص تعرض فراغا.
7. **من يكتب القانون ويعتمده؟** بلا اسمين لا تفتح دفعة القواعد.
8. **امتثال المنتجات والاستدعاء:** هل في الشركات منتج مادي؟ إن لا، ترفض E-075.
9. **المكتب ثلاثي الأبعاد:** التوصية رفضه.
10. **مسؤول الاستراتيجية والمسؤول القانوني الذكيان:** التوصية أن يبقيا مطفأين حتى يقرر المالك تفويض كل منهما.

## 7. عيوب وجدت

### في Hub

| # | الموضع | العيب | الأثر | الإثبات |
|---|---|---|---|---|
| H1 | `app/Support/Workforce/PayrollMonth.php:31` | «اب» (آب) تطابق داخل «حساب» و«احتساب» | «حساب أيلول 2026» يقرأ آب 2026، و«احتساب رواتب تشرين الثاني 2025» يقرأ آب 2025؛ فحارس تكرار المسير قد يمنع مسيرا صحيحا أو يفوت تكرارا | **شغلت الدالة وظهر الخطأ** |
| H1ب | الموضع نفسه | «إبريل» بهمزة تحت الألف لا تعرف | الشهر `null` | شغلت الدالة |
| H2 | `app/Models/KeyResult.php:47` | قيمة البداية الغائبة تحسب صفرا | مؤشر تنازلي هدفه 5 وحاله 20 يظهر **100٪** | **شغلت `pct()` فأعادت 100** |
| H3 | `app/Support/helpers.php:2605` | وزن صفر يصير 1 | نتيجة أريد استبعادها تدخل المتوسط | قراءة |
| H4 | `app/Support/Insights/Compliance.php:111` و`:63` | `limit(50)` بلا ترتيب على الشركات، و`limit(120)` على البنود، بلا قول ذلك | شركات بعد الخمسين لا تفحص رخصها وتختلف القرعة بين المحركين | قراءة |
| H5 | `app/Support/Documents/ContractApprovals.php:74` و`PurchaseController.php:94` و`app/Support/Platform/ApprovalService.php:58` | لا فحص أن المعتمد غير المعد | من يعد ويملك مفتاح الاعتماد يعتمد طلبه | قراءة؛ قد يكون مقصودا للمالك (قرار 4) |
| H6 | `app/Models/ContractObligation.php:24` و`ContractApprovals.php:34` | المال `float` | خطر فلس عند حدود المراحل | قراءة |

### في Premier (لا يعدل؛ تتجنب عند النقل)

| # | الموضع | العيب | الأثر عند النقل |
|---|---|---|---|
| P1 | `Workforce/Academy/Judging/Doing.php:72` | إثبات «لم يكتب شيء» بـ`pg_stat_xact_user_tables` | لا نظير في MySQL ولا SQLite |
| P2 | `Workforce/Academy/Place/PlaceOfPractice.php:141` | ينشئ مستخدما وشركة في القاعدة الحية داخل معاملة تلغى | في Hub تطلق أحداث النماذج: تدقيق وويب هوك. يلزم اتصال معزول |
| P3 | `Legal/Work/TaskBoard.php` | لوحة مهام عامة تستورد 25 نموذجا قانونيا | يجر القانون خلف كل أمر عمل |
| P4 | `../../../docs/v7/OWNER_DECISIONS.md` سؤال 13 | فرق فلس بين الرصيد وفترات الأعمار | مفتوح عندهم |
| P5 | المصدر نفسه، سؤال 12 | الحالات المعكوسة تعد مرتين | مفتوح عندهم |

## 8. ما تحقق من الوثيقتين

- `docs/v7/REQUIREMENT_COMPLETION_MATRIX.md`: 454 بندا: 436 TESTED و8 PARTIAL و10 EXTERNAL_BLOCKED. قارنتها بالملفات: كل ملف دليل موجود، والاختبارات الـ2,158 المسماة موجودة كلها. **لكن 438 بندا جرب على سجلات مخترعة، وصفر على بيئة تجريبية أو حية.** فكلمة `tested` في جدولي تعني هذا فقط.
- المحجوب خارجيا: عشرة مزودين بلا اعتماد حقيقي. و`D07.10` (مدة الاحتفاظ) جزئي.
- `docs/LEGAL_CAPABILITIES.md` مولدة من `Legal/Capabilities/CapabilityRegister.php` وتطابقه: 39 قدرة. قولها «لا قانون مع المنصة» صحيح في الكود.
- المراجعة المستقلة لديهم (`docs/v7/INDEPENDENT_REVIEW.md`): 37 ملاحظة عولجت، و«لم يجرب أحد مزودا حقيقيا ولا أودو حقيقيا ولا نموذجا حقيقيا».
- V7 ليست على إنتاجهم، والمركز مطفأ افتراضيا.
- **موثق بلا كود:** لم أجد في نطاقي قدرة موسومة TESTED بلا ملف. الموصلات المحجوبة لها كود بلا تجربة.

## 9. ما يعطل النقل على PHP 8.2 / Laravel 12

| المانع | القياس | العلاج |
|---|---|---|
| ثوابت صنف مطبوعة (PHP 8.3) | 220 في 99 ملفا بالمؤسسة، وواحد في كل من الأعمال والقوة الذكية والقانون، وصفر في الاستراتيجية | حذف النوع آليا |
| `array_any/find/all/first/last` | نحو 620 موضعا | polyfill موجود في قفل Hub |
| بنية PHP 8.4/8.5 | لا شيء (`php -l` على نسخة مؤقتة، 8.3) | — |
| CHECK ومشغلات وplpgsql | 1,134 سطرا / 80 / 115 | حراس نموذج واختبار لكل قيد |
| فهارس فريدة جزئية | نحو 173 | لا نظير في MySQL: عمود مفتاح محسوب أو قفل |
| `jsonb` و`pg_trgm` وتحويلات `::` | 961 و432، وفي الكود 426 | إعادة كتابة؛ والأثقل المؤسسة والقانون |
| مفاتيح bigint | الكل | UUID |
| نطاقات Eloquent عامة | الكل | `hub_scope` و`hub_can` و`hub_field_mode` |
| واجهات Vue/Inertia | نحو 167 ألف سطر | لا تنقل؛ تكتب Blade عربية |

## 10. ترتيب الاعتماد والدفعات

ترتيب Premier المستخرج من الاستيراد:
`Access+Money+Support+Odoo+Intelligence` ← `Approvals` ← `Fabric` ← `Research` ← `Legal` ← `Strategy` ← `Connect` ← `Consolidation` ← `Enterprise` ← `Ai` ← `Workforce`.
في Hub يعكس جزؤه الأخير: لوحة المهام عندنا مستقلة عن القانون، فتبدأ هوية الموظف الذكي مبكرا.

التقدير **حكم مني لا قياس**: «المصدر» مقيس، و«المتوقع» كود Hub المكتوب مع اختباراته.

| الدفعة | الملفات في Premier | المصدر | المتوقع | يعتمد على | ما يعطلها |
|---|---|---|---|---|---|
| 0 الأسس (فرق أخرى) | Money · Approvals · Access | — | — | — | قرارات 1 و2 و4 |
| **1 هوية الموظف الذكي وأفعاله وإيقافه** | `Workforce/`: الجذر Staff Governance Offices Contracts Missing | 9,433 | 6–9 آلاف | مركز الذكاء، `tasks` | مشغل تجميد النسخة؛ قرار 5 |
| **2 الأدلة والدرجات والقرارات والخطط** | `Strategy/`: Evidence Scoring Board Planning Approval | 9,986 | 8–12 ألفا | `decisions` `okrs`؛ لا مرآة | قرار 3 |
| 3 نواة الامتثال والمخاطر | `Legal/`: Profile Obligations Status Risk Calendar Cases Work | 29,906 | 18–27 ألفا | قرار 2 | دورة القانون: منافذ لـTax وPacks وClosing |
| 4 الوثائق والإجراءات والاستمرارية والشروط | `Enterprise/`: Procedures Written Continuity Terms؛ `Legal/`: Documents DataRooms | 19,111 | 11–17 ألفا | الدفعتان 2 و3 | مطابقة الشروط تنتظر المرآة |
| 5 السوق والمنافسون والحضور | `Strategy/`: Discovery Markets Rivals Parties Presence Watching Profile Chances Spend | 27,514 | 16–23 ألفا | محرك Research، الدفعة 2 | نفاذ شبكي وميزانية بحث |
| 6 عمل الموظف الذكي | بقية `Workforce/` عدا Office | 38,664 | 22–32 ألفا | الدفعة 1 وبوابة الذكاء | P1 وP2؛ مهارات مجالات لم تنقل |
| 7 المؤسسة وبقية الاستراتيجية | بقية `Enterprise/` و`Strategy/` | 68,856 | 35–55 ألفا | مرآة أودو وFabric وConnect وIntelligence | SQL خاص؛ 220 ثابتا مطبوعا |
| 8 القانون المتقدم | بقية `Legal/` | 160,306 | 60–110 آلاف إن نقلت كلها | الدفعات 3 و4 والمالية | قرارات 6 و7 و8 |

`Business` (7,753) مع دفعة المالية. `Workforce/Office` (5,577) مقترح رفضها.

**المجموع الصادق:** الدفعات 1 إلى 4 نحو 43–65 ألف سطر جديد وهي أكثر القيمة القابلة للاستعمال بلا مرآة ولا قانون. نقل الكل 176–285 ألف سطر، والدفعة 8 وحدها ثلثه تقريبا وأقله نفعا اليوم.

### الدفعة الأولى مفصلة

1. إصلاح H1 وH2 وH4 كل باختبار يفشل أولا (مستقل عن الدمج وصغير).
2. هجرات إضافية: `ai_employees` `ai_deployments` `ai_deployment_versions` `ai_holds` وعمود `tasks.assignee_deployment_id`.
3. `Acts` (قائمة الأفعال والمحظورات) ثم `Resolver` رفيع يسأل `hub_can` و`hub_scope` للشخص المناب عنه.
4. شاشة داخل مركز الذكاء القائم: من هم، من المسؤول عنهم، إيقاف.
5. اختبارات القبول E-001 إلى E-005 على المحركين.
6. لا تشغيل فعلي ولا نداء نموذج فيها: التشغيل في الدفعة 6.

## 11. حدود هذا الجرد

- لم تشغل حزمة أي من المشروعين؛ شغلت فقط `php -l` على نسخة مؤقتة، والدالتين في H1 وH2.
- أسطر «المتوقع» تقدير، وأوسعها هامشا الدفعتان 7 و8.
- وظيفة كل مجلد مأخوذة من قراءة أصنافه الرئيسة وتعليقاتها وجداولها، لا من قراءة كل سطر من 375 ألفا.
- الاعتماد مقيس من `use`، فما يحل عبر الحاوية بالاسم قد لا يظهر.
