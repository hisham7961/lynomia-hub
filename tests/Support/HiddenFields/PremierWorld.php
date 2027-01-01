<?php

namespace Tests\Support\HiddenFields;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractInvoice;
use App\Models\ContractTerm;
use App\Models\MarketingCampaign;
use App\Models\MarketingCost;
use App\Models\MarketingExperiment;
use App\Models\MarketingLink;
use App\Support\Law\Terms\TermScope;
use App\Support\Marketing\MarketScope;
use App\Models\ComplianceFiling;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\Issue;
use App\Models\LegalCaseCost;
use App\Models\LegalDividendPayment;
use App\Models\LawPack;
use App\Models\LawRule;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LawSourceChange;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\Policy;
use App\Models\Strategy\PageVersion;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Staff;
use App\Support\Insights\Books\Audit\BooksAudit;
use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\PlanBook;
use App\Support\Insights\Duties\RiskClosure;
use App\Support\Insights\Duties\Written;
use App\Support\Insights\Sales\SalesWatch;
use App\Support\Fabric\FactScope;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanReviewing;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\Market\PriceBeside;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Entry\EntryDesk;
use App\Support\Insights\Strategy\Entry\Questions;
use App\Support\Insights\Strategy\Worth\WorthDesk;
use App\Support\Insights\Strategy\Flow\Stages;
use App\Support\Finance\Closing\Closings;
use App\Support\Metrics\Books\Kinds\GivenKinds;
use App\Support\Metrics\Books\Tax\RecordedTax;
use App\Support\Metrics\Books\Kinds\KindTotals;
use App\Support\Metrics\Commerce\OrderMargins;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\CashFloor;
use App\Support\Platform\CompanyFeatures;
use App\Support\Reports\ReportRun;
use App\Support\Reports\SavedReports;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\Feature\Planning\Story;

/**
 * شركةُ العالَم المزروع الأولى وقد فُتحت لها أقسامُ Premier: دفترٌ ومبيعاتٌ ومخزونٌ من مرآة أودو، وموازنةٌ وحدُّ نقد،
 * وخطةٌ معتمَدةٌ روجعت، وموظفٌ رقميٌّ بيده مهمّة. تُبنى مرّةً فوق سجلّات العالَم ولا تتبدّل بين النسختين: فما تغيّر
 * في شاشاتها تغيّر بحقلٍ محجوبٍ قرأته من سجلٍّ في Hub.
 */
final class PremierWorld
{
    use MirrorFixture, Story;

    /** أبوابُها، وحصّتُها في المسح وحدَها */
    public const DOORS = '/^(law|companygroups|intercompany|capital|entitytaxes|pricing|closing|company(sales|books|outlook|customers|stock|changes)|strategy|market|markets|marketing|presence|processes|terms|value|compliance|reportcenter|sources\.(quality|months)|ai\.workforce|connect|mobile\.ops\.(law|groups|contract_terms|marketing|closing|exchange_rates|connect|books|changes|sources|sales|outlook|stock|customers|plans|reports|workforce|compliance|continuity|strategy))\b/';

    private function __construct(protected User $owner) {}

