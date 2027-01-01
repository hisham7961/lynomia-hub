<?php

/**
 * سجلّ الهندسة المعلوماتية (Information Architecture) — المصدرُ الواحد لتنظيم
 * الوجهات في مجالاتٍ وأقسام. **يشيرُ ولا يكرّر** (spec §8): مفاتيحُ الوحدات من
 * `config/hub.php`، ومفاتيحُ المراكز من كتالوج `hub_top_links`، ومفاتيحُ الإدارة
 * من `hub_admin_links`. لا جدولَ ولا نموذجَ ولا حقلَ ولا صلاحيةَ تُنسخ هنا.
 *
 * ⚠️ لا يمنحُ IA صلاحيةً قطّ (Critic C1). كلُّ وجهةٍ **تُصرّح كيف تُحرَس**، وخدمة
 * `App\Support\Platform\InformationArchitecture` تفوّض الرؤيةَ لنفس المُسنِد القائم:
 *   · type=module            → hub_can($u, module, 'v')
 *   · type=center (كتالوج)   → مفتاحُ `center` فقط؛ الرابط/التسمية/الحارس من
 *                              hub_top_links[$key] (C6 — لا نُعيد ذكر route/label)
 *   · type=center (مستقلّ)   → route + `guard` مُسمّى يُطابق بوّابةَ المتحكّم حرفياً
 *   · type=admin             → مفتاحُ `admin`؛ الحارس من hub_admin_links[$key]['ok']
 *   · type=entity            → route + `guard` (سياقُ كيان)
 *   · type=personal          → route + guard `authed` (سطحُ المستخدم/الرئيسية)
 *   · type=utility|public|system → لا تظهر في المجالات؛ تُصنَّف في دلاءِ `buckets`
 *
 * خريطةُ الحرّاس المُسمّاة (الـpredicates) تعيش في الخدمة — **موضعٌ واحد** — لأن
 * ملفَّ الإعداد يُخبَّأ (config:cache) فلا closures فيه؛ هنا نُخزّن **اسمَ** الحارس فقط.
 *
 * ترتيبُ الإخراج حتميّ: `order` على المجالات/الأقسام + ترتيبُ الإدراج داخل
 * `destinations` (مصدرُه هذا الملفّ لا قاعدةُ بيانات، فلا قرعةَ محرّك) وتِكسارُ
 * التعادل بمفتاحٍ مركّب في الخدمة.
 *
 * @see docs/information-architecture/03-target-map.md — التصميم المُشفَّر هنا حرفياً
 */

