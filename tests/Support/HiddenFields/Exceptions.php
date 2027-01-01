<?php

namespace Tests\Support\HiddenFields;

use App\Support\Ops\Metrics;

/**
 * ما استُثني من مسح الحقول المحجوبة، ولماذا. سطرٌ لا يُحتاج إليه **يُسقط** المسحَ كما يُسقطه تسرّب.
 *
 * الصفوفُ في العالَم المزروع: `#1` للقارئ نفسِه، و`#0` لزميلٍ القارئُ مديرُه، و`#2` لمن انتهت خدمتُه.
 */
final class Exceptions
{
    /** لا يُفتح أصلاً: يُفسد المسحَ أو لا يعرض سجلّاً */
    public const SKIPPED = [
        'يبدأ جلسةً أخرى' => ['login', 'login.otp'],
        'صورةٌ أو نبضةُ خادم' => ['pwa.icon', 'healthz', 'up'],
        'ملفٌّ بمساره لا بسجلّه، ويمنعه `FileController::mayRead` بحجب حقله (`Permissions360SafeTighteningTest`)' => ['file.show'],
    ];

    /** لا يُفتح لقارئٍ موظّفٍ بيده كلُّ صلاحيةٍ وكلُّ راية */
    public const CLOSED = [
        'للمالك وحدَه، والمالكُ لا يُحجَب عنه حقل' => [
            'ceo', 'ai.brief', 'mobile.ops.brief', 'mobile.ops.companies', 'quoteflow', 'activity.index', 'activity.show', 'audit.coverage', 'currency.rates', 'mobile.ops.exchange_rates', 'outside.index', 'fields.index',
            'roles.index', 'roles.create', 'roles.edit', 'access.index', 'access.role', 'settings.edit', 'settings.export', 'features.index', 'features.show',
            'flows.index', 'flows.edit', 'flows.runs', 'flows.sandbox', 'errors.index', 'errors.show', 'errors.logs', 'ops.index', 'ops.health', 'ops.runbooks',
            'security.index', 'security.tokens', 'security.secrets', 'security.blocks', 'integrations.index', 'integrations.guide', 'integrations.odoo', 'integrations.n8n',
            'integrations.messaging', 'hooks.index', 'webhooks.index', 'webhooks.log', 'endpoints.mdm', 'endpoints.releases', 'endpoints.releases.download',
            'api/v1/reports/health', 'mobile.push.admin.status', 'mobile.ops.flows.index', 'mobile.ops.flows.show', 'mobile.ops.integrations', 'mobile.ops.security',
            'sourcerules.index', 'users.wide',
        ],
        'مطفأةٌ حتى يفعّلها المالك، وبريدُ الحساب فيها يُحجَب بمفتاحه: يُثبته `AccountRecoveryTest`' => ['users.recovery'],
        'بوّابةُ العميل: لحسابات العملاء وحدَها، بأعمدةٍ ثابتةٍ في `ClientPortalData`' => [
            'portal.home', 'portal.engagements', 'portal.projects', 'portal.project', 'portal.documents', 'portal.document', 'portal.document.download', 'portal.invoices',
            'portal.invoice', 'portal.conversations', 'portal.conversation', 'portal.tickets', 'portal.ticket', 'portal.ticket.create',
            'mobile.portal.home', 'mobile.portal.engagements', 'mobile.portal.projects.index', 'mobile.portal.projects.show', 'mobile.portal.documents.index',
            'mobile.portal.documents.show', 'mobile.portal.invoices.index', 'mobile.portal.invoices.show', 'mobile.portal.conversations.index',
            'mobile.portal.conversations.show', 'mobile.portal.tickets.index', 'mobile.portal.tickets.show',
        ],
        'لمن هو خارجَ النظام برمزٍ أُرسل إليه: نسختُه كاملةٌ بقصد' => [
            'share.show', 'share.file', 'sign.show', 'sign.doc', 'sign.cert', 'sign.pdf', 'sign.verify.doc', 'activate.show', 'mobile.activation.show', 'password.request', 'password.reset', 'recover.show', 'recover.stop', 'login.sso.back',
        ],
        'لجهازٍ مسجَّلٍ يوقّع طلبَه، لا لحساب' => ['endpoint.agent.manifest', 'endpoint.agent.download'],
        'يحوّل إلى صفحة السجلّ ولا يعرض شيئاً' => ['custody.code', 'products.code', 'stations.code', 'notifications.go'],
        'عودةٌ من صفحة موافقة مزوّد، وجوابُها تحويلٌ دائماً' => ['connect.back'],
        'ملفٌّ مرفقٌ يُنزَّل: إذنُه إذنُ سجلِّه، ولا مرفقاتِ في العالَم المزروع' => [
            'att.dl', 'att.view', 'att.zip', 'portal.doc.dl', 'portal.doc.view', 'mobile.files.download', 'mobile.files.stream', 'mobile.me.documents.file',
            'mobile.comments.attachment', 'mobile.dm.attachment',
        ],
        'محادثاتُ الناس وراء تأكيد الهوية وسببٍ مكتوب، ولا حقولَ فيها' => ['oversight.index', 'oversight.show'],
        'نماذجُ مزوّد ذكاءٍ ومحادثةٌ معه لصاحبها، ولا مزوّدَ في العالَم المزروع' => ['law.rules.drafting', 'ai.models.index', 'ai.models.browse', 'ai.models.reconcile', 'mobile.ask.threads.show'],
        'شهادةُ وثيقةٍ وُقِّعت، تُبنى من نصِّها المجمَّد' => ['esign.cert'],
        'رموزُ دخوله الاحتياطيّة، تُعرض مرّةً بعد توليدها' => ['profile.2fa.codes.show'],
        'ملفُّ تقريرٍ صدَّره صاحبُه من شاشته' => ['reportcenter.file'],
        'لحسابات الدخول شاشتُها (`users.index`)، ولا صفحةَ لها في المحرّك العامّ' => ['m.show users'],
    ];