    /** @param array<string, list<string>> $ids معرّفاتُ صفوف العالَم @return array<string, list<string>> البابُ ⇒ روابطُه */
    public static function open(User $owner, User $reader, array $ids): array
    {
        $w = new self($owner);
        $last = (int) DB::table('audits')->max('id');
        $w->co = Company::findOrFail($ids['companies'][0]);
        $co = (string) $w->co->id;
        foreach ([MirrorScope::FEATURE, BooksAudit::FEATURE, ChangeCatalogue::FEATURE, GivenKinds::FEATURE, \App\Support\Metrics\Books\Choices\TaxKinds::FEATURE, \App\Support\Metrics\Books\Choices\AccountRoles::FEATURE, OrderMargins::FEATURE, Closings::FEATURE, \App\Support\Finance\Closing\ClosingBalances::FEATURE, RecordedTax::FEATURE, PlanAccess::FEATURE, Judge::FEATURE, DutyBook::FEATURE, TermScope::FEATURE, MarketScope::FEATURE, PlanBook::FEATURE, SalesWatch::FEATURE, BooksWatch::FEATURE, FactScope::FEATURE, 'planning.budgets', 'planning.forecast', SectionAccess::MARKET, SectionAccess::PRESENCE, SectionAccess::VALUE] as $f) CompanyFeatures::set($owner, $f, $co, true, 'مسح');

        // الملفُّ القانوني لشركات العالَم كلِّها: قضاياها ومحاضرُها ومراسلاتُها وراءه
        foreach ($ids['companies'] as $c) foreach ([EntityScope::FEATURE, RuleScope::FEATURE, 'law.drafting', 'law.simulation', 'law.filings'] as $f) CompanyFeatures::set($owner, $f, $c, true, 'مسح');
        $law = $w->law($co, $ids);
        $deal = $w->terms($ids);
        [$push, $try] = $w->marketing($ids);

        // المرآة
        $w->src = $w->source($w->co, 'KWD');
        $w->synced($w->src);
        $w->supplied();
        $w->story('5000');
        $w->item(11, 'كريم الشمس');
        $w->stock(11, '6');
        $w->customer(7, 'صيدليةُ الواحة');
        foreach (['2026-05-02', '2026-06-12', '2026-07-22', '2026-08-20'] as $d) $w->order($d, [[11, '5000', ['quantity' => '45', 'unit_cost' => '61']]]);
        $w->invoice('2026-08-20', '5000', [[11, '5000']]);
        $w->payment('2026-08-22', '1000');
        $w->entry('2026-05-02', [[4, '0', '20'], [2, '20', '0']], ['state' => 'draft', 'move_name' => 'مسودة قديمة']);
        // فاتورةٌ ضريبتُها 83 وفي قيدها 89، ومثلُها فرقٌ في مطابقة أودو
        $w->account(70, '2300', 'ضريبة مستحقّة', 'liability_current');
        $w->invoice('2026-08-21', '5000', [[11, '5000']], ['odoo_id' => 990001, 'amount_tax' => '83', 'amount_total' => '5083']);
        $w->entry('2026-08-21', [[70, '0', '89', ['tax_odoo_id' => 1, 'tax_name' => 'ضريبة', 'tax_group_odoo_id' => 1, 'tax_group_name' => 'أساسية']], [2, '89', '0']], ['move_odoo_id' => 990001, 'move_type' => 'out_invoice']);
        $w->partner(8, 'شركةُ التوريد');
        CashFloor::set($owner, $co, '700');
        BooksAudit::run($co);
        BudgetPlan::save($owner, $co, Basis::SALES, '2026-01', 'KWD', array_fill_keys(BudgetPlan::months('2026-01'), ['amount' => '900']), null, '');

        $groups = self::groups($owner, $reader, $co, $ids['companies']);

        // الخطة: هدفٌ ومبادرةٌ لها مشروعٌ من سجلّات العالَم، ومراجعة
        $p = PlanDesk::start($reader, $co, 'خطة النمو', '2026-01-01', '2026-12-31');
        PlanDesk::draft($reader, $p, fn ($v) => $v->update(['aim' => 'أن نكون المورد الأول']));
        PlanDesk::save($reader, $p, 'points', null, ['kind' => 'swot', 'place' => 'strength', 'text' => 'فريق توصيل خاص']);
        foreach ($ids['okrs'] as $goal) if (\App\Models\Objective::whereKey($goal)->value('company_id') === $co) PlanDesk::save($reader, $p, 'goals', null, ['objective_id' => $goal]);
        PlanDesk::save($reader, $p, 'initiatives', null, ['name' => 'فتح فرع الجهراء', 'person_id' => $reader->id, 'starts_on' => '2026-02-01', 'due_on' => '2026-10-31', 'budget' => '6500', 'currency' => 'KWD']);
        PlanDesk::submit($reader, $p);
        PlanDesk::decide($owner, $p, true, null);
        $p->refresh();
        PlanDesk::link($reader, $p, (string) PlanDesk::latest($p)->initiatives()->firstOrFail()->key, $ids['projects'][0]);
        $why = array_map(fn () => 'تأخّر المورد', PlanReviewing::asks(\App\Support\Insights\Strategy\PlanPage::now($reader, $p)['lines']));
        PlanReviewing::take($reader, $p, $why, null, null);
        $review = $p->reviews()->firstOrFail()->id;
        PlanDesk::next($reader, $p);

        $ids['issues'] = DB::table('issues')->whereIn('id', $ids['issues'])->where('kind', RiskClosure::RISK)->orderBy('id')->pluck('id')->all()
            ?: [(string) Issue::create(['title' => 'توقّفُ المورّد', 'kind' => RiskClosure::RISK, 'status' => 'مفتوحة', 'severity' => 'عالية', 'likelihood' => 'مرجّح', 'company_id' => $co])->id];

        // خطّةُ استمراريةٍ سارية تعتمد على سجلّات العالَم، وتمرينٌ عليها
        $plan = Policy::create(['title' => 'خطّةُ المتجر', 'cat' => Written::PLAN, 'company_id' => $co, 'status' => 'مسودة', 'version_no' => '1', 'body' => 'نعيد المتجر من النسخة الاحتياطية.']);
        Written::write($reader, $plan, ['body' => 'نعيد المتجر من النسخة الاحتياطية.', 'seen' => null, 'facts' => ['covers' => 'المتجر', 'rto_hours' => 4, 'rpo_hours' => 1, 'every_days' => 90, 'deps' => array_values(array_filter($ids['deps'], fn ($d) => DB::table('dependencies')->where('id', $d)->exists()))]]);
        Written::approve($owner, $plan, Written::send($reader, $plan)->seen());
        PlanBook::record($reader, $plan->refresh(), ['day' => '2026-08-31', 'kind' => 'tabletop', 'outcome' => 'passed']);

        $more = $w->watched($reader, $co, $ids);

        // الموظفُ الرقميّ
        $office = \App\Support\Ai\Workforce\Offices::open($reader, ['company' => $co, 'name' => 'مكتب المخزون', 'responsible' => (string) $reader->id])['office'];
        $hire = Staff::create($reader, ['office' => $office->id, 'company' => $co, 'name' => 'سعد', 'role' => 'stock_watcher', 'responsible' => (string) $reader->id, 'skills' => ['hub_stock_cover'], 'level' => 1, 'run_cap' => '1', 'month_cap' => '5']);
        if (! $hire['ok']) throw new \RuntimeException((string) $hire['why']);
        $d = $hire['deployment']->fresh();
        Staff::approve($owner, $d, $d->versions()->firstOrFail());
        $job = Orders::give($reader, $d->fresh(['version']), 'ماذا سينفد قريباً؟');
        $asked = \App\Support\Ai\Workforce\Plans::propose($reader, $co, 'ماذا سينفد من المخزون؟')['plan'];
        if (! $job['ok']) throw new \RuntimeException((string) $job['why']);

        SavedReports::save($reader, ReportRun::open($reader, 'profit', ['company' => $co]) ?? throw new \RuntimeException('التقرير'), 'ربحُ الشهر');

        [$account, $store] = self::connected($co, (string) $owner->id);

        DB::table('audits')->where('id', '>', $last)->delete();   // قيودُ البناء تزاحم المزروعَ في صفحات السجلّ الأولى

        return self::urls($co, (string) $p->id, (string) $review, (string) $d->id, (string) $job['task']->id, $w->src, (string) $plan->id, $ids) + self::lawUrls($co, $law, $ids) + $w->rules($law) + $groups + ['marketing.index' => ["/marketing?company=$co"], 'marketing.campaign' => ["/marketing/campaigns/$push"], 'marketing.experiment' => ["/marketing/experiments/$try"], 'mobile.ops.marketing' => ["/api/mobile/v1/ops/marketing?company=$co"], 'mobile.ops.marketing.campaign' => ["/api/mobile/v1/ops/marketing/campaigns/$push"], 'mobile.ops.marketing.experiment' => ["/api/mobile/v1/ops/marketing/experiments/$try"], 'terms.index' => ["/contract-terms?company=$co"], 'terms.show' => ["/contract-terms/$deal"], 'mobile.ops.contract_terms' => ["/api/mobile/v1/ops/contract-terms?company=$co"], 'mobile.ops.contract_terms.show' => ["/api/mobile/v1/ops/contract-terms/$deal"]] + ['ai.workforce.plans.show' => ['/ai/workforce/plans/' . $asked->id], 'mobile.ops.workforce.plans.show' => ['/api/mobile/v1/ops/workforce/plans/' . $asked->id]] + $more + ['mobile.ops.workforce.voices' => ['/api/mobile/v1/ops/workforce/voices/decisions/' . $ids['decisions'][0], '/api/mobile/v1/ops/workforce/voices/meetings/' . $ids['meetings'][0]]] + [
            'connect.provider' => ['/admin/connect/catalogue/woocommerce'], 'connect.account' => ["/admin/connect/accounts/$account"], 'connect.source' => ["/admin/connect/sources/$store"],
            'mobile.ops.connect.account' => ["/api/mobile/v1/ops/connect/accounts/$account"], 'mobile.ops.connect.source' => ["/api/mobile/v1/ops/connect/sources/$store"],
        ];
    }

