<?php

/*
 * ما يقرأ به الموظفُ الرقميّ: أدواتُ «اسأل Hub» نفسُها بأسمائها للناس. لا أداةَ هنا إلا وهي في `AskToolRegistry`، ووحداتُها منها هي؛
 * و`modules` ما يلزم فوقها من مضمونها،
 * و`also` ما تفصّل به إن رآه الشخصُ المسؤول، وبلاه تقول ما نقص.
 */
return [
    'hub_office_knowledge' => ['label' => 'معرفة المكتب المعتمدة'],
    'hub_decision_case' => ['label' => 'رأي في قرار يُعرض عليه'],
    'hub_meeting' => ['label' => 'ورقة لاجتماع يُدعى إليه'],
    'hub_sales_change' => ['label' => 'مقارنة المبيعات بين فترتين'],
    'hub_customers_stopped' => ['label' => 'من توقّف عن الشراء من العملاء', 'modules' => ['clients']],
    'hub_books_debts' => ['label' => 'الذمم المفتوحة وأعمارها', 'modules' => ['clients']],
    'hub_books_profit' => ['label' => 'الربح والخسارة من الدفاتر'],
    'hub_books_findings' => ['label' => 'ما لا يتسق في القيود والفواتير'],
    'hub_closed_periods' => ['label' => 'ما أُقفل من الدفاتر وإلى متى'],
    'hub_stock_cover' => ['label' => 'ما سينفد من المخزون ومتى', 'modules' => ['fin', 'stock', 'purchases']],
    'hub_sales_forecast' => ['label' => 'توقّع المبيعات'],
    'hub_cash_ahead' => ['label' => 'توقّع السيولة'],
    'hub_company_changes' => ['label' => 'ما تغيّر في أرقام الشركة', 'also' => ['entries', 'accounts2', 'clients', 'suppliers', 'stock', 'purchases']],
    'hub_stores_ordered' => ['label' => 'طلبات المتاجر المرتبطة'],
    'hub_source_cases' => ['label' => 'فروق المتجر وأودو والدفع والبنك'],
    'hub_data_quality' => ['label' => 'اكتمال ما استُورد من أودو', 'also' => ['stock', 'purchases', 'entries', 'accounts2']],
    'hub_sources_health' => ['label' => 'حال المصادر المرتبطة'],
    'hub_plan_standing' => ['label' => 'أين الشركة من خطتها', 'also' => ['fin', 'entries', 'accounts2', 'projects']],
    'hub_plan_late' => ['label' => 'ما تأخر من الخطة', 'also' => ['fin', 'entries', 'accounts2', 'projects']],
    'hub_duties_late' => ['label' => 'الالتزامات القريبة والمتأخرة'],
    'hub_law_filings' => ['label' => 'التقديمات وإيصالاتها'],
    'hub_law_entities' => ['label' => 'ما ينقص الملفَّ القانوني'],
    'hub_law_verdicts' => ['label' => 'ما تقوله القواعد المعتمدة'],
    'hub_law_changes' => ['label' => 'النصوص الرسمية التي تغيّرت'],
    'hub_top_risks' => ['label' => 'أعلى المخاطر المسجلة'],
    'hub_recovery_plans' => ['label' => 'خطط الاستمرارية وتمارينها'],
    'hub_competitors' => ['label' => 'المنافسون كما سجّلهم الفريق', 'also' => ['services']],
    'hub_rivals' => ['label' => 'أسعار المنافسين', 'also' => ['fin', 'services', 'products', 'stock']],
    'hub_watched_pages' => ['label' => 'ما تغيّر في صفحات المنافسين'],
    'hub_market_entry' => ['label' => 'الأسواق التي ندرس دخولها', 'also' => ['fin']],
    'hub_presence' => ['label' => 'المواقع والحسابات والعلامات', 'also' => ['brands', 'domains', 'servers']],
    'hub_improvements' => ['label' => 'أثر التحسينات المنفّذة', 'also' => ['fin', 'entries', 'accounts2', 'projects', 'tasks']],
    'hub_processes' => ['label' => 'أين يتأخر العمل', 'also' => ['tickets', 'requests', 'purchases', 'tasks']],
];