    /** يُفتح ولا يتغيّر بشيءٍ من المزروع حتى لمن يرى كلَّ حقل */
    public const SILENT = [
        'حسابُ القارئ وجلستُه وتفضيلاتُه' => [
            'api/v1/me', 'mobile.auth.sessions.index', 'mobile.context', 'mobile.bootstrap', 'mobile.prefs.index', 'mobile.saved.index', 'mobile.notifications.unread',
            'mobile.notifications.target', 'mobile.custody.abilities', 'prefs.edit', 'saved.index', 'stepup.show', 'mysec.index', 'notifications.count',
            'mobile.ask.voice.show',   // أيسأل بصوته وما بقي له من الشهر
        ],
        'وصفُ النظام لا بياناتُه' => [
            'api/v1/modules', 'api.openapi', 'mobile.app_config', 'mobile.health', 'mobile.openapi', 'mobile.schema', 'mobile.schema.modules', 'mobile.navigation',
            'pwa.manifest', 'pwa.offline', 'mobile.aasa', 'mobile.assetlinks', 'system-map',
            'sources.files.template',   // جدولٌ فارغٌ بأسماء أعمدته وسطرٍ مخترع
        ],
        'كلامُ الناس بينهم: تعليقاتٌ ورسائلُ وقنوات' => [
            'mobile.comments.index', 'mobile.dm.threads', 'mobile.dm.messages', 'mobile.dm.since', 'mobile.conversations.index', 'mobile.conversations.since',
            'mobile.conversations.directory', 'mobile.conversations.members.index', 'mobile.search.messages', 'mobile.presence', 'dm.inbox', 'dm.since',
            'conversations.index', 'conversations.directory', 'conversations.since', 'conversations.show', 'search.messages', 'collab.center', 'collab.attention', 'feed',
        ],
        'عناوينُ السجلّات وحدَها، والعنوانُ لا يُحجَب' => ['mobile.ops.options', 'mobile.ops.decisions', 'api.v1.assets.projects', 'users.create', 'odoo.project', 'mobile.versions.index'],
        'تقريرُ القارئ وحضورُه هو' => ['api.v1.reports.my_daily', 'api.v1.reports.today', 'mobile.work.today', 'mobile.work.daily_report', 'reports.mine', 'mobile.attendance.today', 'followups.mine'],
        'أسماءُ ملفّاتٍ مرفقة' => ['mobile.files.index', 'mobile.me.documents.index', 'dataroom.index', 'inboxdocs.index'],
        'نصُّ وثيقةٍ جُمِّد عند إنشائها' => ['esign.index', 'esign.doc', 'esign.pdf', 'esign.edit', 'esign.tpl.edit', 'sign.verify'],
        'ما يبني به القارئُ لوحتَه أو يستورد به ملفَّه' => ['boards.index', 'boards.edit', 'm.import'],
        'خطّةُ تجربةٍ تسويقيّة وما عُدّ فيها: كُتبا في قسمها، ولا تقرأ سجلاً' => ['marketing.experiment', 'mobile.ops.marketing.experiment'],
        'إعدادُ الذكاء واستهلاكُه' => [
            'ai.index', 'ai.benchmark', 'ai.settings', 'ai.levels', 'ai.usage', 'ai.diagnostics', 'ai.auditor', 'ai.models.all', 'ai.providers.index', 'ai.profiles.index', 'ai.policies.index',
            'ai.budgets.index', 'ask.index', 'mobile.ask.threads.index',
        ],
        'أمنُ الحسابات والجلسات والأجهزة' => [
            'security.findings', 'security.finding', 'security.identity', 'security.privileged', 'security.sessions', 'security.devices', 'security.ips', 'alerts.center',
        ],
        'أيّامٌ وأسماءُ من وقّع من جدول الإقفال، لا مبلغَ فيها ولا حقلَ وحدة' => ['closing.index', 'mobile.ops.closing'],
        'أعضاءُ المجموعة بأيّامهم من جدولها، واسمُ الشركة محجوبٌ بحقله (`Groups::names`)' => ['companygroups.index', 'companygroups.show', 'intercompany.index'],
        'ما كُتب عن ضرائب الكيان في جدوله، ورصيدُها من مرآة أودو (`TaxDesk::denied`)' => ['entitytaxes.index'],
        'أرقامُ القوائم من مرآة أودو وحدَها، والنِّسبُ من سجلِّ الملّاك، لا من حقول الوحدات (`Statement::denied`)' => ['companygroups.statement', 'companygroups.run', 'companygroups.setup', 'companygroups.entries', 'mobile.ops.groups', 'mobile.ops.groups.run'],
        'من مرآة أودو وحدَها، لا من حقول الوحدات، وبابُها حقُّ المبالغ والكميّات (`MirrorScope`)' => [
            'companysales.classes', 'companybooks.export', 'companycustomers.index', 'companycustomers.records', 'companystock.index',
            'companybooks.kinds', 'mobile.ops.books.kinds', 'companybooks.choices', 'mobile.ops.books.choices', 'closing.balances', 'mobile.ops.closing.balances', 'sources.months', 'mobile.ops.sources.months', 'companychanges.show',
            'mobile.ops.customers', 'mobile.ops.customers.list', 'mobile.ops.stock',
        ],
        'حساباتُ المزوّدين وما قُرئ منها: من جداول المحرّك وبياناته، لا من حقول وحدة' => [
            'connect.index', 'connect.catalogue', 'connect.provider', 'connect.account', 'connect.source',
            'mobile.ops.connect', 'mobile.ops.connect.catalogue', 'mobile.ops.connect.account', 'mobile.ops.connect.source',
        ],
        'أسئلةُ الربط من جداول الحقائق، وبابُها حقُّ المبالغ (`FactScope`)' => ['mobile.ops.source_review.questions'],
        'ما كُتب في موازنة الدفاتر والخطّة نفسِهما، وعناوينُ الأهداف' => ['companyoutlook.budget', 'strategy.index', 'strategy.edit', 'mobile.ops.plans.index'],
        'ما كُتب في متابعة السوق وتحسين القيمة نفسِهما، وعناوينُ السجلّات' => ['market.pages', 'market.pages.text', 'markets.index', 'mobile.ops.strategy.markets', 'value.show', 'capital.index', 'mobile.ops.strategy.value', 'mobile.ops.strategy.improvement'],
        'الموظفُ الرقميّ: شروطُه ومهامُّه وما كتبه' => ['ai.workforce', 'ai.workforce.show', 'ai.workforce.plans.show', 'mobile.ops.workforce', 'mobile.ops.workforce.day', 'mobile.ops.workforce.show', 'mobile.ops.workforce.plans.show', 'mobile.ops.workforce.task'],
        'مقالاتٌ يعتمدها إنسان، ولا مقالَ معتمداً في العالَم؛ ومن حُجب عنه عنوانُ المقال أو نصُّه لا يرى منها شيئاً (`FixesTest`)' => ['ai.workforce.knowledge', 'mobile.ops.workforce.learning'],
        'أسماءُ المهارات ومن أوقفها؛ وما كتبه موظفٌ رقميٌّ في قرارٍ أو اجتماع (وحجبُ أصله في `VoicesTest`)' => ['ai.workforce.skills', 'mobile.ops.workforce.voices'],
        'من فتح السجلَّ ومتى' => ['mobile.reads.index'],
        'أسماءُ التقارير لا أرقامُها' => ['reportcenter.index', 'mobile.ops.reports', 'mobile.ops.reports.saved'],
        'جلساتٌ وأعدادٌ لا حقولَ فيها' => ['mobile.inventory.index', 'inventory.center', 'field.sessions', 'field.route', 'custody.wallet.center'],
        'هويّةُ الكيان ومن يصل إليه وما كُتب فيه، من جداوله لا من حقول الوحدات. وحجبُه بحقول الشركة في `EntityFileTest`' => [
            'law.index', 'law.edit', 'law.company', 'mobile.ops.law.edit', 'mobile.ops.law.access', 'mobile.ops.law.log',
        ],
        'قواعدُ دولةٍ ومصادرُها والحكمُ بها، من جداول القواعد وملفِّ الكيان لا من حقول الوحدات. وحجبُ حقول الكيان عن الحكم في `RulesTest`' => [
            'law.rules.packs', 'law.rules.pack', 'law.rules.version', 'law.rules.edit', 'law.rules.people', 'law.rules.entity', 'mobile.ops.law.rules', 'mobile.ops.law.changes',
            'law.rules.entering', 'law.rules.compare',
        ],
    ];