    /** متجرٌ مربوطٌ قُرئ منه وفيه ما رُدّ. ولا يُسأل مزوّد @return array{0: string, 1: string} الحسابُ ومصدرُه */
    private static function connected(string $co, string $by): array
    {
        $its = ['company_id' => $co];
        $account = ConnectAccount::create($its + ['provider' => 'woocommerce', 'name' => 'متجر الواحة', 'state' => ConnectAccount::ACTIVE, 'manifest_version' => 1, 'settings' => ['store' => 'shop.oasis.example'], 'created_by' => $by, 'state_by' => $by])->refresh();
        ConnectSecret::create($its + ['connect_account_id' => $account->id, 'key' => 'consumer_key', 'sealed' => 'invented', 'given_by' => $by]);
        $store = ConnectSource::create($its + ['connect_account_id' => $account->id, 'held_by' => $co, 'kind' => 'store', 'source_key' => 'oasis', 'live_key' => 'oasis', 'name' => 'واحة', 'currency' => 'KWD', 'zone' => 'Asia/Kuwait', 'is_tax_inside' => false, 'state' => ConnectSource::GIVEN, 'given_at' => now(), 'given_by' => $by])->refresh();
        $of = $its + ['connect_account_id' => $account->id, 'connect_source_id' => $store->id];
        $orders = ConnectStream::create($its + ['connect_source_id' => $store->id, 'dataset' => 'orders', 'is_on' => true, 'every_minutes' => 60, 'on_since' => now()->subDay(), 'mark_at' => now()->subHour(), 'next_at' => now()->addHour(), 'whole_at' => now()->subHour()])->refresh();
        ConnectRun::create($of + ['connect_stream_id' => $orders->id, 'lane' => ConnectRun::NEWS, 'mode' => 'incremental', 'state' => ConnectRun::WHOLE, 'manifest_version' => 1, 'rows_seen' => 3, 'began_at' => now()->subHour(), 'ended_at' => now()->subHour(), 'asked_by' => $by]);
        ConnectRefused::create($of + ['dataset' => 'orders', 'key' => '7', 'why' => 'field_missing', 'field' => 'total', 'first_at' => now(), 'last_at' => now()]);

        return [(string) $account->id, (string) $store->id];
    }