return [

    /* ─────────────────────── سطوحٌ عامّة فوق المجالات ─────────────────────── */
    'surfaces' => [

        // 🏠 الرئيسية — GLOBAL: متاحةٌ لكل مستخدمٍ داخليّ
        'home' => [
            'label' => 'الرئيسية', 'icon' => '🏠', 'order' => 0, 'kind' => 'global',
            'synonyms' => ['home', 'الرئيسية', 'البداية', 'dashboard', 'لوحة'],
            'sections' => [
                'dashboard' => ['label' => 'لوحة التحكم', 'order' => 1, 'destinations' => [
                    ['type' => 'personal', 'route' => 'dashboard', 'guard' => 'authed', 'importance' => 'primary',
                        'label' => 'لوحة التحكم', 'icon' => '📊', 'synonyms' => ['dashboard', 'widgets', 'ودجات', 'لوحة']],
                ]],
                'discovery' => ['label' => 'البحث وخريطة النظام', 'order' => 2, 'destinations' => [
                    ['type' => 'personal', 'route' => 'search', 'guard' => 'authed', 'importance' => 'primary',
                        'label' => 'البحث الموحّد', 'icon' => '🔎', 'synonyms' => ['search', 'بحث', 'find', 'ابحث']],
                    ['type' => 'personal', 'route' => 'search.mini', 'guard' => 'authed', 'importance' => 'advanced',
                        'label' => 'بحث سريع', 'synonyms' => ['search', 'palette', 'command']],
                    // خريطةُ النظام — مسارٌ حيٌّ (الطور 6): SystemMapController@index، بيتُها هنا (سطحُ الرئيسية)
                    ['type' => 'system', 'route' => 'system-map', 'guard' => 'authed', 'importance' => 'primary',
                        'key' => 'system_map',
                        'label' => 'خريطة النظام', 'icon' => '🗺️',
                        'synonyms' => ['system map', 'خريطة', 'map', 'الخريطة']],
                ]],
                'executive' => ['label' => 'لوحات تنفيذية', 'order' => 3, 'destinations' => [
                    ['type' => 'center', 'center' => 'ceo', 'importance' => 'advanced'],
                    ['type' => 'center', 'center' => 'kpis', 'importance' => 'advanced'],
                    ['type' => 'center', 'center' => 'recs', 'importance' => 'advanced'],
                ]],
            ],
        ],

        // ✅ مهامّي — USER_PERSONAL: يجمع دوالّ المستخدم بإعادة استعمال النقاط القائمة (C7)
        'mywork' => [
            'label' => 'مهامّي', 'icon' => '✅', 'order' => 1, 'kind' => 'personal',
            'synonyms' => ['my work', 'مهامي', 'مهماتي', 'tasks', 'inbox', 'شخصي'],
            'sections' => [
                'daily' => ['label' => 'يومي', 'order' => 1, 'destinations' => [
                    ['type' => 'center', 'center' => 'morning', 'importance' => 'primary'],
                    // اسأل Hub (المرحلة ٣) — بيتُه «مهامّي» لا «الإعدادات»: يسأل
                    // الموظّفُ عن عملِه بصلاحيّتِه، ولا يضبط بوّابةً ولا مزوّداً.
                    ['type' => 'center', 'center' => 'ask', 'importance' => 'primary',
                        'synonyms' => ['ask', 'اسأل', 'مساعد', 'سؤال', 'assistant', 'اسأل hub', 'بياناتي']],
                    ['type' => 'center', 'center' => 'alerts', 'importance' => 'primary'],
                    ['type' => 'center', 'center' => 'calendar', 'importance' => 'primary'],
                ]],
                // مهامّي وموافقاتي: منظورٌ «لي» يرتبط بفهرس الوحدة القائم (C7) — بيتُها الأساسيّ «العمل»
                'tasks' => ['label' => 'مهامّي وموافقاتي', 'order' => 2, 'destinations' => [
                    // موجزُ الأسبوع (ExecBrief) — للمالك: خمسةُ أمورٍ تحتاج قرارَه
                    ['type' => 'center', 'center' => 'brief', 'importance' => 'secondary',
                        'route_prefix' => 'ai.brief', 'routes' => ['ai.brief'],
                        'synonyms' => ['brief', 'موجز', 'موجز الأسبوع', 'executive brief', 'قرارات الأسبوع']],
                    // المتابِع (FollowUp) — التزاماتُ تقاريري التي يسأل عنها مساعد Hub
                    ['type' => 'center', 'center' => 'followups', 'importance' => 'secondary',
                        'route_prefix' => 'followups', 'routes' => ['followups.mine', 'followups.team'],
                        'synonyms' => ['followups', 'متابعاتي', 'متابعة', 'التزاماتي', 'commitments', 'follow up']],
                    // صندوقُ اقتراحات الذكاء (ProposalService) — ما ينتظر قرارَك من تغييراتٍ مقترحة
                    ['type' => 'center', 'center' => 'aiprop', 'importance' => 'secondary',
                        'route_prefix' => 'ai.proposals', 'routes' => ['ai.proposals'],
                        'synonyms' => ['ai proposals', 'اقتراحات', 'اقتراحات الذكاء', 'suggestions', 'مقترحات']],
                    ['type' => 'module', 'module' => 'tasks', 'importance' => 'secondary', 'perspective' => 'mine'],
                    ['type' => 'module', 'module' => 'approvals', 'importance' => 'secondary', 'perspective' => 'mine'],
                    ['type' => 'module', 'module' => 'issues', 'importance' => 'secondary', 'perspective' => 'mine'],
                    ['type' => 'module', 'module' => 'requests', 'importance' => 'secondary', 'perspective' => 'mine'],
                    // boards — بيتُه الأساسيّ هنا (C2): حارسُه لكل سجلّ editableBy، والفهرسُ يبلغه أيُّ مستخدمٍ داخليّ
                    ['type' => 'center', 'route' => 'boards.index', 'guard' => 'boards', 'importance' => 'primary',
                        'label' => 'اللوحات', 'icon' => '📋',
                        'key' => 'boards',  'routes' => ['boards.index', 'boards.edit'],
                        'route_prefix' => 'boards', 'center_relation' => ['work'],
                        'synonyms' => ['boards', 'لوحات', 'dashboards', 'ودجات']],
                ]],
                'messages' => ['label' => 'رسائلي', 'order' => 3, 'destinations' => [
                    // مركزُ التواصل — بيتُه الكتالوجيُّ الواحد hub_top_links['collab'] (C6): المسارُ/التسمية/الحارس
                    // من الكتالوج، فيرسمه الشريطُ الجانبيّ تلقائيّاً (DEFECT A) ويبقى مصدرُ الحقيقةِ واحداً.
                    ['type' => 'center', 'center' => 'collab', 'importance' => 'primary',
                        'route_prefix' => 'collab', 'routes' => ['collab.center', 'collab.attention'],
                        'synonyms' => ['collaboration', 'مركز التواصل', 'unified', 'الموحّد', 'workspace', 'communication hub']],
                    ['type' => 'center', 'center' => 'dm', 'importance' => 'primary', 'route_prefix' => 'dm',
                        'routes' => ['dm.inbox', 'dm.thread', 'dm.since']],
                    ['type' => 'personal', 'route' => 'groups.index', 'guard' => 'authed', 'importance' => 'secondary',
                        'label' => 'المجموعات', 'icon' => '👥', 'route_prefix' => 'groups', 'routes' => ['groups.index'],
                        'synonyms' => ['group dm', 'مجموعات', 'محادثة جماعية']],
                    ['type' => 'personal', 'route' => 'conversations.index', 'guard' => 'authed', 'importance' => 'primary',
                        'label' => 'المحادثات', 'route_prefix' => 'conversations', 'routes' => ['conversations.index', 'conversations.show', 'conversations.directory', 'conversations.since'],
                        'synonyms' => ['conversations', 'محادثات', 'chat', 'قنوات', 'دليل القنوات']],
                    ['type' => 'center', 'center' => 'feed', 'importance' => 'primary'],
                    ['type' => 'personal', 'route' => 'saved.index', 'guard' => 'authed', 'importance' => 'secondary',
                        'label' => 'المحفوظات', 'icon' => '🔖', 'route_prefix' => 'saved', 'routes' => ['saved.index'],
                        'synonyms' => ['saved', 'محفوظات', 'bookmarks', 'احفظ لاحقاً']],
                    ['type' => 'personal', 'route' => 'search.messages', 'guard' => 'authed', 'importance' => 'secondary',
                        'label' => 'بحثُ الرسائل', 'icon' => '🔎', 'routes' => ['search.messages'],
                        'synonyms' => ['message search', 'بحث الرسائل', 'ابحث في المحادثات']],
                ]],
                'inbox' => ['label' => 'صندوقي', 'order' => 4, 'destinations' => [
                    ['type' => 'center', 'center' => 'inboxdocs', 'importance' => 'primary', 'center_relation' => ['knowledge']],
                    ['type' => 'personal', 'route' => 'notifications.index', 'guard' => 'authed', 'importance' => 'primary',
                        'label' => 'الإشعارات', 'icon' => '🔔', 'route_prefix' => 'notifications',
                        'routes' => ['notifications.index', 'notifications.count', 'notifications.mini', 'notifications.go'],
                        'synonyms' => ['notifications', 'إشعارات', 'تنبيهاتي']],
                ]],
                'account' => ['label' => 'حسابي', 'order' => 5, 'destinations' => [
                    ['type' => 'center', 'center' => 'me', 'importance' => 'secondary'],
                    ['type' => 'personal', 'route' => 'profile.edit', 'guard' => 'authed', 'importance' => 'secondary',
                        'label' => 'ملفّي الشخصي', 'route_prefix' => 'profile', 'routes' => ['profile.edit', 'profile.2fa.codes.show'],
                        'synonyms' => ['profile', 'الملف الشخصي', 'حسابي', 'رموز الاسترداد', 'recovery codes']],
                    ['type' => 'personal', 'route' => 'prefs.edit', 'guard' => 'authed', 'importance' => 'secondary',
                        'label' => 'التخصيص', 'route_prefix' => 'prefs', 'synonyms' => ['preferences', 'التخصيص', 'تفضيلاتي', 'settings']],
                    ['type' => 'personal', 'route' => 'mysec.index', 'guard' => 'authed', 'importance' => 'secondary',
                        'label' => 'أماني وجلساتي', 'route_prefix' => 'mysec', 'synonyms' => ['security', 'أماني', 'جلساتي', '2fa']],
                    ['type' => 'personal', 'route' => 'stepup.show', 'guard' => 'authed', 'importance' => 'advanced',
                        'label' => 'تأكيد الهوية', 'route_prefix' => 'stepup', 'synonyms' => ['step up', 'تأكيد', 'otp']],
                ]],
            ],
        ],
    ],

    /* ────────────────────────────── المجالات التسعة ────────────────────────────── */
    // مفاتيحُ المجالات = مفاتيحُ hub_workspaces حرفياً (٨ عمل) + administration (نظام).
    'domains' => [

        // 1) 🏢 الكيانات والعلاقات
        'entities' => [
            'label' => 'الكيانات والعلاقات', 'icon' => '🏢', 'order' => 10, 'plane' => 'work',
            'workspace' => 'entities', 'nav_group' => 'الكيانات',
            'synonyms' => ['companies', 'clients', 'crm', 'عملاء', 'شركات', 'مشاريع', 'entities'],
            'sections' => [
                'companies' => ['label' => 'الشركات والمشاريع', 'order' => 1, 'destinations' => [
                    ['type' => 'module', 'module' => 'companies', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'projects', 'importance' => 'primary'],
                ]],
                'crm' => ['label' => 'العملاء والـCRM', 'order' => 2, 'destinations' => [
                    ['type' => 'module', 'module' => 'clients', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'engagements', 'importance' => 'primary'],
                    ['type' => 'center', 'center' => 'sales', 'importance' => 'secondary'],
                    ['type' => 'entity', 'route' => 'journey', 'guard' => 'journey', 'importance' => 'advanced',
                        'key' => 'journey', 
                        'contextual' => true, 'label' => 'رحلة العميل', 'route_prefix' => 'journey',
                        'synonyms' => ['journey', 'رحلة', 'العميل 360']],
                ]],
                'offerings' => ['label' => 'العروض والعلامات', 'order' => 3, 'destinations' => [
                    ['type' => 'module', 'module' => 'services', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'brands', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'competitors', 'importance' => 'secondary'],
                    ['type' => 'center', 'route' => 'market.index', 'guard' => 'market', 'importance' => 'secondary',
                        'key' => 'market', 'label' => 'السوق والمنافسون', 'icon' => '🔭',
                        'route_prefix' => 'market', 'routes' => ['market.index', 'market.rival', 'market.pages', 'market.pages.text', 'markets.index', 'markets.show'],
                        'synonyms' => ['market', 'منافس', 'أسعار المنافسين', 'السوق', 'مقارنة الأسعار', 'competitor prices', 'مراقبة صفحة', 'watched pages', 'دخول سوق جديد', 'ورقة دخول', 'market entry']],
                ]],
                'relationships' => ['label' => 'الأثر والعلاقات', 'order' => 4, 'destinations' => [
                    ['type' => 'center', 'center' => 'impact', 'importance' => 'advanced', 'center_relation' => ['digital']],
                    ['type' => 'center', 'route' => 'graph.explore', 'guard' => 'graph', 'importance' => 'advanced',
                        'key' => 'graph', 
                        'label' => 'مستكشف العلاقات', 'route_prefix' => 'graph', 'routes' => ['graph.explore', 'graph.expand'],
                        'synonyms' => ['graph', 'العلاقات', 'الشبكة', 'relationships']],
                ]],
            ],
        ],

        // 2) 🗂️ العمل والتسليم
        'work' => [
            'label' => 'العمل والتسليم', 'icon' => '🗂️', 'order' => 20, 'plane' => 'work',
            'workspace' => 'work', 'nav_group' => 'العمل',
            'synonyms' => ['work', 'delivery', 'tasks', 'مهام', 'تذاكر', 'أهداف', 'العمل'],
            'sections' => [
                'exec' => ['label' => 'المهام والتنفيذ', 'order' => 1, 'destinations' => [
                    ['type' => 'module', 'module' => 'tasks', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'updates', 'importance' => 'primary'],
                    // تقاريرُ العملِ اليوميّة (§121): مراكزُ كتالوجٍ من `hub_top_links` (مصدرُ
                    // الحقيقة الواحد للمراكز · P4)، فتظهر روابطَ مباشرةً في «الأدوات واللوحات»
                    // كـ«فريقي اليوم» تماماً — لا مدفونةً في صفحةِ مساحة. IA يرتّب لا يَحرُس.
                    ['type' => 'center', 'center' => 'myreport', 'importance' => 'primary',
                        'synonyms' => ['my report', 'تقريري', 'تقرير اليوم', 'daily report', 'today report']],
                    ['type' => 'center', 'center' => 'reportsc', 'importance' => 'primary',
                        'route_prefix' => 'reports', 'routes' => ['reports.index', 'reports.day'],
                        'synonyms' => ['reports', 'التقارير', 'تقارير العمل', 'daily reports', 'compliance', 'الامتثال']],
                    ['type' => 'center', 'center' => 'reportsr', 'importance' => 'secondary',
                        'synonyms' => ['review', 'المراجعة', 'reports review', 'مراجعة التقارير']],
                    // ملخّصُ الذكاء لكلِّ مشروع (ProjectReportDigest) — التفصيلُ تحت البادئة نفسِها
                    ['type' => 'center', 'center' => 'reportsp', 'importance' => 'secondary',
                        'route_prefix' => 'reports.projects', 'routes' => ['reports.projects', 'reports.projects.show'],
                        'synonyms' => ['project reports', 'تقارير المشاريع', 'تقارير حسب المشروع', 'ملخص التقارير', 'report digest', 'ai summary']],
                    // تقريرُ أداء الموظّف بالذكاء (EmployeePerformance) — التفصيلُ تحت البادئة نفسِها
                    ['type' => 'center', 'center' => 'perfai', 'importance' => 'secondary',
                        'route_prefix' => 'reports.performance', 'routes' => ['reports.performance', 'reports.performance.show'],
                        'synonyms' => ['performance', 'تقارير الأداء', 'تقرير الأداء', 'تقييم الأداء', 'employee performance', 'ai performance']],
                    ['type' => 'center', 'center' => 'attmonth', 'importance' => 'secondary',
                        'route_prefix' => 'reports.monthly', 'routes' => ['reports.monthly', 'reports.monthly.employee'],
                        'synonyms' => ['monthly', 'الحضور الشهري', 'شهري', 'كشف الحضور', 'المحاسب', 'attendance sheet', 'payroll attendance']],
                    ['type' => 'module', 'module' => 'designs', 'importance' => 'primary'],
                    // issues بيتُه الأساسيّ هنا (03 لم يُدرجه صراحةً في أقسام «العمل» — أُسند لِـexec)
                    ['type' => 'module', 'module' => 'issues', 'importance' => 'primary'],
                    // boards ظهورٌ ثانويّ (بيتُه الأساسيّ «مهامّي» — C2)
                    ['type' => 'center', 'route' => 'boards.index', 'guard' => 'boards', 'importance' => 'secondary',
                        'label' => 'اللوحات', 'center_relation' => ['mywork'], 'primary_at' => 'mywork'],
                ]],
                'support' => ['label' => 'التذاكر والدعم', 'order' => 2, 'destinations' => [
                    ['type' => 'module', 'module' => 'tickets', 'importance' => 'primary'],
                    ['type' => 'center', 'center' => 'support', 'importance' => 'primary'],
                ]],
                'meetings' => ['label' => 'الاجتماعات والقرارات', 'order' => 3, 'destinations' => [
                    ['type' => 'module', 'module' => 'meetings', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'decisions', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'approvals', 'importance' => 'secondary'],
                ]],
                'goals' => ['label' => 'الأهداف والخطة', 'order' => 4, 'destinations' => [
                    ['type' => 'center', 'route' => 'strategy.index', 'guard' => 'strategy', 'importance' => 'secondary',
                        'key' => 'strategy', 'label' => 'الخطة الاستراتيجية', 'icon' => '🧭',
                        'route_prefix' => 'strategy', 'routes' => ['strategy.index', 'strategy.show', 'strategy.edit', 'strategy.difference', 'strategy.review'],
                        'synonyms' => ['strategy', 'خطة', 'استراتيجية', 'مبادرات', 'swot', 'مراجعة الخطة']],
                    ['type' => 'center', 'route' => 'value.index', 'guard' => 'value', 'importance' => 'secondary',
                        'key' => 'value', 'label' => 'قيمة التحسينات', 'icon' => '📐',
                        'route_prefix' => 'value', 'routes' => ['value.index', 'value.show'],
                        'synonyms' => ['value', 'أثر التحسين', 'خط الأساس', 'قبل وبعد', 'المتوقع والمتحقق', 'العائد', 'improvement value', 'baseline']],
                    ['type' => 'center', 'route' => 'capital.index', 'guard' => 'capital', 'importance' => 'secondary',
                        'key' => 'capital', 'label' => 'أين نضع المال', 'icon' => '⚖️',
                        'route_prefix' => 'capital', 'routes' => ['capital.index'],
                        'synonyms' => ['خيارات رأس المال', 'استثمار', 'مقارنة الشركات', 'capital allocation', 'group comparison', 'investment options']],
                    ['type' => 'center', 'route' => 'processes.index', 'guard' => 'value', 'importance' => 'secondary',
                        'key' => 'processes', 'label' => 'أين يقف العمل', 'icon' => '⏳',
                        'route_prefix' => 'processes', 'routes' => ['processes.index', 'processes.show'],
                        'synonyms' => ['processes', 'العمليات', 'المراحل', 'زمن المعالجة', 'اختناق', 'مهلة المرحلة', 'bottleneck', 'cycle time']],
                    ['type' => 'module', 'module' => 'okrs', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'krs', 'importance' => 'primary'],
                    ['type' => 'center', 'center' => 'okrb', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'feats', 'importance' => 'primary'],
                    ['type' => 'center', 'center' => 'delivery', 'importance' => 'secondary',
                        'route_prefix' => 'delivery', 'routes' => ['delivery', 'delivery.psa']],
                ]],
                'requests' => ['label' => 'الطلبات والإشراف', 'order' => 5, 'destinations' => [
                    ['type' => 'module', 'module' => 'requests', 'importance' => 'secondary'],
                    ['type' => 'center', 'route' => 'oversight.index', 'guard' => 'oversight', 'importance' => 'advanced',
                        'key' => 'oversight', 
                        'label' => 'رقابة الاتصالات', 'route_prefix' => 'oversight', 'routes' => ['oversight.index', 'oversight.show'],
                        'synonyms' => ['oversight', 'الرقابة', 'الإشراف']],
                ]],
            ],
        ],

        // 3) 💰 المالية والمشتريات
        'finance' => [
            'label' => 'المالية والمشتريات', 'icon' => '💰', 'order' => 30, 'plane' => 'work',
            'workspace' => 'finance', 'nav_group' => 'المالية والمشتريات',
            'synonyms' => ['finance', 'money', 'مالية', 'فواتير', 'موردون', 'مشتريات', 'ميزانية'],
            'sections' => [
                'invoices' => ['label' => 'الفواتير والمحاسبة', 'order' => 1, 'destinations' => [
                    ['type' => 'module', 'module' => 'fin', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'entries', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'accounts2', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'banks', 'importance' => 'secondary'],
                ]],
                'quotes' => ['label' => 'العروض وأوامر التغيير', 'order' => 2, 'destinations' => [
                    ['type' => 'module', 'module' => 'quotes', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'changeorders', 'importance' => 'primary'],
                ]],
                'budgets' => ['label' => 'الميزانيات والتكاليف', 'order' => 3, 'destinations' => [
                    ['type' => 'module', 'module' => 'budgets', 'importance' => 'primary'],
                    // الموازنةُ والتوقعُ والنقدُ القادم من مرآة أودو، لمن فُعّل لشركته
                    ['type' => 'center', 'route' => 'companyoutlook.index', 'guard' => 'company_outlook', 'importance' => 'secondary',
                        'key' => 'companyoutlook', 'label' => 'إلى أين نتجه', 'icon' => '🧭',
                        'route_prefix' => 'companyoutlook', 'routes' => ['companyoutlook.index', 'companyoutlook.budget'],
                        'synonyms' => ['forecast', 'budget', 'cash flow', 'توقع المبيعات', 'التوقعات', 'النقد القادم', 'التدفق النقدي', 'ماذا لو', 'موازنة المؤشرات', 'what if']],
                    ['type' => 'module', 'module' => 'costc', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'recur', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'subs', 'importance' => 'secondary'],
                    ['type' => 'center', 'center' => 'costs', 'importance' => 'secondary'],
                    ['type' => 'center', 'center' => 'svccosts', 'importance' => 'secondary'],
                ]],
                'procurement' => ['label' => 'المشتريات والموردون', 'order' => 4, 'destinations' => [
                    ['type' => 'module', 'module' => 'suppliers', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'purchases', 'importance' => 'primary'],
                    ['type' => 'center', 'center' => 'supscores', 'importance' => 'secondary'],
                    // ماذا سينفد ومتى — من مخزون أودو المستورد، لمن فُعّل لشركته
                    ['type' => 'center', 'route' => 'companystock.index', 'guard' => 'company_stock', 'importance' => 'secondary',
                        'key' => 'companystock', 'label' => 'ماذا سينفد ومتى', 'icon' => '📦',
                        'route_prefix' => 'companystock', 'routes' => ['companystock.index', 'companystock.item'],
                        'synonyms' => ['stock out', 'reorder', 'نفاد المخزون', 'إعادة الطلب', 'تغطية المخزون', 'مخزون أودو', 'odoo stock']],
                ]],
                'reports' => ['label' => 'التقارير والتسعير', 'order' => 5, 'destinations' => [
                    ['type' => 'center', 'center' => 'finrep', 'importance' => 'secondary'],
                    // كتالوجُ التقارير: يظهر لمن يفتح تقريراً واحداً منه على الأقلّ
                    ['type' => 'center', 'route' => 'reportcenter.index', 'guard' => 'report_center', 'importance' => 'secondary',
                        'key' => 'reportcenter', 'label' => 'كلُّ التقارير', 'icon' => '📊',
                        'route_prefix' => 'reportcenter', 'routes' => ['reportcenter.index', 'reportcenter.show'],
                        'synonyms' => ['reports', 'تقارير', 'كتالوج التقارير', 'تقرير محفوظ', 'جدولة تقرير', 'report catalogue', 'scheduled report']],
                    // مبيعاتُ الشركة من مرآة أودو — يظهر لمن تُقرأ له شركةٌ مفعَّلة (وللمالك كي يعرف ما ينقص)
                    ['type' => 'center', 'route' => 'companysales.index', 'guard' => 'company_sales', 'importance' => 'secondary',
                        'key' => 'companysales', 'label' => 'مبيعات الشركة', 'icon' => '🧾',
                        'route_prefix' => 'companysales', 'routes' => ['companysales.index', 'companysales.evidence', 'companysales.classes'],
                        'synonyms' => ['sales', 'مبيعات', 'مبيعات الشركة', 'المبيعات المؤكدة', 'المفوتر', 'company sales', 'odoo sales']],
                    // ما طلبه العملاء في المتاجر المتصلة، ومراجعةُ ما بين المصادر — لمن فُعّلت لشركته
                    ['type' => 'center', 'route' => 'storesales.index', 'guard' => 'store_sales', 'importance' => 'secondary',
                        'key' => 'storesales', 'label' => 'المطلوب في المتاجر', 'icon' => '🛒',
                        'route_prefix' => 'storesales', 'routes' => ['storesales.index'],
                        'synonyms' => ['متجر', 'متاجر', 'طلبات المتاجر', 'المطلوب', 'store orders', 'online orders', 'shopify sales']],
                    ['type' => 'center', 'route' => 'sourcereview.index', 'guard' => 'source_review', 'importance' => 'secondary',
                        'key' => 'sourcereview', 'label' => 'مراجعة المصادر', 'icon' => '🔗',
                        'route_prefix' => 'sourcereview', 'routes' => ['sourcereview.index', 'sourcereview.case', 'sourcereview.record'],
                        'synonyms' => ['ربط الطلبات', 'ما لا يتفق', 'مطابقة المتاجر', 'مطابقة الدفعات', 'فروق المصادر', 'reconciliation', 'matching', 'identity']],
                    ['type' => 'center', 'route' => 'outside.index', 'guard' => 'owner', 'importance' => 'advanced',
                        'key' => 'outside', 'label' => 'القراءة من الإنترنت', 'icon' => '🌐',
                        'route_prefix' => 'outside', 'routes' => ['outside.index'],
                        'synonyms' => ['إيقاف القراءة', 'مواقع ممنوعة', 'حدود القراءة', 'روبوت', 'kill switch', 'robots', 'crawl', 'blocked sites']],
                    ['type' => 'center', 'route' => 'sourcerules.index', 'guard' => 'owner', 'importance' => 'advanced',
                        'key' => 'sourcerules', 'label' => 'قواعد المصادر', 'icon' => '📐',
                        'route_prefix' => 'sourcerules', 'routes' => ['sourcerules.index'],
                        'synonyms' => ['المتكلم المعتمد', 'مدة الحفظ', 'نسيان شخص', 'source authority', 'retention', 'forget']],
                    ['type' => 'center', 'route' => 'companybooks.index', 'guard' => 'company_books', 'importance' => 'secondary',
                        'key' => 'companybooks', 'label' => 'دفاتر الشركة', 'icon' => '📒',
                        'route_prefix' => 'companybooks', 'routes' => ['companybooks.index', 'companybooks.statement', 'companybooks.aging', 'companybooks.lines', 'companybooks.receipts', 'companybooks.audit', 'companybooks.finding', 'companybooks.kinds'],
                        'synonyms' => ['books', 'دفاتر', 'دفاتر الشركة', 'قائمة الدخل', 'المصروفات بأنواعها', 'تصنيف الحسابات', 'الميزانية العمومية', 'ميزان المراجعة', 'أعمار الذمم', 'التحصيل', 'company books', 'balance sheet', 'aged receivables']],
                    ['type' => 'center', 'route' => 'companychanges.index', 'guard' => 'company_changes', 'importance' => 'secondary',
                        'key' => 'companychanges', 'label' => 'ما تغيّر', 'icon' => '🔎',
                        'route_prefix' => 'companychanges', 'routes' => ['companychanges.index', 'companychanges.show'],
                        'synonyms' => ['ما تغير', 'هامش الربح', 'مصروف غير معتاد', 'دفعة كبيرة', 'اعتماد على عميل', 'سعر المورد', 'what changed', 'margin', 'concentration']],
                    ['type' => 'center', 'route' => 'companycustomers.index', 'guard' => 'company_sales', 'importance' => 'secondary',
                        'key' => 'companycustomers', 'label' => 'عملاؤنا ومن نخسره', 'icon' => '👥',
                        'route_prefix' => 'companycustomers', 'routes' => ['companycustomers.index', 'companycustomers.records'],
                        'synonyms' => ['rfm', 'churn', 'شرائح العملاء', 'عملاء توقفوا', 'اشتراكات أودو', 'odoo customers', 'subscriptions']],
                    ['type' => 'center', 'route' => 'sources.quality', 'guard' => 'source_quality', 'importance' => 'secondary',
                        'key' => 'sourcequality', 'label' => 'جودة المصادر', 'icon' => '🔎',
                        'route_prefix' => 'sources', 'routes' => ['sources.quality', 'sources.months'],
                        'synonyms' => ['جودة البيانات', 'مطابقة أودو', 'اكتمال الاستيراد', 'data quality', 'reconciliation', 'odoo check']],
                    ['type' => 'center', 'route' => 'closing.index', 'guard' => 'period_closing', 'importance' => 'secondary',
                        'key' => 'closing', 'label' => 'إقفال الفترات', 'icon' => '🔒',
                        'route_prefix' => 'closing', 'routes' => ['closing.index'],
                        'synonyms' => ['إقفال الشهر', 'قفل الدفاتر', 'إعادة فتح الفترة', 'period close', 'month end']],
                    ['type' => 'center', 'route' => 'companygroups.index', 'guard' => 'company_groups', 'importance' => 'secondary',
                        'key' => 'companygroups', 'label' => 'مجموعات الشركات', 'icon' => '🏢',
                        'route_prefix' => 'companygroups', 'routes' => ['companygroups.index', 'companygroups.show', 'companygroups.statement', 'companygroups.setup', 'companygroups.entries', 'companygroups.run'],
                        'synonyms' => ['مجموعة', 'الشركة الأم', 'الشركات التابعة', 'توحيد القوائم', 'القوائم الموحدة', 'consolidation', 'group', 'subsidiaries']],
                    // كشوفُ البنوك والجداولُ التي يحضرها الناس: لمن يحمل مفتاحَ `connect` على وحدة apis في شركةٍ مفعَّلة
                    ['type' => 'center', 'route' => 'sources.files.index', 'guard' => 'source_files', 'importance' => 'secondary',
                        'key' => 'sourcefiles', 'label' => 'الكشوف والجداول', 'icon' => '📥',
                        'route_prefix' => 'sources.files', 'routes' => ['sources.files.index', 'sources.files.show', 'sources.files.template'],
                        'synonyms' => ['كشف بنكي', 'كشف حساب', 'استيراد كشف', 'ملفات المصادر', 'جدول من مورّد', 'كشف تحصيلات', 'ofx', 'mt940', 'camt', 'bank statement', 'statement import', 'csv import']],
                    // pricing مركزٌ بيتُه Finance (تجاريّ)؛ وحدةُ plans (بياناته) بيتُها Knowledge — كائنان (03 §3 ملاحظة)
                    ['type' => 'center', 'center' => 'pricing', 'importance' => 'secondary'],
                ]],
            ],
        ],

        // 4) 👥 الموظفون والموارد البشرية — مساحة hr
        'hr' => [
            'label' => 'الموظفون والموارد البشرية', 'icon' => '👥', 'order' => 40, 'plane' => 'work',
            'workspace' => 'hr', 'nav_group' => 'الموارد البشرية',
            'synonyms' => ['hr', 'people', 'موظفون', 'موارد بشرية', 'رواتب', 'حضور', 'إجازات'],
            'sections' => [
                'files' => ['label' => 'ملفات الموظفين', 'order' => 1, 'destinations' => [
                    ['type' => 'module', 'module' => 'hr', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'hrlog', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'skills', 'importance' => 'secondary'],
                    ['type' => 'center', 'center' => 'teamdir', 'importance' => 'secondary'],
                    ['type' => 'center', 'center' => 'staff', 'importance' => 'secondary'],
                    ['type' => 'entity', 'route' => 'portal.employee', 'guard' => 'portal_employee', 'importance' => 'advanced',
                        'key' => 'portal_employee', 
                        'contextual' => true, 'label' => 'ملفّ موظّف', 'synonyms' => ['employee', 'ملف موظف', 'employee 360']],
                ]],
                'attendance' => ['label' => 'الحضور والإجازات', 'order' => 2, 'destinations' => [
                    ['type' => 'module', 'module' => 'attend', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'leaves', 'importance' => 'primary'],
                ]],
                'payroll' => ['label' => 'الرواتب والتوظيف', 'order' => 3, 'destinations' => [
                    ['type' => 'module', 'module' => 'payroll', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'recruit', 'importance' => 'secondary'],
                ]],
                'workforce' => ['label' => 'القوى والأداء', 'order' => 4, 'destinations' => [
                    // **مقعدُ الموظّف** (بلاغُ المالك): المحطةُ تُسأل من هنا كما تُسأل من
                    // مساحةِ التقنية — بيتان لوحدةٍ واحدةٍ في الخريطة، ومدخلٌ واحدٌ في الشريط.
                    ['type' => 'module', 'module' => 'stations', 'importance' => 'secondary',
                     'label' => 'المحطات (مقاعد الموظفين)'],
                    ['type' => 'center', 'center' => 'workteam', 'importance' => 'secondary'],
                    ['type' => 'center', 'route' => 'workforce.overview', 'guard' => 'workforce_overview', 'importance' => 'advanced',
                        'key' => 'workforce_overview', 
                        'label' => 'نظرة القوى العاملة', 'route_prefix' => 'workforce', 'synonyms' => ['workforce', 'القوى العاملة']],
                    ['type' => 'center', 'center' => 'capacity', 'importance' => 'advanced'],
                    ['type' => 'center', 'center' => 'perf', 'importance' => 'advanced'],
                    ['type' => 'center', 'route' => 'custody.wallet.center', 'guard' => 'custody_wallet', 'importance' => 'secondary',
                        'key' => 'custody_wallet', 
                        'label' => 'محفظة العهدة', 'route_prefix' => 'custody.wallet',
                        'routes' => ['custody.wallet.center', 'custody.wallet.employee'],
                        'synonyms' => ['custody wallet', 'عهدة مالية', 'محفظة الموظف']],
                ]],
            ],
        ],

        // 5) 💠 التقنية والبنية الرقمية — مساحة digital (+ يتيمان: endpoints, stations)
        'digital' => [
            'label' => 'التقنية والبنية الرقمية', 'icon' => '💠', 'order' => 50, 'plane' => 'work',
            'workspace' => 'digital', 'nav_group' => 'الأصول الرقمية',
            'synonyms' => ['technology', 'digital', 'تقنية', 'سيرفرات', 'تطبيقات', 'كود', 'بنية'],
            'sections' => [
                'apps' => ['label' => 'التطبيقات والكود', 'order' => 1, 'destinations' => [
                    ['type' => 'module', 'module' => 'apps', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'code', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'deploys', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'deps', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'changes', 'importance' => 'secondary'],
                    ['type' => 'center', 'center' => 'codehub', 'importance' => 'secondary'],
                    ['type' => 'center', 'center' => 'appsproj', 'importance' => 'secondary', 'center_relation' => ['entities']],
                    ['type' => 'center', 'center' => 'appq', 'importance' => 'secondary'],
                    ['type' => 'entity', 'route' => 'apps.center', 'guard' => 'apps_center', 'importance' => 'advanced',
                        'key' => 'apps_center', 
                        'contextual' => true, 'label' => 'مركز التطبيق', 'synonyms' => ['app center', 'مركز التطبيق']],
                    ['type' => 'entity', 'route' => 'odoo.project', 'guard' => 'odoo_project', 'importance' => 'advanced',
                        'key' => 'odoo_project', 
                        'contextual' => true, 'label' => 'أودو للمشروع', 'route_prefix' => 'odoo',
                        'synonyms' => ['odoo', 'أودو']],
                ]],
                'infra' => ['label' => 'البنية التحتية', 'order' => 2, 'destinations' => [
                    ['type' => 'module', 'module' => 'servers', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'domains', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'websites', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'dbs', 'importance' => 'secondary'],
                    // endpoints — يتيمٌ أُسند هنا (مركزٌ مستقلّ /endpoints يُمثّل الوحدةَ ذاتها)
                    ['type' => 'center', 'route' => 'endpoints.index', 'guard' => 'endpoints', 'importance' => 'primary',
                        'key' => 'endpoints_center', 
                        'module' => 'endpoints', 'label' => 'النقاط الطرفية', 'route_prefix' => 'endpoints',
                        'routes' => ['endpoints.index', 'endpoints.show'], 'synonyms' => ['endpoints', 'النقاط الطرفية', 'الأجهزة']],
                    ['type' => 'center', 'route' => 'endpoints.releases', 'guard' => 'endpoints_releases', 'importance' => 'advanced',
                        'key' => 'endpoints_releases', 
                        'label' => 'إصدارات الوكيل', 'routes' => ['endpoints.releases', 'endpoints.releases.download'],
                        'synonyms' => ['agent releases', 'إصدارات الوكيل']],
                    // stations انتقلت إلى مجال «الموارد البشرية» (بلاغُ المالك): المحطةُ
                    // **مقعدُ موظّف** لا أصلٌ تقنيٌّ صرف، ومن يسأل عنها يسأل من هناك.
                    // والجانبُ التقنيُّ للأجهزة تخدمه `endpoints` ومركزُها في هذا المجال.
                    // (خريطةُ المعلومات تفرض **بيتاً واحداً** لكلِّ وحدة — IaFinalAuditTest.)
                ]],
                'accounts' => ['label' => 'الحسابات والاتصالات', 'order' => 3, 'destinations' => [
                    ['type' => 'module', 'module' => 'accounts', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'emails', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'phones', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'carriers', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'vault', 'importance' => 'secondary'],
                ]],
                'integrations' => ['label' => 'التكاملات والحوادث', 'order' => 4, 'destinations' => [
                    ['type' => 'module', 'module' => 'apis', 'importance' => 'secondary'],
                    // المتجر والإعلان والدفع والشحن كما يقرؤها الهَب لشركاته. وأودو في «جودة المصادر»
                    ['type' => 'center', 'route' => 'connect.index', 'guard' => 'connect', 'importance' => 'secondary',
                        'key' => 'connect', 'label' => 'الموصلات', 'icon' => '🔌',
                        // والثلاثةُ الأخيرةُ صفحاتٌ يعيدها فعل: ما جُرّب، وعنوانُ رسائلَ أو سرُّه يُعرض مرّة
                        'route_prefix' => 'connect', 'routes' => ['connect.index', 'connect.catalogue', 'connect.provider', 'connect.account', 'connect.source', 'connect.back',
                            'connect.account.test', 'connect.source.door', 'connect.source.door.secret'],
                        'synonyms' => ['موصل', 'موصلات', 'ربط متجر', 'مصادر الشركة', 'connect', 'connectors', 'shopify', 'متجر', 'بوابة دفع', 'حساب إعلاني']],
                    ['type' => 'center', 'route' => 'connectbuild.index', 'guard' => 'connect_build', 'importance' => 'secondary',
                        'key' => 'connectbuild', 'label' => 'كتابة الموصلات', 'icon' => '🧩', 'route_prefix' => 'connectbuild', 'routes' => ['connectbuild.index', 'connectbuild.draft', 'connectbuild.version'],
                        'synonyms' => ['موصل جديد', 'كتابة موصل', 'openapi', 'swagger', 'connector builder']],
                    // incidents بيتُه الأساسيّ هنا؛ يظهر منظوراً ثانويّاً في كتالوج الإدارة (center_relation)
                    ['type' => 'module', 'module' => 'incidents', 'importance' => 'secondary', 'center_relation' => ['administration']],
                ]],
                'social' => ['label' => 'السوشال والرقمنة', 'order' => 5, 'destinations' => [
                    ['type' => 'module', 'module' => 'social', 'importance' => 'secondary'],
                    ['type' => 'module', 'module' => 'posts', 'importance' => 'secondary'],
                    ['type' => 'center', 'route' => 'marketing.index', 'guard' => 'marketing', 'importance' => 'secondary',
                        'key' => 'marketing', 'label' => 'الحملات والتجارب', 'icon' => '📣',
                        'route_prefix' => 'marketing', 'routes' => ['marketing.index', 'marketing.campaign', 'marketing.experiment'],
                        'synonyms' => ['حملة', 'حملات', 'عائد الإعلان', 'كلفة الإعلان', 'تجربة', 'campaigns', 'roas', 'experiments']],
                    ['type' => 'center', 'center' => 'social', 'importance' => 'secondary', 'center_relation' => ['knowledge']],
                    ['type' => 'center', 'center' => 'dassets', 'importance' => 'secondary'],
                    ['type' => 'center', 'route' => 'presence.index', 'guard' => 'presence', 'importance' => 'secondary',
                        'key' => 'presence', 'label' => 'الحضور الرقمي', 'icon' => '🌐',
                        'route_prefix' => 'presence', 'routes' => ['presence.index'],
                        'synonyms' => ['presence', 'مواقعنا', 'الموقع متوقف', 'شهادة الموقع', 'حساباتنا', 'online presence', 'website down']],
                ]],
            ],
        ],

        // 6) 📜 الأصول والعقود والامتثال — مساحة legalws
        'legalws' => [
            'label' => 'الأصول والعقود والامتثال', 'icon' => '📜', 'order' => 60, 'plane' => 'work',
            'workspace' => 'legalws', 'nav_group' => 'الأصول والعقود',
            'synonyms' => ['legal', 'assets', 'contracts', 'compliance', 'أصول', 'عقود', 'امتثال', 'عهد', 'مخزون'],
            'sections' => [
                'assets' => ['label' => 'الأصول والعهد', 'order' => 1, 'destinations' => [
                    ['type' => 'module', 'module' => 'assets', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'assetlog', 'importance' => 'secondary'],
                    ['type' => 'center', 'center' => 'custody', 'importance' => 'primary',
                        'routes' => ['custody.catalog', 'custody.category', 'custody.label', 'custody.spec', 'custody.permit.doc']],
                    ['type' => 'center', 'center' => 'assetlife', 'importance' => 'secondary'],
                    ['type' => 'center', 'center' => 'identity', 'importance' => 'secondary', 'route_prefix' => 'identity',
                        'routes' => ['identity.center', 'identity.labels', 'identity.resolve', 'identity.product.label']],
                ]],
                'inventory' => ['label' => 'المخزون والمنتجات', 'order' => 2, 'destinations' => [
                    ['type' => 'module', 'module' => 'products', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'stock', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'stockmv', 'importance' => 'secondary'],
                    ['type' => 'center', 'route' => 'inventory.center', 'guard' => 'inventory', 'importance' => 'primary',
                        'key' => 'inventory', 
                        'label' => 'مركز الجرد', 'route_prefix' => 'inventory', 'routes' => ['inventory.center', 'inventory.show'],
                        'synonyms' => ['inventory', 'الجرد', 'جرد المخزون']],
                ]],
                'contracts' => ['label' => 'العقود والتوقيع', 'order' => 3, 'destinations' => [
                    ['type' => 'module', 'module' => 'contracts', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'obligations', 'importance' => 'secondary'],
                    ['type' => 'center', 'route' => 'terms.index', 'guard' => 'contract_terms', 'importance' => 'secondary',
                        'key' => 'contractterms', 'label' => 'بنود العقود', 'icon' => '📑',
                        'route_prefix' => 'terms', 'routes' => ['terms.index', 'terms.show'],
                        'synonyms' => ['شروط العقد', 'دفعات العقد', 'دفعة لم تفوتر', 'سعر العقد', 'contract terms', 'instalments']],
                    ['type' => 'center', 'center' => 'legal', 'importance' => 'primary'],
                    ['type' => 'center', 'center' => 'esign', 'importance' => 'primary', 'route_prefix' => 'esign',
                        'routes' => ['esign.index', 'esign.edit', 'esign.tpl.edit', 'esign.doc', 'esign.pdf', 'esign.cert'],
                        'mobile' => 'web-only'],
                ]],
                'compliance' => ['label' => 'الملكية والامتثال', 'order' => 4, 'destinations' => [
                    ['type' => 'module', 'module' => 'ip', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'compliance', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'cases', 'importance' => 'primary', 'synonyms' => ['cases', 'قضية', 'دعوى', 'نزاع', 'محكمة', 'جلسة', 'مخالفة', 'محام']],
                    ['type' => 'module', 'module' => 'letters', 'importance' => 'primary', 'synonyms' => ['letters', 'correspondence', 'مراسلة', 'كتاب رسمي', 'خطاب', 'وارد', 'صادر', 'إشعار', 'غرامة', 'استدعاء', 'رد على جهة']],
                    ['type' => 'module', 'module' => 'acts', 'importance' => 'secondary', 'synonyms' => ['minutes', 'محضر', 'جمعية', 'مجلس الإدارة', 'أرباح', 'توزيعات', 'رأس المال', 'نقل حصص']],
                    ['type' => 'center', 'center' => 'compb', 'importance' => 'primary'],
                    ['type' => 'center', 'route' => 'entitytaxes.index', 'guard' => 'entity_taxes', 'importance' => 'secondary',
                        'key' => 'entitytaxes', 'label' => 'ضرائب الكيانات', 'icon' => '🧾',
                        'route_prefix' => 'entitytaxes', 'routes' => ['entitytaxes.index'],
                        'synonyms' => ['ضريبة', 'إقرار ضريبي', 'زكاة', 'مخصص ضريبة', 'tax', 'tax return', 'vat', 'corporate tax']],
                    ['type' => 'center', 'route' => 'intercompany.index', 'guard' => 'intercompany', 'importance' => 'secondary',
                        'key' => 'intercompany', 'label' => 'اتفاقات الشركات بينها', 'icon' => '🤝',
                        'route_prefix' => 'intercompany', 'routes' => ['intercompany.index'],
                        'synonyms' => ['بين الشركات', 'اتفاق داخلي', 'تسعير المعاملات', 'أطراف ذات علاقة', 'intercompany', 'related party', 'transfer pricing']],
                    ['type' => 'center', 'center' => 'lawc', 'importance' => 'primary',
                        'route_prefix' => 'law', 'routes' => ['law.index', 'law.create', 'law.entity', 'law.edit', 'law.company', 'law.fact', 'law.rules.packs', 'law.rules.pack', 'law.rules.version', 'law.rules.edit', 'law.rules.people', 'law.rules.entity', 'law.rules.drafting', 'law.rules.compare', 'law.rules.entering'],
                        'synonyms' => ['legal entity', 'كيان', 'كيان قانوني', 'ملاك', 'مساهمون', 'مدير', 'رأس المال', 'سجل تجاري', 'مستفيد نهائي', 'قواعد قانونية', 'قانون', 'legal rules']],
                ]],
            ],
        ],

        // 7) 🧭 العمليات الميدانية — مساحة fieldops
        'fieldops' => [
            'label' => 'العمليات الميدانية', 'icon' => '🧭', 'order' => 70, 'plane' => 'work',
            'workspace' => 'fieldops', 'nav_group' => 'العمليات الميدانية',
            'synonyms' => ['field', 'ميدان', 'زيارات', 'مناطق', 'مندوبون', 'hcp'],
            'sections' => [
                'network' => ['label' => 'الشبكة الميدانية', 'order' => 1, 'destinations' => [
                    ['type' => 'module', 'module' => 'hcps', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'facilities', 'importance' => 'primary'],
                ]],
                'territories' => ['label' => 'المناطق والتغطية', 'order' => 2, 'destinations' => [
                    ['type' => 'module', 'module' => 'territories', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'terrassigns', 'importance' => 'primary'],
                ]],
                'cycles' => ['label' => 'الدورات والزيارات', 'order' => 3, 'destinations' => [
                    ['type' => 'module', 'module' => 'cycles', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'visits', 'importance' => 'primary'],
                    ['type' => 'center', 'route' => 'field.dashboard', 'guard' => 'field', 'importance' => 'primary',
                        'key' => 'field', 
                        'label' => 'لوحة المشرف الميدانيّ', 'route_prefix' => 'field',
                        'routes' => ['field.dashboard', 'field.route', 'field.sessions'],
                        'synonyms' => ['field', 'المشرف الميداني', 'الميدان']],
                ]],
            ],
        ],

        // 8) 📚 المعرفة والمستندات — مساحة knowledge
        'knowledge' => [
            'label' => 'المعرفة والمستندات', 'icon' => '📚', 'order' => 80, 'plane' => 'work',
            'workspace' => 'knowledge', 'nav_group' => 'المعرفة والملفات',
            'synonyms' => ['knowledge', 'docs', 'معرفة', 'مستندات', 'ملفات', 'سياسات', 'أفكار', 'إعلام'],
            'sections' => [
                'kb' => ['label' => 'قاعدة المعرفة', 'order' => 1, 'destinations' => [
                    ['type' => 'module', 'module' => 'kb', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'ideas', 'importance' => 'primary'],
                    ['type' => 'center', 'center' => 'innov', 'importance' => 'primary', 'center_relation' => ['work']],
                ]],
                'files' => ['label' => 'الملفات والمستندات', 'order' => 2, 'destinations' => [
                    ['type' => 'module', 'module' => 'files', 'importance' => 'primary'],
                ]],
                'policies' => ['label' => 'السياسات والإقرارات', 'order' => 3, 'destinations' => [
                    ['type' => 'module', 'module' => 'policies', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'policyacks', 'importance' => 'secondary'],
                    ['type' => 'center', 'center' => 'polb', 'importance' => 'primary'],
                ]],
                'media' => ['label' => 'الإعلام والفعاليات', 'order' => 4, 'destinations' => [
                    ['type' => 'module', 'module' => 'media', 'importance' => 'primary'],
                    ['type' => 'module', 'module' => 'events', 'importance' => 'primary'],
                    ['type' => 'center', 'center' => 'mediac', 'importance' => 'primary'],
                ]],
                'alerts' => ['label' => 'التنبيهات والباقات', 'order' => 5, 'destinations' => [
                    ['type' => 'module', 'module' => 'rules', 'importance' => 'secondary'],
                    // plans (pricing_plans) بيتُه هنا؛ مركزُ pricing التجاريّ بيتُه Finance — كائنان
                    ['type' => 'module', 'module' => 'plans', 'importance' => 'secondary'],
                ]],
            ],
        ],

        // 9) ⚙️ الإدارة والنظام — سطحُ النظام (شريط الترس). يظهر فقط لمن يملكه (حارسُ المجال admin_bar).
        'administration' => [
            'label' => 'الإدارة والنظام', 'icon' => '⚙️', 'order' => 90, 'plane' => 'system',
            'guard' => 'admin_bar',                       // شرطُ ظهورِ شريط الإدارة (layouts/app.blade.php:142)
            'synonyms' => ['admin', 'system', 'إدارة', 'نظام', 'إعدادات', 'أمان', 'مستخدمون'],
            'sections' => [
                'security' => ['label' => 'الأمن والرقابة', 'order' => 1, 'destinations' => [
                    ['type' => 'admin', 'admin' => 'audit', 'importance' => 'primary', 'route_prefix' => 'audit',
                        'routes' => ['audit.index', 'audit.coverage', 'audit.show']],
                    ['type' => 'admin', 'admin' => 'security', 'importance' => 'primary', 'route_prefix' => 'security'],
                    ['type' => 'admin', 'admin' => 'activity', 'importance' => 'secondary', 'route_prefix' => 'activity',
                        'routes' => ['activity.index', 'activity.show']],
                    ['type' => 'admin', 'admin' => 'dataroom', 'importance' => 'secondary', 'route_prefix' => 'dataroom'],
                ]],
                'ops' => ['label' => 'التشغيل والمراقبة', 'order' => 2, 'destinations' => [
                    ['type' => 'admin', 'admin' => 'control', 'importance' => 'primary', 'route_prefix' => 'control'],
                    ['type' => 'admin', 'admin' => 'ops', 'importance' => 'primary', 'route_prefix' => 'ops',
                        'routes' => ['ops.index', 'ops.health', 'ops.runbooks']],
                    ['type' => 'admin', 'admin' => 'errors', 'importance' => 'secondary', 'route_prefix' => 'errors',
                        'routes' => ['errors.index', 'errors.logs', 'errors.show']],
                    ['type' => 'admin', 'admin' => 'alerts', 'importance' => 'secondary'],   // route alerts.center
                    // مركزُ منصّة تطبيق الهاتف (يلفُّ كتالوجَ الجوال — يشارك في الشريط/البحث/الخريطة)
                    ['type' => 'admin', 'admin' => 'mobileplatform', 'importance' => 'primary',
                        'route_prefix' => 'mobileplatform', 'routes' => ['mobileplatform.index'],
                        'synonyms' => ['mobile', 'الجوال', 'الهاتف', 'push', 'app-config', 'deep links', 'الروابط العميقة', 'الجلسات']],
                    // incidents منظورٌ تشغيليّ ثانويّ (بيتُه الأساسيّ Technology — primary_at)
                    ['type' => 'admin', 'admin' => 'incidents', 'importance' => 'advanced', 'primary_at' => 'digital'],
                    // restores — يتيمٌ أُسند هنا؛ وحدةٌ (m.index) SYSTEM_ONLY بحارس hub_can
                    ['type' => 'module', 'module' => 'restores', 'importance' => 'advanced', 'label' => 'اختبارات الاستعادة',
                        'tag' => 'SYSTEM_ONLY'],
                    ['type' => 'system', 'route' => 'system.trace', 'guard' => 'owner', 'importance' => 'advanced',
                        'key' => 'system_trace', 
                        'label' => 'تتبّع النظام', 'route_prefix' => 'system'],
                ]],
                'quality' => ['label' => 'الجودة والحوكمة', 'order' => 3, 'destinations' => [
                    ['type' => 'admin', 'admin' => 'quality', 'importance' => 'primary', 'route_prefix' => 'quality'],
                    ['type' => 'admin', 'admin' => 'fields', 'importance' => 'primary', 'route_prefix' => 'fields'],
                    ['type' => 'admin', 'admin' => 'flows', 'importance' => 'primary', 'route_prefix' => 'flows',
                        'routes' => ['flows.index', 'flows.edit', 'flows.sandbox']],
                ]],
                'settings' => ['label' => 'الإعدادات والتكاملات', 'order' => 4, 'destinations' => [
                    ['type' => 'admin', 'admin' => 'settings', 'importance' => 'primary', 'route_prefix' => 'settings',
                        'routes' => ['settings.edit', 'settings.export']],
                    // سجلُّ القدرات — الإدارة ← التهيئة ← القدرات (guard من hub_admin_links['features'] = المالك)
                    ['type' => 'admin', 'admin' => 'features', 'importance' => 'primary', 'route_prefix' => 'features',
                        'routes' => ['features.index', 'features.show'],
                        'synonyms' => ['features', 'capabilities', 'القدرات', 'المزايا', 'feature registry', 'flags', 'سجل القدرات']],
                    // مركزُ الذكاء الاصطناعيّ (v2.559 · المرحلة ١) — بيتُه الإعداداتُ
                    // والتكاملات: بوّابةُ نماذجَ تُضبَط، لا وحدةَ عملٍ تُدار.
                    // **والأقسامُ السبعةُ مساراتُ الوجهةِ الواحدة** (W8 · §١١): لا وجهةٌ
                    // لكلِّ قسمٍ — فسبعُ بطاقاتٍ في خريطةِ النظامِ تُشتّت، والمركزُ
                    // واحدٌ يُدخَل من «نظرة». وبقيّةُ المسارات تُعلَن هنا كي
                    // تعرفها الفتاتُ والبحثُ ولوحةُ الأوامر، فلا صفحةٌ يتيمة.
                    ['type' => 'admin', 'admin' => 'ai', 'importance' => 'primary', 'route_prefix' => 'ai',
                        'routes' => ['ai.index', 'ai.settings', 'ai.usage', 'ai.diagnostics',
                            'ai.providers.index', 'ai.models.all', 'ai.models.index',
                            'ai.models.browse', 'ai.models.reconcile', 'ai.profiles.index',
                            // (المرحلة ٤) قسما الحوكمة — يُعلَنان كي تعرفهما الفتاتُ والبحثُ ولوحةُ الأوامر
                            'ai.policies.index', 'ai.budgets.index', 'ai.workforce', 'ai.workforce.show', 'ai.workforce.plans.show', 'ai.workforce.skills', 'ai.workforce.knowledge'],
                        'synonyms' => ['ai', 'الذكاء الاصطناعي', 'litellm', 'نماذج', 'مساعد', 'gpt', 'llm',
                            'بوابة النماذج', 'مزودون', 'اعتمادات', 'توجيه', 'أغراض', 'ملفات سياسة',
                            'احتياط', 'استهلاك', 'تكلفة الذكاء', 'تشخيص', 'قدرات النماذج',
                            'اكتشاف النماذج', 'discover models', 'استيراد نموذج', 'كتالوج النماذج',
                            'مطابقة النماذج', 'reconcile', 'حذف نموذج', 'إزالة نموذج',
                            'سياسات الذكاء', 'حوكمة الذكاء', 'ai policy', 'policies', 'governance',
                            'ميزانية الذكاء', 'ميزانيات', 'budget', 'budgets', 'quota', 'حصة',
                            'سقف الإنفاق', 'تكلفة', 'كلفة', 'usage ledger', 'سجل الاستهلاك',
                            'موظف رقمي', 'الموظفون الرقميون', 'digital workforce']],
                    ['type' => 'admin', 'admin' => 'integrations', 'importance' => 'primary', 'route_prefix' => 'integrations',
                        'routes' => ['integrations.index', 'integrations.guide', 'hooks.index', 'integrations.messaging',
                            'integrations.n8n', 'integrations.odoo', 'webhooks.index', 'webhooks.log']],
                    // أسعارُ الصرف — الإدارة ← الإعدادات (guard من hub_admin_links['curfx'] = المالك).
                    // السعرُ إعدادٌ يحكم تحويلَ كلِّ مبلغ، فمقامُه هنا لا في المالية.
                    ['type' => 'admin', 'admin' => 'curfx', 'importance' => 'secondary', 'route_prefix' => 'currency',
                        'routes' => ['currency.rates'],
                        'synonyms' => ['عملات', 'صرف', 'تحويل', 'سعر الصرف', 'currency', 'fx', 'exchange rate', 'rates']],
                    ['type' => 'admin', 'admin' => 'quoteflow', 'importance' => 'secondary', 'route_prefix' => 'quoteflow'],
                ]],
                'users' => ['label' => 'المستخدمون والوصول', 'order' => 5, 'destinations' => [
                    // users — يتيمٌ ADMIN_ONLY؛ الحارسُ من hub_admin_links['users']['ok'] = hub_flag(users)
                    ['type' => 'admin', 'admin' => 'users', 'importance' => 'primary', 'module' => 'users',
                        'route_prefix' => 'users', 'routes' => ['users.index', 'users.create', 'users.edit', 'users.wide', 'users.recovery'], 'tag' => 'ADMIN_ONLY'],
                    ['type' => 'admin', 'admin' => 'roles', 'importance' => 'primary', 'route_prefix' => 'roles',
                        'routes' => ['roles.index', 'roles.create', 'roles.edit']],
                    // تشخيصُ الوصول — شرحُ الصلاحيّة الفعّالة (§22/§59)؛ الحارسُ owner عبر hub_admin_links['access']
                    ['type' => 'admin', 'admin' => 'access', 'importance' => 'secondary', 'route_prefix' => 'access',
                        'routes' => ['access.index', 'access.role']],
                ]],
            ],
        ],
    ],

    /* ─────── وحداتٌ خارج التنقّل: مُصنَّفةٌ صراحةً (لا يتيمَ بلا حسم) ─────── */
    'deprecated' => [
        // autos — «الأتمتة (مؤرشفة)» خليفتُها flows؛ لا بيتَ تنقّل، والمسارُ m.index[autos] يبقى يعمل (صفر فقدان)
        'autos' => ['status' => 'DEPRECATED_CONFIRMED', 'successor' => 'flows',
            'route' => 'm.index', 'args' => ['autos'], 'label' => 'الأتمتة (مؤرشفة)'],
    ],

    /* ─────── أسطحٌ خارج مجالات العمل التسعة (جمهورٌ/طبيعةٌ مختلفة — تُصنَّف لا تُدمج) ─────── */
    // مصدرُ دلاءِ التصنيف لِـrouteLocation: كلُّ مسارٍ غيرِ مُنتمٍ لمجالٍ يقع في دلوٍ مُسمّى (لا يرمي أبداً).
    'buckets' => [
        'portal' => ['label' => 'بوّابة العميل', 'audience' => 'client', 'prefixes' => ['portal'],
            'routes' => ['portal.home', 'portal.conversations', 'portal.conversation', 'portal.documents',
                'portal.document', 'portal.engagements', 'portal.invoices', 'portal.invoice',
                'portal.projects', 'portal.project']],
        'public' => ['label' => 'مداخل عامّة', 'prefixes' => ['sign', 'share'],
            'routes' => ['login', 'login.otp', 'activate.show', 'password.request', 'password.reset', 'recover.show', 'recover.stop', 'login.sso.back',
                'sign.verify', 'sign.verify.doc',
                'custody.code', 'stations.code', 'products.code']],
        'utility' => ['label' => 'مولّدات ووثائق', 'prefixes' => ['att', 'quotes'],
            'routes' => ['file.show', 'changeorders.pdf', 'purchases.doc']],
        'system' => ['label' => 'بنية تحتية', 'prefixes' => ['pwa'],
            'routes' => ['up', 'healthz', 'mobile.aasa', 'mobile.assetlinks', 'trace']],
        'api' => ['label' => 'واجهة الموبايل والـAPI', 'prefixes' => ['mobile', 'endpoint', 'api'],
            'routes' => []],
    ],

    // أسطحٌ متخصّصةٌ على المساحات: تُحلّ في routeLocation لمجالها (C5 — tech.workspace = Technology)
    'workspace_views' => [
        'tech.workspace' => ['domain' => 'digital', 'section' => 'apps', 'label' => 'مساحة التقنية'],
    ],
];