    /** يُغلَق كلُّه إن حُجب أصلُه، فيُفحص وأصلُه وحدَه ظاهر: البابُ ⇒ [السبب، الحقول] */
    public const GATES = [
        'companygroups.statement' => ['قوائمُ المجموعة كلُّ حسابات أعضائها: لمن يرى المبالغَ والضريبةَ والأرصدة', ['fin.total', 'fin.amount', 'fin.tax', 'banks.balance']],
        'companygroups.run' => ['قوائمُ المجموعة كلُّ حسابات أعضائها: لمن يرى المبالغَ والضريبةَ والأرصدة', ['fin.total', 'fin.amount', 'fin.tax', 'banks.balance']],
        'mobile.ops.groups.run' => ['قوائمُ المجموعة كلُّ حسابات أعضائها: لمن يرى المبالغَ والضريبةَ والأرصدة', ['fin.total', 'fin.amount', 'fin.tax', 'banks.balance']],
        'companygroups.setup' => ['قوائمُ المجموعة كلُّ حسابات أعضائها: لمن يرى المبالغَ والضريبةَ والأرصدة', ['fin.total', 'fin.amount', 'fin.tax', 'banks.balance', 'fin.partner', 'clients.name']],
        'companygroups.entries' => ['قوائمُ المجموعة كلُّ حسابات أعضائها: لمن يرى المبالغَ والضريبةَ والأرصدة', ['fin.total', 'fin.amount', 'fin.tax', 'banks.balance', 'fin.partner', 'clients.name']],
        'entitytaxes.index' => ['مبالغُ الضريبة لمن يراها في المستندات', ['fin.total', 'fin.amount', 'fin.tax']],
        'costs.index' => ['ربحيّةُ المشاريع كلُّها من تكلفتها وميزانيّتها', ['projects.cost', 'projects.budget']],
        'servicecosts' => ['تكلفةُ الخدمات من تكلفة مشاريعها', ['projects.cost', 'projects.budget']],
        'custody.category' => ['صفحةُ صنفٍ واحد، والصنفُ هو النوع', ['assets.type']],
        'custody.label' => ['ملصقٌ يُطبع عليه الكود', ['assets.code']],
        'identity.labels' => ['ملصقاتٌ يُطبع عليها الكود', ['assets.code']],
        'm.edit' => ['المحضرُ المعتمدُ لا يُعدّل، فمن حُجبت عنه حالُه لا يُفتح له نموذجُه', ['acts.status']],
        'law.create' => ['ملفُّ كيانٍ جديدٍ يُملأ من شركته، ولا يكتبه من حُجبت عنه الدولةُ والاسم', ['companies.country', 'companies.nameAr']],
        'mobile.ops.law.new' => ['ملفُّ كيانٍ جديدٍ يُملأ من شركته، ولا يكتبه من حُجبت عنه الدولةُ والاسم', ['companies.country', 'companies.nameAr']],
        'identity.product.label' => ['ملصقٌ يُطبع عليه الكود', ['products.code']],
        'storesales.index' => ['مبالغُ المصادر حقُّ من يرى مبالغَ المستندات الماليّة', ['fin.total', 'fin.amount']],
        'sourcereview.index' => ['مبالغُ المصادر حقُّ من يرى مبالغَ المستندات الماليّة', ['fin.total', 'fin.amount']],
        'sourcereview.record' => ['مبالغُ المصادر حقُّ من يرى مبالغَ المستندات الماليّة', ['fin.total', 'fin.amount']],
        'sourcereview.case' => ['وحالةُ الطلب ودفعته لمن يرى الأرصدةَ كذلك', ['fin.total', 'fin.amount', 'banks.balance']],
        'mobile.ops.store_sales' => ['مبالغُ المصادر حقُّ من يرى مبالغَ المستندات الماليّة', ['fin.total', 'fin.amount']],
        'mobile.ops.source_review.cases' => ['مبالغُ المصادر حقُّ من يرى مبالغَ المستندات الماليّة', ['fin.total', 'fin.amount']],
        'mobile.ops.source_review.record' => ['مبالغُ المصادر حقُّ من يرى مبالغَ المستندات الماليّة', ['fin.total', 'fin.amount']],
        'mobile.ops.source_review.case' => ['وحالةُ الطلب ودفعته لمن يرى الأرصدةَ كذلك', ['fin.total', 'fin.amount', 'banks.balance']],
    ];

