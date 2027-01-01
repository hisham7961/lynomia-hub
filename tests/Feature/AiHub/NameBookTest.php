<?php

namespace Tests\Feature\AiHub;

use App\Support\Ai\Privacy\NameBook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** (C-014) الاسمُ المسجّلُ في نصٍّ كما يكتبه الناس، ولا يُقتطَع اسمٌ من كلمة */
class NameBookTest extends TestCase
{
    private function row(string $table, array $values): void
    {
        DB::table($table)->insert($values + ['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** ما وُجد في النصّ كما كُتب فيه @return list<string> */
    private function found(string $text): array
    {
        return array_map(fn (array $n) => substr($text, $n['from'], $n['to'] - $n['from']), (new NameBook)->in($text));
    }

    public function test_يُعرَف_كيفما_كُتب(): void
    {
        foreach (['شركة النخيل للتجارة العامة', 'شركة "الصقر" للتجارة', 'North/South Trading', 'A.B.C (Kuwait) Ltd.', 'مؤسسة أنوار'] as $n) $this->row('clients', ['name' => $n]);
        $this->row('employees', ['name' => 'محمّد عبدالله العتيبي']);
        $this->row('hcps', ['name' => 'د. سارة الخالدي']);
        foreach (['Al-Rayan Foods Co.', 'المؤسسة المتحدة للتجارة'] as $n) $this->row('suppliers', ['name' => $n]);
        $this->row('employees', ['name' => 'رائد بن فهد المؤمن']);

        foreach ([
            'كم على شركة النخيل للتجارة العامة؟' => ['شركة النخيل للتجارة العامة'],
            'كم على شركه النخيل للتجاره العامه؟' => ['شركه النخيل للتجاره العامه'],
            'كم على النخيل للتجارة العامة؟' => ['النخيل'],
            'فاتورةٌ للنخيل والنخيلِ وبالنخيل' => ['لنخيل', 'النخيلِ', 'النخيل'],
            'وشركة النخيل للتجارة العامة أيضاً' => ['شركة النخيل للتجارة العامة'],
            'أنوار أغلقت' => ['أنوار'],
            'عند شركة الصقر للتجارة' => ['شركة الصقر للتجارة'],
            'عند شركة "الصقر" للتجارة' => ['شركة "الصقر" للتجارة'],
            'NORTH/SOUTH TRADING owes' => ['NORTH/SOUTH TRADING'],
            'A.B.C (Kuwait) Ltd. owes' => ['A.B.C (Kuwait) Ltd.'],
            'محمد عبدالله العتيبي ثم محمد العتيبي' => ['محمد عبدالله العتيبي', 'محمد العتيبي'],
            // الاسمُ على وجوهه: «عبد الله» كلمتين، و«بن»، وأوّلُه مع أيِّ ما بعده، و«رايد»
            'محمد عبد الله العتيبي، ولمحمد عبد الله' => ['محمد عبد الله العتيبي', 'محمد عبد الله'],
            'محمد بن عبدالله العتيبي' => ['محمد بن عبدالله العتيبي'],
            'رايد المومن ورائد فهد ورائد بن فهد المؤمن' => ['رايد المومن', 'رائد فهد', 'رائد بن فهد المؤمن'],
            'عبدالله العتيبي وعبد الله' => [],                  // بلا أوّله: غيرُه من أهله
            'Al Rayan Foods, AlRayan Foods, al-rayan foods' => ['Al Rayan Foods', 'AlRayan Foods', 'al-rayan foods'],
            'عند المتحدة للتجارة' => ['المتحدة'],
            'عبد القادر وعبد' => [],
            'راجع سارة الخالدي ود. سارة الخالدي' => ['سارة الخالدي', 'سارة الخالدي'],
            '{"name":"محمد\nالعتيبي"}' => [],                 // سطرٌ بينهما
            'سلّم محمد. العتيبي قال' => [],                     // جملتان
            '{"سارة الخالدي":5}' => ['سارة الخالدي'],
            'النخيلية وانتخيل ونوار' => [],
            'محمد حضر' => [],                                   // الأولُ وحدَه
            'AxBxC (Kuwait) Ltd.' => [],
        ] as $text => $names) $this->assertSame($names, $this->found($text), $text);
    }

    /** الأطولُ أوّلاً، فلا يبقى «للتجارة» بعد الرمز يدلّ عليه */
    public function test_الأطولُ_أوّلاً(): void
    {
        $this->row('clients', ['name' => 'نجم الخليج']);
        $this->row('suppliers', ['name' => 'نجم الخليج للشحن السريع']);

        $this->assertSame(['نجم الخليج للشحن السريع', 'نجم الخليج'], $this->found('نجم الخليج للشحن السريع ونجم الخليج'));
    }

    /** عميلٌ اسمُه كلمةٌ من كلام Hub لا يُخفيها من كلِّ جملة. يُعرَف ويُترك القرارُ لصفّه */
    public function test_كلمةٌ_عاديةٌ_لا_تُعدّ_اسماً_وحدَها(): void
    {
        foreach (['المتجر', 'hub', 'مي', 'أمنيات'] as $n) $this->row('clients', ['name' => $n]);
        $book = new NameBook;
        $common = [];
        foreach ($book->in('المتجر hub مي أمنيات {"hub":1}') as $n) $common[] = $book->form($n['form'])['common'];
        $this->assertSame([true, true, true, false], $common, 'واسمُ حقلٍ في JSON لا يُعدّ');
    }

    /** جدولٌ جديدٌ فيه اسمُ شخصٍ أو جهةٍ يُذكر في السجلّ أو يُقال لماذا لا */
    public function test_كلُّ_عمودِ_اسمٍ_في_القاعدة_محسوم(): void
    {
        $not = [
            // شيءٌ تملكه الشركة أو تتابعه، لا شخصٌ ولا طرف
            'name' => 'ai_offices ai_deployments alert_rules api_tokens applications assets automations bank_accounts brands budgets carriers company_groups competitors cost_centers cycles dashboards databases_reg decision_options documents domains'
                . ' endpoint_policies engagements entity_taxes flows inbound_hooks integrations_api job_batches kpi_defs ledger_accounts payroll_runs personal_access_tokens planning_trials pricing_plans products projects recurring_docs roles saved_views servers'
                . ' services sign_template_versions sign_templates skills stock_items strategic_initiatives strategic_plans terrassigns territories visits webhooks websites work_days_off audits sqlite_sequence'
                . ' odoo_accounts odoo_companies odoo_connections odoo_invoice_lines odoo_invoices odoo_journals odoo_payments odoo_products odoo_purchase_order_lines odoo_purchase_orders odoo_sales_order_lines odoo_sales_orders odoo_uoms odoo_taxes company_groups entity_taxes'
                . ' competitor_items improvements markets marketing_campaigns page_facts watched_pages'
                . ' connect_accounts connect_mappings connect_sources fabric_campaigns fabric_listings fabric_order_lines fabric_plans fabric_promotions fabric_resources fabric_service_checks fabric_supply_lines',
            'customer' => 'fabric_orders fabric_charges fabric_bills fabric_subscriptions',   // بصمةٌ لا اسم (`Fabric\Intake\Persons`)
            'party' => 'odoo_payments',          // customer أو supplier
            'owner' => 'cache_locks',
        ];
        $missing = [];
        foreach (Schema::getTables() as $t) {
            $table = $t['name'];
            foreach (Schema::getColumnListing($table) as $column) {
                if (! in_array($column, ['name', 'contact', 'party', 'partner', 'customer', 'vendor', 'signer_name', 'owner', 'full_name', 'client_name', 'supplier_name', 'partner_name'], true)) continue;
                $known = ($column === 'name' && isset(NameBook::RECORDS[$table])) || isset(NameBook::MENTIONS[$table][$column]);
                if (! $known && ! in_array($table, explode(' ', $not[$column] ?? ''), true)) $missing[] = $table . '.' . $column;
            }
        }
        $this->assertSame([], $missing, 'أضفها إلى NameBook، أو إلى المستثنى هنا بسببه');
    }

    /** لا يُسأل عن نصٍّ لا جديد في كلماته */
    public function test_القاعدةُ_تُسأل_عن_الجديد_وحدَه(): void
    {
        $this->row('clients', ['name' => 'نجم الخليج']);
        $book = new NameBook;
        $book->in('كم على نجم الخليج؟');
        DB::enableQueryLog();
        $this->assertCount(1, $book->in('نجم الخليج كم؟'));
        $this->assertSame([], DB::getQueryLog());
        $this->row('clients', ['name' => 'درة البحر']);
        $this->assertCount(2, $book->in('درة البحر ونجم الخليج'));
    }
}
