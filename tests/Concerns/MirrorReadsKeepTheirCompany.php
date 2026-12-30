<?php

namespace Tests\Concerns;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * كلُّ قراءةٍ من المرآة تقول شركتَها.
 *
 * عزلُ أرقام أودو في القارئ لا في النموذج، فقارئٌ جديدٌ ينساه لا يمنعه شيء. فكلُّ استعلامٍ يقرأ جدولَ
 * مستنداتٍ مستوردةٍ بلا `odoo_company_id` يُسقط الاختبارَ الذي مرّ به، أيّاً كان. والمستثنى ما يعمل على
 * الاتصال كلِّه: المزامنةُ وفحصُ المصدر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/Scopes/CompanyScope.php (الفكرةُ لا الشكل)
 */
trait MirrorReadsKeepTheirCompany
{
    /** @var list<string> */
    private array $mirrorReads = [];

    /** ما يقرأ الاتصالَ كلَّه عن قصد، وسببُه */
    private static array $acrossTheConnection = [
        'App\\Support\\Insights\\Books\\BooksWatch::suspenseAccounts' => 'دفاترُ الشركة الأمّ تعمل لفروعها، ولا يخرج منها إلا رقمُ حسابٍ يُقابَل بحسابات الشركة نفسِها',
    ];

    /** ما عمودُ شركته `odoo_company_id` */
    private static string $mirrored = 'sales_orders|sales_order_lines|invoices|invoice_lines|accounts|ledger_lines|reconciles|journals|payments|stock_levels|purchase_orders|purchase_order_lines';

    protected function watchMirrorReads(): void
    {
        DB::listen(function (QueryExecuted $q) {
            if (! preg_match('/^\s*(select|with)\b/i', $q->sql) || ! preg_match('/\b(from|join)\s+[`"]?odoo_(' . self::$mirrored . ')[`"]?/i', $q->sql) || str_contains($q->sql, 'odoo_company_id')) return;
            $by = null;
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $f) {
                $class = $f['class'] ?? '';
                if (str_starts_with($class, 'App\\Support\\Sources\\')) return;
                if (str_starts_with($class, 'App\\') && ! str_starts_with($class, 'App\\Models\\')) $by ??= $class . '::' . $f['function'];
            }
            if ($by !== null && ! isset(self::$acrossTheConnection[$by])) $this->mirrorReads[] = $by . '  ' . $q->sql;
        });
    }

    protected function assertPostConditions(): void
    {
        if ($this->mirrorReads !== []) $this->fail("قراءةٌ من المرآة بلا شركتها:\n" . implode("\n", array_unique($this->mirrorReads)));
        parent::assertPostConditions();
    }
}