    /** السوقُ والحضورُ والقيمةُ والعمليات فوق سجلّات العالَم @param array<string, list<string>> $ids @return array<string, list<string>> */
    private function watched(User $reader, string $co, array $ids): array
    {
        [$c, $m, $rival] = ["company=$co", '/api/mobile/v1/ops/strategy', $ids['competitors'][0]];
        $item = RivalDesk::add($reader, $co, $rival, ['name' => 'باقة النمو', 'period' => 'month', 'amount' => '45', 'currency' => 'KWD', 'seen_on' => '2026-08-20', 'price_url' => 'https://rival.example.test/plans']);
        RivalDesk::link($reader, $item->refresh(), "services:{$ids['services'][0]}", [], PriceBeside::theirPrint($item->refresh()));
        $page = PageDesk::add($reader, $co, ['url' => 'https://rival.example.test/plans', 'name' => 'أسعار باقاتهم', 'rival' => $rival]);
        $read = PageVersion::query()->create(['page_id' => $page->id, 'company_id' => $co, 'url' => $page->url, 'url_key' => hash('sha256', $page->url), 'title' => 'الباقات', 'print' => hash('sha256', 'نص'), 'text' => 'باقة النمو 45 د.ك شهرياً', 'first_read_at' => now(), 'last_read_at' => now()]);

        $market = EntryDesk::add($reader, $co, ['name' => 'متاجر جدة', 'country' => 'السعودية', 'buyers' => 'firms']);
        EntryDesk::fact($reader, $market, ['question' => 'sales', 'kind' => 'assumed', 'source' => 'تقرير الغرفة', 'seen_on' => '2026-08-20', 'number' => '100', 'counts' => 'المتاجر الصغيرة', 'currency' => 'SAR', 'year' => 2025]);
        EntryDesk::write($reader, $market, ['offer' => 'باقة المتاجر', 'asks' => array_fill_keys(array_keys(Questions::ASKS), ['state' => 'none']), 'stops' => 'إن لم يشترك 30 متجراً'], 0);

        $task = Task::create(['title' => 'إعادة كتابة صفحة الدفع', 'company_id' => $co, 'status' => 'جديدة']);   // مهامُّ العالَم بدأ عملُها
        $gain = WorthDesk::open($reader, $co, ['name' => 'صفحةُ دفعٍ أقصر', 'module' => 'tasks', 'record' => $task->id, 'gauge' => 'figure:sales.confirmed', 'days' => 30, 'expected' => '90', 'note' => 'تجربةُ مايو']);
        $flows = array_keys(Stages::ALL);

        return [
            'market.index' => ["/market?$c"], 'market.pages' => ["/market/pages?$c"], 'market.pages.text' => ["/market/pages/{$page->id}/text/{$read->id}"], 'market.rival' => ["/market/rivals/$rival?$c"],
            'markets.index' => ["/markets?$c"], 'markets.show' => ["/markets/{$market->id}"], 'presence.index' => ["/presence?$c"],
            'processes.index' => ["/processes?$c"], 'processes.show' => array_map(fn ($f) => "/processes/$f?$c", $flows),
            'value.index' => ["/value?$c"], 'value.show' => ["/value/{$gain->id}?$c"],
            'mobile.ops.strategy.market' => ["$m/market?$c"], 'mobile.ops.strategy.pages' => ["$m/market/pages?$c"], 'mobile.ops.strategy.rival' => ["$m/market/rivals/$rival?$c"],
            'mobile.ops.strategy.markets' => ["$m/markets?$c"], 'mobile.ops.strategy.entry' => ["$m/markets/{$market->id}"], 'mobile.ops.strategy.presence' => ["$m/presence?$c"], 'mobile.ops.strategy.value' => ["$m/value?$c"], 'mobile.ops.strategy.improvement' => ["$m/value/{$gain->id}"],
            'mobile.ops.strategy.processes' => ["$m/processes?$c"], 'mobile.ops.strategy.process' => array_map(fn ($f) => "$m/processes/$f?$c", $flows),
        ];
    }

    /** كيانٌ مربوطٌ بالشركة الأولى، وحقائقُه (ومنها ما مصدرُه سجلٌّ في العالَم)، وكلفةٌ على قضيةٍ ودفعةٌ على محضرٍ مبلغُهما من مستندٍ في الماليّة */
    private function law(string $co, array $ids): string
    {
        $e = LegalEntity::query()->create(['name_ar' => 'شركة الاختبار ذ.م.م', 'country' => 'KW', 'form' => 'ذ.م.م', 'registration_no' => '77', 'currency' => 'KWD', 'formed_on' => '2019-05-01', 'status' => 'active', 'created_by' => $this->owner->id]);
        LegalEntityCompany::query()->create(['legal_entity_id' => $e->id, 'company_id' => $co, 'state' => 'verified', 'verified_at' => now(), 'live_key' => $co]);
        $said = fn (array $x = []) => $x + ['provenance' => 'asserted', 'created_by' => $this->owner->id];
        $holding = FactBook::insert($e, 'shareholder', ['name' => 'سالم الراشد', 'percentage' => '100'], '2019-05-01', null, $said());
        FactBook::insert($e, 'director', ['name' => 'هدى الراشد', 'term_ends_on' => '2026-09-20'], '2024-01-01', null, $said(['source_module' => 'acts', 'source_id' => $ids['acts'][1]]));
        FactBook::insert($e, 'branch', ['label' => 'فرع السالمية', 'country' => 'KW'], '2024-01-01', null, $said(['source_module' => 'compliance', 'source_id' => $ids['compliance'][0]]));
        FactBook::insert(Company::findOrFail($co), 'market', ['country' => 'KW'], '2024-01-01', null, $said(['source_module' => 'decisions', 'source_id' => $ids['decisions'][0]]));
        foreach ([0, 1] as $r) LegalCaseCost::query()->create(['legal_case_id' => $ids['cases'][$r], 'kind' => 'رسم قضائي', 'fin_document_id' => $ids['fin'][$r], 'live_key' => $ids['fin'][$r], 'created_by' => $this->owner->id]);
        foreach ([1, 2] as $r) LegalDividendPayment::query()->create(['legal_act_id' => $ids['acts'][$r], 'holding_id' => $holding->id, 'fin_document_id' => $ids['fin'][$r + 1], 'live_key' => $ids['fin'][$r + 1], 'created_by' => $this->owner->id]);

        ComplianceFiling::query()->create(['item_id' => $ids['compliance'][0], 'company_id' => $co, 'legal_entity_id' => $e->id, 'period_from' => '2026-07-01', 'period_to' => '2026-07-31', 'no' => 1, 'open_key' => $ids['compliance'][0] . ':' . $co, 'state' => 'draft', 'basis' => 'person', 'said_by' => 'محاسب', 'said_where' => 'رسالة', 'summary' => 'إقرار', 'created_by' => $this->owner->id]);

        return (string) $e->id;
    }