    /** يتغيّر بحقلٍ محجوبٍ بقصد: السببُ ⇒ [البابُ ⇒ الحقولُ التي تغيّره، بصفوفها] */
    public const OWED = [
        'قائمةُ عمل القارئ: ما أُسند إليه، وما ينتظر حسمَه مديراً أو معتمِداً. لا تنقص لأنّ الحالةَ محجوبةٌ عن دوره' => [
            'dashboard' => ['tasks.status#1', 'decisions.status#1', 'approvals.status#1', 'approvals.status#2', 'leaves.status#0', 'tickets.status#1', 'policies.status#1', 'obligations.status#1'],
            'mobile.home' => ['tasks.status#1'],
            'mobile.ops.overview' => ['tasks.status#1', 'decisions.status#1', 'leaves.status#0', 'tickets.status#1', 'policies.status#1', 'obligations.status#1'],
            'portal.me' => ['tasks.status#1', 'decisions.status#1', 'approvals.status#1', 'leaves.status#0', 'tickets.status#1', 'policies.status#1', 'obligations.status#1'],
            'recs' => ['decisions.status#1', 'leaves.status#0', 'tickets.status#1', 'policies.status#1', 'obligations.status#1'],
            'morning' => ['tasks.status#1'],
            'mobile.approvals.show' => ['approvals.status#1', 'approvals.status#2'],
            'mobile.leaves.decision' => ['leaves.status#0'],
            'm.show leaves' => ['leaves.status#0'],
        ],
        'عهدتُه هو، في صفحته أو ملفِّه' => [
            'portal.me' => ['assets.tag#1', 'assets.type#1', 'assets.status#1'],
            'portal.custody' => ['assets.code#1', 'assets.serial#1', 'assets.type#1', 'assets.status#1'],
            'portal.employee' => ['assets.tag#1', 'assets.type#1', 'assets.status#1'],
        ],
        'من انتهت خدمتُه لا يُسرَد مع من هم على رأس عملهم' => [
            'workforce.team' => ['hr.status#2'], 'capacity' => ['hr.status#2'],
            'reports.index' => ['hr.status#2'], 'reports.monthly' => ['hr.status#2'], 'reports.monthly.export' => ['hr.status#2'], 'reports.performance' => ['hr.status#2'],
            'api.v1.reports.daily' => ['hr.status#2'], 'mobile.reports.daily' => ['hr.status#2'],
        ],
        'القارئُ كتب الكودَ أو مسحه بنفسه ليُفتح له سجلُّه' => [
            'identity.resolve' => ['assets.code', 'products.code', 'stock.sku'], 'mobile.identity.resolve' => ['assets.code', 'products.code', 'stock.sku'],
            'api/v1/identity/resolve/{q}' => ['assets.code', 'products.code', 'stock.sku'],
        ],
        'قائمةُ اختيارٍ لا تعرض إلا ما سيُقبل: أصلٌ في الخدمة، ومن الشركة نفسِها' => [
            'endpoints.index' => ['assets.status#1', 'assets.status#2'],
            'm.show projects' => ['projects.companyId#3', 'assets.companyId#3', 'assets.status#1', 'assets.status#2'],
            'm.show assets' => ['projects.companyId#3', 'assets.companyId#3'],
        ],
    ];

