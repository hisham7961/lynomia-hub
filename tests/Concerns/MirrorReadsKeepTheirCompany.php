<?php

namespace Tests\Concerns;

use App\Support\Fabric\Datasets\Datasets;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * كلُّ قراءةٍ من المرآة تقول شركتَها، وكذلك حقائقُ المصادر، ولا يكتب هذه إلا إدخالُها وحفظُها.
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

    /** ما يمسّ حقائقَ الشركات كلِّها عن قصد */
    private static array $acrossTheFacts = [
        'App\\Support\\Fabric\\Intake\\Tables::last' => 'رقمُ آخر حالةٍ كُتبت لا غير: ما بعده دخل بعد بدء القراءة',
        'App\\Console\\Commands\\HubBackup' => 'النسخةُ نسخةُ القاعدة كلِّها',
        'App\\Console\\Commands\\HubImportJson' => 'والاستعادةُ كذلك',
        'App\\Support\\Ai\\Privacy\\NameBook::learn' => 'يستر الأسماءَ قبل خروجها فيعرفها كلَّها، كأسماء العملاء. ولا يُبقي منها إلا ما كان في النصّ نفسِه',
        'App\\Support\\Security\\KeyRotation' => 'يعيد ختمَ كلِّ مختومٍ بمفتاح التطبيق القائم',
    ];

    private static ?string $facts = null;

    /** ما عمودُ شركته `odoo_company_id` */
    private static string $mirrored = 'sales_orders|sales_order_lines|invoices|invoice_lines|accounts|ledger_lines|reconciles|journals|payments|stock_levels|purchase_orders|purchase_order_lines';

    protected function watchMirrorReads(): void
    {
        DB::listen(function (QueryExecuted $q) {
            if (str_contains($q->sql, 'fabric_')) $this->watchFacts($q->sql);
            if (str_contains($q->sql, 'fabric_authorit') || str_contains($q->sql, 'reconciliation_')) $this->watchDecisions($q->sql);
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

    private function watchFacts(string $sql): void
    {
        self::$facts ??= 'records|' . implode('|', array_merge(...array_values(array_map(static fn ($set): array => [$set->key, ...array_keys($set->children)], Datasets::all()))));
        if (! preg_match('/\b(from|join|into|update)\s+[`"]?fabric_(' . self::$facts . ')[`"]?(\s|$)/i', $sql)) return;
        $isWrite = ! preg_match('/^\s*(select|with)\b/i', $sql);
        // في شرطها لا في أعمدتها، ومن لا شركةَ له يسأل عن لا شيء (`0 = 1`). والإدراجُ يكتبها في الصفّ
        $isTold = (bool) preg_match(preg_match('/^\s*insert\b/i', $sql) ? '/\bcompany_id\b/' : '/\b(where|on)\b.*(\bcompany_id\b|\b0 = 1\b)/is', $sql);
        if (! $isWrite && $isTold) return;
        $by = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $f) {
            $class = $f['class'] ?? '';
            if (isset(self::$acrossTheFacts[$class]) || isset(self::$acrossTheFacts["{$class}::{$f['function']}"])) return;
            if (str_starts_with($class, 'App\\') && ! str_starts_with($class, 'App\\Models\\')) $by ??= "{$class}::{$f['function']}";
        }
        if ($by === null || ($isTold && preg_match('/^App\\\\Support\\\\Fabric\\\\(Intake|Keep)\\\\/', $by))) return;
        $this->mirrorReads[] = "{$by}  {$sql}";
    }

    /** من يتكلم وما لم يتّفق: تُقرأ بشركتها، ولا يكتبها إلا من يحكم فيها ويترك أثرَها */
    private function watchDecisions(string $sql): void
    {
        if (! preg_match('/\b(from|join|into|update)\s+[`"]?(fabric_authorit\w+|reconciliation_\w+)/i', $sql, $of)) return;
        $isWrite = ! preg_match('/^\s*(select|with)\b/i', $sql);
        $isTold = (bool) preg_match(preg_match('/^\s*insert\b/i', $sql) ? '/\bcompany_id\b/' : '/\b(where|on)\b.*(\bcompany_id\b|\b0 = 1\b)/is', $sql);
        $by = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $f) {
            $class = $f['class'] ?? '';
            if (isset(self::$acrossTheFacts[$class])) return;
            if (str_starts_with($class, 'App\\') && ! str_starts_with($class, 'App\\Models\\')) $by ??= "{$class}::{$f['function']}";
        }
        // أصواتُ القرار تُقرأ معه برقمه: قُرئ هو بشركته
        $isWithIts = ! $isWrite && $of[2] === 'fabric_authority_voices' && str_contains($sql, 'fabric_authority_id');
        if ($by === null || $isWithIts || ($isTold && ! $isWrite) || ($isTold && preg_match('/^App\\\\Support\\\\Fabric\\\\(Authority|Reconcile)\\\\/', $by))) return;
        $this->mirrorReads[] = "{$by}  {$sql}";
    }

    protected function assertPostConditions(): void
    {
        if ($this->mirrorReads !== []) $this->fail("قراءةٌ بلا شركتها، أو كتابةُ حقيقةٍ من غير بابها:\n" . implode("\n", array_unique($this->mirrorReads)));
        parent::assertPostConditions();
    }
}