    /** قاعدةٌ مُختلَقةٌ معتمدةٌ تقرأ من ملفِّ الكيان، ومسودةٌ بعدها @return array<string, list<string>> */
    private function rules(string $e): array
    {
        $p = LawPack::create(['country' => 'KW', 'created_by' => $this->owner->id]);
        $s = LawSource::create(['pack_id' => $p->id, 'kind' => 'other', 'title' => 'نصٌّ للاختبار', 'url' => 'https://law.example.test/a']);
        $at = [];
        foreach ([['coverage', 'active', null], ['duty', 'active', ['test' => ['input' => 'entity.formed_on', 'of' => 'one', 'op' => 'known', 'values' => []]]], ['duty', 'draft', ['always' => true]]] as $i => [$kind, $state, $when]) {
            $r = LawRule::create(['pack_id' => $p->id, 'no' => $i + 1, 'kind' => $kind]);
            $v = LawRuleVersion::create(['rule_id' => $r->id, 'no' => 1, 'title' => "قاعدةُ اختبار {$i}", 'statement' => 'جملةُ اختبار', 'expression' => $when, 'inputs' => [], 'outcome' => $kind === 'coverage' ? ['lacks' => 'ما سواها'] : ['what' => 'فعل'],
                'cites' => $kind === 'coverage' ? [] : [['source' => $s->id, 'article' => 'بند 1', 'quote' => null]], 'in_force_from' => '2020-01-01', 'created_by' => $this->owner->id, 'hands' => []]);
            if ($state === 'active') $v->update(['state' => 'active', 'digest' => RuleDesk::digest($v->fresh(), RuleDesk::sources($p))]);
            $at[] = (string) $v->id;
        }
        LawSourceChange::create(['source_id' => $s->id, 'pack_id' => $p->id, 'kind' => 'text', 'seen_at' => now(), 'added' => [[1, 'سطرٌ جديد']], 'removed' => [], 'added_count' => 1, 'rules' => [$at[1]]]);

        return ['law.rules.packs' => ['/law/rules'], 'law.rules.people' => ['/law/rules/people'], 'law.rules.pack' => ["/law/rules/packs/{$p->id}"], 'law.rules.version' => ["/law/rules/versions/{$at[1]}"], 'law.rules.edit' => ["/law/rules/versions/{$at[2]}/edit"],
            'law.rules.entering' => ['/law/rules/entering?country=KW'], 'law.rules.compare' => ["/law/rules/version/{$at[2]}/compare"],
            'law.rules.entity' => ["/law/entities/$e/rules"], 'mobile.ops.law.rules' => ["/api/mobile/v1/ops/law/entities/$e/rules"], 'mobile.ops.law.changes' => ['/api/mobile/v1/ops/law/changes']];
    }

    /** حملةٌ عليها كلفةٌ وفاتورة، وتجربةٌ فيها @param array<string, list<string>> $ids @return array{0: string, 1: string} */
    private function marketing(array $ids): array
    {
        $c = MarketingCampaign::create(['company_id' => $this->co->id, 'name' => 'حملة', 'starts_on' => '2026-01-01', 'currency' => 'KWD', 'planned' => '5', 'written_by' => $this->owner->id]);
        MarketingCost::create(['campaign_id' => $c->id, 'spent_on' => '2026-01-03', 'amount' => '3', 'note' => 'كشف الإعلان', 'written_by' => $this->owner->id]);
        MarketingLink::create(['campaign_id' => $c->id, 'side' => 'sale', 'fin_document_id' => $ids['fin'][0], 'live_key' => $ids['fin'][0], 'linked_by' => $this->owner->id]);
        $e = MarketingExperiment::create(['company_id' => $this->co->id, 'campaign_id' => $c->id, 'title' => 'تجربة', 'question' => 'هل يزيد الشراء؟', 'changed' => 'شحن مجاني', 'measure' => 'bought', 'least_people' => 100, 'control' => 'chance', 'control_how' => 'بالقرعة', 'left_out_percent' => 50,
            'starts_on' => '2026-01-01', 'ends_on' => '2026-01-20', 'state' => 'ended', 'planned_at' => '2025-12-30 09:00:00', 'shown_people' => 500, 'shown_results' => 90, 'out_people' => 500, 'out_results' => 50, 'written_by' => $this->owner->id]);

        return [(string) $c->id, (string) $e->id];
    }