    public static function skipped(string $name, string $uri): bool
    {
        return in_array($name, self::flat(self::SKIPPED), true) || str_starts_with($uri, '_');
    }

    /** @return list<string> */
    public static function closed(): array
    {
        return self::flat(self::CLOSED);
    }

    /** @return list<string> */
    public static function silent(): array
    {
        return self::flat(self::SILENT);
    }

    /** ومعها لوحُ الأعمدة: أعمدتُه حالاتُ وحدته، وسلسلةُ المقياس: قيمُ حقلِه @return array<string, list<string>> */
    public static function gates(): array
    {
        // مرآةُ أودو تُفتح بحقّ مبالغ الماليّة (`MirrorScope::denied`)، ومعه رصيدُ البنوك للنقد وكميّاتُ المخزون واسمُ العميل
        $money = ['fin.total', 'fin.amount'];
        $premier = array_fill_keys(['companysales.index', 'companysales.evidence', 'companybooks.index', 'companybooks.aging', 'companybooks.lines', 'companybooks.receipts', 'companyoutlook.index', 'sources.quality', 'companybooks.audit',
            'mobile.ops.sources', 'mobile.ops.books.audit', 'companybooks.finding', 'mobile.ops.books.audit.finding',
            'mobile.ops.sales', 'mobile.ops.sales.evidence', 'mobile.ops.books', 'mobile.ops.books.aging', 'mobile.ops.books.lines', 'mobile.ops.books.receipts', 'mobile.ops.outlook'], $money)
            + array_fill_keys(['companychanges.index', 'mobile.ops.changes', 'mobile.ops.changes.one'], [...$money, 'fin.partner', 'purchases.supplierId', 'purchases.amount'])
            + array_fill_keys(['companystock.item', 'mobile.ops.stock.item'], [...$money, 'stock.qty'])
            + array_fill_keys(['companybooks.statement', 'mobile.ops.books.statement'], [...$money, 'fin.tax'])
            + array_fill_keys(['pricing'], [...$money, 'plans.unitCost', 'services.cost'])
            + array_fill_keys(['reportcenter.show', 'mobile.ops.reports.run'], [...$money, 'fin.tax', 'plans.unitCost', 'services.cost', 'stock.qty', 'banks.balance', 'fin.partner'])
            // ووجودُ الخطر في قسمه يقول نوعَه، والخطّةِ نوعَها وحالتَها
            + array_fill_keys(['mobile.ops.compliance.record', 'mobile.ops.compliance.risks'], ['issues.kind'])
            + array_fill_keys(['mobile.ops.continuity', 'mobile.ops.continuity.show'], ['policies.cat', 'policies.status'])
            // مقطعُ البند يقول المبلغَ نفسَه، فلا تُفتح البنودُ لمن حُجب عنه
            + array_fill_keys(['terms.index', 'terms.show', 'mobile.ops.contract_terms', 'mobile.ops.contract_terms.show'], ['contracts.value', 'contracts.currency'])
            + array_fill_keys(['marketing.index', 'marketing.campaign', 'marketing.experiment', 'mobile.ops.marketing', 'mobile.ops.marketing.campaign', 'mobile.ops.marketing.experiment'], ['posts.spend'])
            // نصُّ الصفحة يقول سعرَ المنافس
            + array_fill_keys(['market.pages.text'], ['competitors.pricing', 'competitors.priceFrom', 'competitors.priceTo', 'competitors.currency'])
            // مراحلُ العمل من حالات سجلّاته، والتحسينُ من حال مهمّته ومن مالٍ قيس به
            + array_fill_keys(['processes.show', 'mobile.ops.strategy.process'], ['tickets.status', 'requests.status', 'purchases.status', 'approvals.status', 'tasks.status'])
            + array_fill_keys(['value.show', 'mobile.ops.strategy.improvement'], ['tasks.status']);
        $of = fn (string $m, array $cols) => array_map(fn ($f) => "$m.{$f['key']}", array_filter(hub_mod($m)['fields'], fn ($f) => in_array($f['col'], $cols, true)));

        return array_map(fn ($g) => $g[1], self::GATES) + $premier + [
            'm.board' => array_merge(...array_map(fn ($m) => array_values($of($m, [hub_status_col($m)])), array_keys(hub_modules()))),
            'api/v1/metrics/{module}/{id}' => array_merge(...array_map(fn ($m) => array_values($of($m, Metrics::MEASURED[$m])), array_keys(Metrics::MEASURED))),
        ];
    }

    /** @return array<string, list<string>> */
    public static function owed(): array
    {
        return array_merge_recursive(...array_values(self::OWED) ?: [[]]);
    }

    /** @param array<string, list<string>> $list @return list<string> */
    private static function flat(array $list): array
    {
        return array_merge(...array_values($list));
    }
}
