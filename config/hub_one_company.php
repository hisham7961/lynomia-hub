<?php

/**
 * من سُحبت منه راية `combine` يقرأ شركةً واحدةً في كلِّ طلب (`App\Support\Access\OneCompany`).
 *
 * free     أبوابٌ لا رقمَ فيها عن شركة، فلا يُسأل صاحبُها عن شركته ويبقى نطاقُه كاملاً. وما لم يُذكر يُسأل: بابٌ جديدٌ
 *          مغلقٌ على الجمع من يومه. الاسمُ بعينه، أو بدايتُه تليها `*`، أو `METHOD uri` لما لا اسمَ له.
 *          والشاراتُ على كلِّ صفحة (`Inbox`، `ExpiryRadar`) تُحسب للمختارة هنا أيضاً (`OneCompany::strictly`).
 * own      صفحتُه هو، وفيها ما ينتظره من شركاته: تُفتح بلا سؤال، ولا يُقرأ فيها إلا للمختارة.
 * records  صفحةُ سجلٍّ لا تحمل اسمَ وحدتها في الرابط: [الوحدة، المتغيّر]. وتُقرأ بشركة السجلِّ نفسِه.
 */
return [
    'free' => [
        // الدخولُ والخروجُ والحسابُ نفسُه
        'login*', 'logout', 'password.*', 'recover.*', 'activate.*', 'stepup.*', 'profile.*', 'mysec.*', 'prefs.*', 'passkey.*', 'pwa.*', 'healthz', 'csp.report', 'sign.*', 'share.*',
        'company.switch', 'client.switch', 'notifications.*',
        // ملفُّه هو: عهدتُه ووثائقُه وحضورُه وتقريرُ يومه
        'portal.custody', 'portal.doc.*', 'reports.mine', 'workday.in', 'workday.out',
        // الرسائل: لا أرقامَ فيها، وكلُّ محادثةٍ تسأل عن عضويّتها
        'dm.*', 'conversations.*',
        // إدارةُ الحسابات والصلاحيات تقارن نطاقاً بنطاق، فيلزمها النطاقُ كاملاً
        'users.*', 'roles.*', 'access.*', 'settings.*',

        'mobile.auth.*', 'mobile.context', 'mobile.bootstrap', 'mobile.navigation', 'mobile.schema', 'mobile.schema.modules', 'mobile.app_config', 'mobile.health', 'mobile.openapi',
        'mobile.prefs.*', 'mobile.push.*', 'mobile.me.*', 'mobile.notifications.*', 'mobile.dm.*', 'mobile.conversations.*', 'mobile.attendance.*', 'mobile.work.daily_report', 'mobile.client_errors',
        'GET api/v1/me', 'GET api/v1/modules', 'api.openapi', 'endpoint.*', 'enroll.device',
    ],

    'own' => ['portal.me'],

    'records' => [
        'portal.employee' => ['hr', 'id'],
        'purchases.doc' => ['purchases', 'id'], 'quotes.doc' => ['quotes', 'id'], 'quotes.pdf' => ['quotes', 'id'], 'quotes.diff' => ['quotes', 'id'],
        'reports.projects.show' => ['projects', 'id'], 'odoo.project' => ['projects', 'id'], 'custody.label' => ['assets', 'id'], 'custody.spec' => ['assets', 'id'], 'journey' => ['clients', 'id'],
        'approvals.approve' => ['approvals', 'id'], 'approvals.reject' => ['approvals', 'id'],
        'terms.show' => ['contracts', 'id'], 'terms.act' => ['contracts', 'id'], 'mobile.ops.contract_terms.show' => ['contracts', 'id'], 'mobile.ops.contract_terms.act' => ['contracts', 'id'],
        'law.company' => ['companies', 'id'], 'law.case.cost' => ['cases', 'id'], 'law.minute' => ['acts', 'id'],
        'mobile.ops.law.company' => ['companies', 'id'], 'mobile.ops.law.case' => ['cases', 'id'], 'mobile.ops.law.case.cost' => ['cases', 'id'],
        'mobile.ops.law.minute' => ['acts', 'id'], 'mobile.ops.law.minute.act' => ['acts', 'id'], 'mobile.ops.law.letter' => ['letters', 'id'],
        'api.v1.projects.assets' => ['projects', 'id'], 'api.v1.assets.projects' => ['assets', 'id'],
        'mobile.approvals.show' => ['approvals', 'id'], 'mobile.approvals.approve' => ['approvals', 'id'], 'mobile.approvals.reject' => ['approvals', 'id'],
    ],
];
