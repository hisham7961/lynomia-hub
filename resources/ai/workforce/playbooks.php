<?php

/*
 * كتيّباتُ العمل: كيف يُقسم الطلبُ الواحدُ على عدّة موظفين رقميين. الخطوةُ `[العنوان، المهارة، وسائطها]`، و`may_be_missing` تمضي الخطةُ
 * بلا صاحبها ويُقال ذلك. و`lacks` عملٌ يُعرف طلبُه ولا أداةَ تقرأ له بعد: يُسمّى ما ينقصه ولا يُعمل بغيره. من يغيّر كتيّباً يرفع رقمَه.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/workforce/playbooks.php (الكلماتُ والخطوات؛ والمهارةُ هنا أداةُ قراءةٍ في Hub)
 */
return [
    'month_of_finance' => ['version' => 1, 'title' => 'المراجعة المالية الشهرية', 'for' => 'كيف كان الشهر وما الذي بقي مفتوحاً قبل إقفاله',
        'words' => ['monthly review', 'review of the month', 'month end', 'monthly finance', 'financial review', 'مراجعة شهرية', 'المراجعة الشهرية', 'مراجعة الشهر', 'نهاية الشهر', 'المراجعة المالية', 'مراجعة مالية'],
        'steps' => ['results' => ['نتائج الشهر', 'hub_books_profit'], 'cash' => ['توقع السيولة', 'hub_cash_ahead', 'may_be_missing' => true], 'owed' => ['ما على العملاء', 'hub_books_debts', ['side' => 'receivable'], 'may_be_missing' => true],
            'checks' => ['ما لا يتسق في القيود', 'hub_books_findings', 'may_be_missing' => true]]],
    'pressure_on_cash' => ['version' => 1, 'title' => 'ضغط على السيولة', 'for' => 'هل ستنقص السيولة ومتى وما الذي يمكن فعله داخلياً',
        'words' => ['cash pressure', 'pressure on cash', 'short of cash', 'cash is low', 'cash problem', 'liquidity', 'ضغط السيولة', 'ضغط على السيولة', 'نقص السيولة', 'سيولة', 'نقص النقد'],
        'steps' => ['cash' => ['توقع السيولة', 'hub_cash_ahead'], 'owed' => ['ما على العملاء', 'hub_books_debts', ['side' => 'receivable'], 'may_be_missing' => true], 'changes' => ['ما تغيّر في الأرقام', 'hub_company_changes', 'may_be_missing' => true],
            'stock' => ['ما يجب طلبه وما يمكن تأجيله', 'hub_stock_cover', 'may_be_missing' => true]]],
    'collecting' => ['version' => 1, 'title' => 'تحصيل المستحقات', 'for' => 'من عليه مبالغ ومنذ متى وبمن نبدأ',
        'words' => ['collect', 'receivable', 'what is owed', 'owes us', 'overdue', 'تحصيل', 'مستحقات', 'ذمم', 'ديون', 'ديون العملاء'],
        'steps' => ['owed' => ['من عليه مبالغ ومنذ متى', 'hub_books_debts', ['side' => 'receivable']], 'customers' => ['من توقّف من العملاء عن الشراء', 'hub_customers_stopped', 'may_be_missing' => true], 'cash' => ['حال السيولة', 'hub_cash_ahead', 'may_be_missing' => true]]],
    'reorder' => ['version' => 1, 'title' => 'إعادة الطلب', 'for' => 'ما سينفد ومتى وهل تسمح السيولة. لا يُطلب شيء',
        'words' => ['reorder', 'order again', 'restock', 'stock plan', 'run out', 'running out', 'إعادة الطلب', 'نفاد المخزون', 'خطة المخزون', 'ينفد', 'سينفد', 'مخزون'],
        'steps' => ['stock' => ['ما سينفد ومتى', 'hub_stock_cover'], 'demand' => ['توقع المبيعات', 'hub_sales_forecast', 'may_be_missing' => true], 'cash' => ['هل تسمح السيولة', 'hub_cash_ahead', 'may_be_missing' => true]]],
    'dear_month' => ['version' => 1, 'title' => 'شهر مرتفع المصاريف', 'for' => 'أي المصاريف ارتفعت وأي القيود لا يتسق',
        'words' => ['expenses are high', 'high expenses', 'expenses grew', 'expenses went up', 'costs went up', 'spending', 'expenses', 'ارتفاع المصاريف', 'المصاريف مرتفعة', 'ارتفعت المصاريف', 'مصاريف', 'مصروفات'],
        'steps' => ['expenses' => ['أي المصاريف خرج عن المعتاد', 'hub_company_changes'], 'result' => ['أثره في النتيجة', 'hub_books_profit', 'may_be_missing' => true], 'entries' => ['القيود غير المتسقة', 'hub_books_findings', 'may_be_missing' => true]]],
    'sales_moved' => ['version' => 1, 'title' => 'مبيعات تغيّرت', 'for' => 'كم تغيّرت المبيعات وأين ومن توقّف عن الشراء',
        'words' => ['sales dropped', 'sales fell', 'sales are down', 'sales went up', 'why did sales', 'انخفاض المبيعات', 'انخفضت المبيعات', 'تراجع المبيعات', 'تراجعت المبيعات', 'ارتفعت المبيعات', 'مبيعات'],
        'steps' => ['sales' => ['ما الذي غيّر المبيعات', 'hub_sales_change'], 'customers' => ['من توقّف عن الشراء', 'hub_customers_stopped', 'may_be_missing' => true], 'stock' => ['هل نفد شيء مطلوب', 'hub_stock_cover', 'may_be_missing' => true]]],
    'compliance_health' => ['version' => 1, 'title' => 'وضع الالتزام', 'for' => 'أي الواجبات قريب أو فائت وأي المخاطر مفتوح. لمراجعة مختص',
        'words' => ['compliance', 'obligations', 'legal health', 'licences', 'licenses', 'التزام', 'التزامات', 'امتثال', 'تراخيص', 'واجبات قانونية'],
        'steps' => ['duties' => ['الواجبات القريبة والفائتة', 'hub_duties_late'], 'risks' => ['المخاطر المفتوحة', 'hub_top_risks', 'may_be_missing' => true], 'recovery' => ['خطط الاستمرارية', 'hub_recovery_plans', 'may_be_missing' => true]]],
    'move_of_a_rival' => ['version' => 1, 'title' => 'تحرك منافس', 'for' => 'ما الذي غيّره المنافس وماذا حدث لمبيعاتنا',
        'words' => ['competitor', 'rival', 'cut its price', 'lowered prices', 'منافس', 'منافسون', 'منافسين', 'خفض السعر', 'خفض أسعاره'],
        'steps' => ['change' => ['أسعار المنافسين', 'hub_rivals'], 'pages' => ['ما تغيّر في صفحاتهم', 'hub_watched_pages', 'may_be_missing' => true], 'known' => ['ما نعرفه عنهم', 'hub_competitors', 'may_be_missing' => true], 'sales' => ['ما حدث لمبيعاتنا', 'hub_sales_change', 'may_be_missing' => true]]],
    'enter_a_market' => ['version' => 1, 'title' => 'دخول سوق', 'for' => 'ما نعرفه عن السوق وما لا نعرفه وما تتحمله الشركة',
        'words' => ['enter the market', 'expand', 'expansion', 'open in', 'new market', 'new country', 'دخول سوق', 'دخول السوق', 'توسع', 'سوق جديد', 'بلد جديد', 'نفتح في'],
        'steps' => ['market' => ['ما يُعرف عن الأسواق المدروسة', 'hub_market_entry'], 'cash' => ['ما تتحمله السيولة', 'hub_cash_ahead', 'may_be_missing' => true], 'money' => ['كيف تربح الشركة اليوم', 'hub_books_profit', 'may_be_missing' => true], 'fit' => ['أين الشركة من خطتها', 'hub_plan_standing', 'may_be_missing' => true]]],
    'plan_of_a_quarter' => ['version' => 1, 'title' => 'خطة ربع سنوية', 'for' => 'أين تقف الشركة وعلام ينبغي أن يركز الربع القادم. الخطة يكتبها شخص',
        'words' => ['quarter plan', 'plan of the quarter', 'plan for the quarter', 'next quarter', 'quarterly plan', 'خطة الربع', 'الربع القادم', 'خطة ربع', 'الخطة الربعية'],
        'steps' => ['strategy' => ['أين الشركة من خطتها', 'hub_plan_standing'], 'late' => ['ما تأخر من الخطة', 'hub_plan_late', 'may_be_missing' => true], 'money' => ['النتائج', 'hub_books_profit', 'may_be_missing' => true], 'demand' => ['توقع المبيعات', 'hub_sales_forecast', 'may_be_missing' => true], 'risks' => ['المخاطر المسجلة', 'hub_top_risks', 'may_be_missing' => true]]],
    'quality_of_data' => ['version' => 1, 'title' => 'جودة البيانات', 'for' => 'ما ينقص أو لا يتسق في ما استُورد',
        'words' => ['data quality', 'quality of data', 'missing data', 'clean the data', 'duplicates', 'جودة البيانات', 'البيانات الناقصة', 'تنظيف البيانات', 'التكرار'],
        'steps' => ['reach' => ['إلى متى اكتمل كل مصدر', 'hub_data_quality'], 'entries' => ['القيود غير المتسقة', 'hub_books_findings', 'may_be_missing' => true], 'cases' => ['ما لا يتفق بين مصدرين', 'hub_source_cases', 'may_be_missing' => true]]],
    'missing_payout' => ['version' => 1, 'title' => 'تحويل لم يصل', 'for' => 'أي تحويل لم يصل إلى البنك وأثره في السيولة',
        'words' => ['payout is missing', 'missing payout', 'payout did not arrive', 'تحويل لم يصل', 'لم يصل التحويل', 'تحويل ناقص'],
        'steps' => ['payout' => ['أي تحويل ناقص ومنذ متى', 'hub_source_cases'], 'cash' => ['أثره في السيولة', 'hub_cash_ahead', 'may_be_missing' => true]]],
    'source_ended' => ['version' => 1, 'title' => 'مصدر توقف', 'for' => 'أي نظام مرتبط توقف وإلى أي يوم أرقامه',
        'words' => ['source ended', 'source stopped', 'stopped sending', 'مصدر توقف', 'توقف المصدر', 'انقطع المصدر', 'المزامنة متوقفة', 'توقفت المزامنة'],
        'steps' => ['source' => ['أي مصدر توقف', 'hub_sources_health'], 'reach' => ['إلى متى اكتملت بيانات أودو', 'hub_data_quality', 'may_be_missing' => true]]],
    'morning' => ['version' => 1, 'title' => 'بداية اليوم', 'for' => 'ما تغيّر وما يستحق وما يتأخر',
        'words' => ['morning', 'start of the day', 'today first', 'الصباح', 'صباح', 'بداية اليوم', 'موجز الصباح'],
        'steps' => ['changes' => ['ما تغيّر في الأرقام', 'hub_company_changes'], 'cash' => ['سيولة الأيام القادمة', 'hub_cash_ahead', 'may_be_missing' => true], 'late' => ['أين يتأخر العمل', 'hub_processes', 'may_be_missing' => true], 'data' => ['حال المصادر', 'hub_data_quality', 'may_be_missing' => true]]],
    'online_presence' => ['version' => 1, 'title' => 'حضورنا على الإنترنت', 'for' => 'ما يعمل من مواقعنا وحساباتنا وما ينتهي قريباً',
        'words' => ['our website', 'our websites', 'online presence', 'موقعنا', 'مواقعنا', 'حساباتنا', 'الحضور الرقمي'],
        'steps' => ['presence' => ['المواقع والحسابات والشهادات', 'hub_presence']]],

    // طلبٌ مفهومٌ لا أداةَ تقرأ له بعد
    'contract' => ['version' => 1, 'title' => 'مراجعة عقد', 'for' => 'ما يلزمنا به العقد', 'words' => ['contract', 'agreement', 'عقد', 'اتفاقية'], 'steps' => [], 'lacks' => 'قراءة العقود بنداً بنداً'],
    'rules_of_a_product' => ['version' => 1, 'title' => 'قواعد منتج جديد', 'for' => 'ما تطلبه القواعد من منتج في بلد', 'words' => ['register the product', 'product registration', 'product rules', 'تسجيل المنتج', 'تسجيل منتج', 'اشتراطات', 'متطلبات المنتج', 'قواعد المنتج'], 'steps' => [], 'lacks' => 'سجل قواعد المنتجات'],
    'keeping_subscribers' => ['version' => 1, 'title' => 'الاحتفاظ بالمشتركين', 'for' => 'من قد يغادر', 'words' => ['subscriber', 'subscription', 'churn', 'مشترك', 'مشتركين', 'اشتراك', 'اشتراكات'], 'steps' => [], 'lacks' => 'أرقام الاشتراكات وتجديدها'],
    'campaign_in_question' => ['version' => 1, 'title' => 'حملة موضع سؤال', 'for' => 'هل الحملة مجدية', 'words' => ['campaign', 'حملة', 'حملات'], 'steps' => [], 'lacks' => 'كلفة الإعلان وما جلبه من طلبات'],
    'late_consignment' => ['version' => 1, 'title' => 'شحنة متأخرة', 'for' => 'أين تنتظر الشحنة', 'words' => ['consignment is late', 'shipment is late', 'late shipment', 'شحنة متأخرة', 'تأخرت الشحنة', 'تأخر الشحنة'], 'steps' => [], 'lacks' => 'تتبع الشحنات'],
];