    /** بنودٌ على عقدٍ من عقود الشركة: سعرٌ ودفعةٌ رُبطت بها فاتورة @param array<string, list<string>> $ids */
    private function terms(array $ids): string
    {
        $deal = Contract::query()->whereIn('id', $ids['contracts'])->where('company_id', $this->co->id)->orderBy('id')->firstOrFail();
        $sum = hash('sha256', 'عقد');
        $file = Attachment::create(['module' => 'contracts', 'record_id' => $deal->id, 'disk' => 'local', 'path' => 'hub/att/deal.txt', 'original_name' => 'deal.txt', 'size' => 6, 'checksum' => $sum, 'av_status' => 'clean']);
        $its = ['contract_id' => $deal->id, 'attachment_id' => $file->id, 'file_sum' => $sum, 'currency' => 'KWD', 'is_matched' => true, 'state' => 'verified', 'written_by' => $this->owner->id, 'decided_by' => $this->owner->id];
        ContractTerm::create($its + ['kind' => 'price', 'label' => 'سعر العقد', 'amount' => '7', 'tax' => 'in', 'quote' => 'قيمة العقد سبعة دنانير', 'quote_sum' => $sum]);
        $part = ContractTerm::create($its + ['kind' => 'instalment', 'label' => 'دفعة التوقيع', 'amount' => '7', 'tax' => 'in', 'due_on' => '2026-01-05', 'quote' => 'تدفع سبعة دنانير عند التوقيع', 'quote_sum' => $sum]);
        ContractInvoice::create(['contract_id' => $deal->id, 'term_id' => $part->id, 'fin_document_id' => $ids['fin'][0], 'live_key' => $ids['fin'][0], 'linked_by' => $this->owner->id]);

        return (string) $deal->id;
    }

    /** @return array<string, list<string>> */
    private static function lawUrls(string $co, string $e, array $ids): array
    {
        $m = '/api/mobile/v1/ops/law';
        $of = fn (string $u, string $module) => array_map(fn ($id) => $u . $id, $ids[$module]);

        return [
            'law.index' => ['/law'], 'law.create' => ["/law/new?company={$ids['companies'][1]}"], 'law.edit' => ["/law/entities/$e/edit"],
            'law.entity' => array_map(fn ($t) => "/law/entities/$e?tab=$t", ['file', 'log', 'access']), 'law.company' => ["/law/companies/$co", "/law/companies/$co?log=1"],
            'law.fact' => ["/law/entity/$e/fact?key=branch", "/law/entity/$e/fact?key=director", "/law/company/$co/fact"],
            'mobile.ops.law' => [$m], 'mobile.ops.law.new' => ["$m/entities/new?company={$ids['companies'][1]}"], 'mobile.ops.law.entity' => ["$m/entities/$e"], 'mobile.ops.law.edit' => ["$m/entities/$e/edit"], 'mobile.ops.law.access' => ["$m/entities/$e/access"],
            'mobile.ops.law.company' => ["$m/companies/$co"], 'mobile.ops.law.log' => ["$m/entities/$e/log", "$m/companies/$co/log"], 'mobile.ops.law.fact' => ["$m/entities/$e/fact?key=branch", "$m/entities/$e/fact?key=director", "$m/companies/$co/fact"],
            'mobile.ops.law.case' => $of("$m/cases/", 'cases'), 'mobile.ops.law.minute' => $of("$m/acts/", 'acts'), 'mobile.ops.law.letter' => $of("$m/letters/", 'letters'), 'mobile.ops.law.paper' => $of("$m/papers/document/", 'files'),
        ];
    }

    /** @param list<string> $companies @return array<string, list<string>> */
    private static function groups(User $owner, User $reader, string $co, array $companies): array
    {
        $m = '/api/mobile/v1/ops';
        // مجموعةٌ من شركتين من شركات العالَم
        foreach ($companies as $c) CompanyFeatures::set($owner, \App\Support\Group\Groups::FEATURE, $c, true, 'مسح');
        $group = \App\Support\Group\GroupDesk::start($owner, ['name' => 'مجموعة العالَم', 'head' => $co, 'members' => [$companies[1]], 'from' => '2026-01-01', 'basis' => 'أغلبُ الأصوات']);

        // وقوائمُ مجموعةٍ خرجت منها الشركةُ الثانية قبل الفترة، فبقيت دفاترُ الأولى وحدَها
        $books = \App\Support\Group\GroupDesk::start($owner, ['name' => 'مجموعة الدفاتر', 'head' => $co, 'members' => [$companies[1]], 'from' => '2026-01-01', 'basis' => 'أغلبُ الأصوات']);
        \App\Support\Group\GroupDesk::act($owner, (string) $books->id, 'end', ['member' => $books->members()->where('is_head', false)->value('id'), 'to' => '2026-03-31', 'reason' => 'بيعت']);
        \App\Support\Group\Setups::save($owner, $books, ['currency' => 'KWD', 'flow_rate' => 'average', 'equity_rate' => 'joined', 'basis' => 'قولُ المدقّق', 'seen' => '0'], [], []);
        $live = \App\Support\Group\Statement::live($books, '2026-05-01', '2026-08-31');
        $run = \App\Models\Group\GroupRun::query()->create(['group_id' => $books->id, 'from_day' => '2026-05-01', 'to_day' => '2026-08-31', 'state' => 'waiting', 'content' => $live['text'], 'hash' => $live['hash'], 'hands' => [(string) $reader->id => ['prepared']], 'prepared_by' => $reader->id, 'prepared_at' => now()]);

        foreach ($companies as $c) CompanyFeatures::set($owner, \App\Support\Group\Arrangements::FEATURE, $c, true, 'مسح');
        \App\Support\Group\Arrangements::write($owner, ['provider' => $co, 'receiver' => $companies[1], 'kind' => 'services', 'title' => 'إدارةٌ مشتركة', 'starts' => '2026-01-01', 'price_kind' => 'cost', 'price_basis' => 'بالوقت', 'amount' => '731', 'currency' => 'KWD', 'per' => 'month']);
        CompanyFeatures::set($owner, SectionAccess::GROUP, $co, true, 'مسح');
        $goal = \App\Models\Objective::query()->where('company_id', $co)->orderBy('id')->value('id');
        \App\Support\Insights\Strategy\Capital\CapitalDesk::write($reader, $co, ['act' => 'start', 'title' => 'مخزنٌ ثانٍ', 'need' => '9300', 'yearly_return' => '3100', 'currency' => 'KWD', 'basis' => 'quoted', 'source' => 'عرضُ المقاول', 'on' => $goal === null ? '' : "okrs:$goal"]);

        // إقفالٌ بأرصدته
        $closing = (string) \Illuminate\Support\Str::uuid();
        DB::table('books_closings')->insert(['id' => $closing, 'company_id' => $co, 'through' => '2026-06-30', 'state' => 'reopened', 'asked_by' => $reader->id, 'asked_at' => now(), 'decided_by' => $owner->id, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        \App\Support\Finance\Closing\ClosingBalances::take($closing, $co, '2026-06-30');

        CompanyFeatures::set($owner, \App\Support\Law\Tax\TaxDesk::FEATURE, $co, true, 'مسح');
        $entity = LegalEntity::query()->where('registration_no', '77')->orderBy('id')->firstOrFail();
        $tax = \App\Support\Law\Tax\TaxDesk::open($owner, $entity, ['name' => 'ضريبةُ الدخل', 'authority' => 'إدارةُ الضريبة', 'currency' => 'KWD'], []);
        foreach (['due' => '8431', 'paid' => '2217'] as $kind => $v) \App\Support\Law\Tax\TaxDesk::record($owner, $entity, (string) $tax->id, ['kind' => $kind, 'from' => '2026-01-01', 'to' => '2026-03-31', 'on' => '2026-04-30', 'amount' => $v, 'source' => 'إيصال'], [$co]);

        return [
            'closing.balances' => ["/finance-closing/$closing/balances"], 'mobile.ops.closing.balances' => ["$m/closing/$closing/balances"],
            'entitytaxes.index' => ["/entity-taxes?entity={$entity->id}&month=2026-06"],
            'capital.index' => ["/capital?company=$co&available=9000"],
            'intercompany.index' => ["/intercompany?company=$co&from=2026-05&to=2026-08"],
            'companygroups.index' => ['/company-groups'], 'companygroups.show' => ["/company-groups/{$group->id}"],
            'mobile.ops.groups' => ["$m/groups"], 'mobile.ops.groups.run' => ["$m/groups/runs/{$run->id}"],
            'companygroups.statement' => ["/company-groups/{$books->id}/statement?from=2026-05&to=2026-08"], 'companygroups.setup' => ["/company-groups/{$books->id}/setup?all=1"], 'companygroups.entries' => ["/company-groups/{$books->id}/entries"], 'companygroups.run' => ["/company-groups/runs/{$run->id}"],
        ];
    }

    /** @return array<string, list<string>> */
    private static function urls(string $co, string $plan, string $review, string $staff, string $task, \App\Models\Mirror\OdooCompany $odoo, string $written, array $ids): array
    {
        $c = "company=$co";
        [$src, $connection] = [$odoo->id, $odoo->connection_id];
        $span = 'from=2026-08-01&to=2026-08-31';
        // ملاحظةٌ من كلِّ فحص، لا أوّلُ معرّف: المعرّفُ عشوائيّ، فكان ما يُفتح قرعةً
        $findings = DB::table('books_findings')->where('company_id', $co)->orderBy('check_key')->orderBy('fingerprint')->get(['id', 'check_key'])->unique('check_key')->pluck('id')->all();
        $say = fn (string $u, array $of) => array_map(fn ($x) => sprintf($u, $x), $of);
        $sheets = [...array_keys(\App\Support\Insights\Books\BooksScreen::STATEMENTS), ...array_keys(KindTotals::SHEETS), RecordedTax::SHEET];
        $sides = array_keys(\App\Support\Metrics\Books\Aging::SIDES);
        $metrics = [\App\Support\Metrics\MetricRegistry::CONFIRMED];
        $m = '/api/mobile/v1/ops';
        $duties = ['obligations', 'compliance', 'licenses', 'files', 'contracts', 'policies', 'issues'];
        $records = array_merge(...array_map(fn ($k) => isset($ids[$k]) ? array_map(fn ($id) => "$m/compliance/$k/$id", $ids[$k]) : [], array_unique([...array_keys(DutyBook::SOURCES), ...$duties])));
        $runs = ['profit', RecordedTax::SHEET, 'order_margin', ...array_keys(KindTotals::SHEETS), 'balance', 'trial', 'cashflow', 'receivable', 'payable', 'receipts', 'cash', 'sales_confirmed', 'sales_invoiced', 'classes', 'customers', 'lapsed', 'stock'];

        return [
            'companysales.index' => ["/company-sales?$c"], 'companysales.classes' => ["/company-sales/classes?$c"],
            'companysales.evidence' => $say("/company-sales/evidence?$c&metric=%s&$span", $metrics),
            'companybooks.index' => ["/company-books?$c"], 'companybooks.statement' => $say("/company-books/statement/%s?$c", $sheets), 'companybooks.export' => $say("/company-books/export/%s?$c", [...$sheets, ...$sides]),
            'companybooks.aging' => $say("/company-books/aging?$c&side=%s", $sides), 'companybooks.lines' => ["/company-books/lines?$c&account={$src}:1&to=2026-08-31"], 'companybooks.receipts' => ["/company-books/receipts?$c"],
            'companyoutlook.index' => ["/company-outlook?$c", "/company-outlook?$c&delay=30"], 'companyoutlook.budget' => ["/company-outlook/budget?$c&basis=" . Basis::SALES . '&year=2026-01'],
            'companycustomers.index' => ["/company-customers?$c"], 'companycustomers.records' => $say("/company-customers/list?$c&list=%s", ['lapsed', 'all', 'loyal']),
            'companystock.index' => ["/company-stock?$c"], 'companystock.item' => ["/company-stock/item?$c&item=p:$connection:11"],
            'sources.quality' => ["/source-quality?$c"], 'sources.months' => $say("/source-quality/months?$c&figure=%s", array_keys(\App\Support\Sources\SourceMonths::FIGURES)),
            'companybooks.audit' => $say("/company-books/audit?$c&state=%s", array_keys(\App\Support\Insights\Books\Audit\BooksFindings::STATES)), 'companybooks.finding' => array_map(fn ($id) => "/company-books/audit/$id", $findings),
            'companychanges.index' => ["/company-changes?$c"], 'companychanges.show' => $say("/company-changes/one?$c&what=%s", array_keys(ChangeCatalogue::ALL)),
            'closing.index' => ["/finance-closing?$c"], 'mobile.ops.closing' => ["$m/closing?$c"], 'mobile.ops.exchange_rates' => ["$m/exchange-rates"],
            'pricing' => ['/pricing', "/pricing?view=orders&$c&period=custom&from=2026-05-01&to=2026-08-31"],
            'companybooks.kinds' => ["/company-books/kinds?$c", "/company-books/kinds?$c&side=income"], 'mobile.ops.books.kinds' => ["$m/books/kinds?$c"],
            'companybooks.choices' => $say("/company-books/choices?$c&of=%s", ['tax', 'role']), 'mobile.ops.books.choices' => $say("$m/books/choices?$c&of=%s", ['tax', 'role']),
            'mobile.ops.sources' => ["$m/sources?$c"], 'mobile.ops.sources.months' => ["$m/sources/months?$c"],
            'mobile.ops.books.audit' => ["$m/books/audit?$c"], 'mobile.ops.books.audit.finding' => array_map(fn ($id) => "$m/books/audit/$id", $findings),
            'mobile.ops.changes' => ["$m/changes?$c"], 'mobile.ops.changes.one' => $say("$m/changes/one?$c&what=%s", array_keys(ChangeCatalogue::ALL)),
            'strategy.index' => ["/strategy?$c"], 'strategy.show' => ["/strategy/$plan"], 'strategy.edit' => ["/strategy/$plan/edit"], 'strategy.difference' => ["/strategy/$plan/difference"], 'strategy.review' => ["/strategy/$plan/review/$review"],
            'reportcenter.show' => $say("/report-center/%s?$c", $runs),
            'ai.workforce.show' => ["/ai/workforce/$staff"],
            'mobile.ops.sales' => ["$m/sales?$c"], 'mobile.ops.sales.evidence' => $say("$m/sales/evidence?$c&metric=%s&$span", $metrics),
            'mobile.ops.books' => ["$m/books?$c"], 'mobile.ops.books.statement' => $say("$m/books/statement/%s?$c", $sheets), 'mobile.ops.books.aging' => $say("$m/books/aging?$c&side=%s", $sides),
            'mobile.ops.books.lines' => ["$m/books/lines?$c&account={$src}:1&to=2026-08-31"], 'mobile.ops.books.receipts' => ["$m/books/receipts?$c"],
            'mobile.ops.outlook' => ["$m/outlook?$c"], 'mobile.ops.customers' => ["$m/customers?$c"], 'mobile.ops.customers.list' => $say("$m/customers/list?$c&list=%s", ['lapsed', 'all', 'loyal']),
            'mobile.ops.stock' => ["$m/stock?$c"], 'mobile.ops.stock.item' => ["$m/stock/item?$c&item=p:$connection:11"],
            'mobile.ops.plans.index' => ["$m/plans?$c"], 'mobile.ops.plans.show' => ["$m/plans/$plan"], 'mobile.ops.plans.review' => ["$m/plans/$plan/reviews/$review"],
            'mobile.ops.plans.version' => ["$m/plans/$plan/versions/1"], 'mobile.ops.plans.difference' => ["$m/plans/$plan/difference"],
            'mobile.ops.reports.run' => $say("$m/reports/run/%s?$c", $runs),
            'mobile.ops.workforce.show' => ["$m/workforce/$staff"], 'mobile.ops.workforce.task' => ["$m/workforce/tasks/$task"],
            'mobile.ops.compliance' => ["$m/compliance?$c"], 'mobile.ops.compliance.risks' => ["$m/compliance/risks?$c"], 'mobile.ops.compliance.filings' => ["$m/compliance/filings?$c"], 'mobile.ops.compliance.record' => $records,
            'mobile.ops.continuity' => ["$m/continuity?$c"], 'mobile.ops.continuity.show' => ["$m/continuity/$written"],
            'compliance.board' => $say("/compliance-board?$c&tab=%s", array_keys(\App\Support\Insights\Duties\DutyScreen::TABS)),
        ];
    }
}
