<?php

namespace Tests\Support\HiddenFields;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Connect\Files\FileSources;
use App\Support\Connect\Files\ForAWhile;
use App\Support\Connect\Files\Imports;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Intake\Persons;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** حقائقُ المصادر في عالَم المسح: متجرٌ له طلب، وحالةٌ لم يتّفق فيها طرفان. أبوابُها حقُّ المبالغ والبنوك، ولا تقرأ حقلاً من وحدة */
final class SourcesWorld
{
    /** @return array<string, list<string>> البابُ ⇒ روابطُه */
    public static function open(User $owner, string $co): array
    {
        $last = (int) DB::table('audits')->max('id');
        CompanyFeatures::set($owner, FactScope::FEATURE, $co, true, 'مسح');
        $account = ConnectAccount::create(['company_id' => $co, 'provider' => 'invented', 'name' => 'حسابُ متجر', 'state' => ConnectAccount::ACTIVE]);
        $shop = ConnectSource::create(['company_id' => $co, 'connect_account_id' => $account->id, 'held_by' => $co, 'kind' => 'store', 'name' => 'متجرُ الواحة', 'source_key' => 'sweep', 'live_key' => 'sweep', 'currency' => 'KWD', 'state' => ConnectSource::GIVEN, 'given_at' => now()]);
        $row = new Row('1001', CarbonImmutable::parse('2026-08-20T10:00:00Z'), ['number' => '1001', 'placed_at' => '2026-08-20T09:00:00Z', 'state' => 'placed', 'currency' => 'KWD', 'goods' => '10', 'shipping' => '2.500', 'total' => '12.500', 'customer' => app(Persons::class)->digest($co, 'customer', 'sweep@customer.example')], []);
        app(TakesFactsIn::class)->take(SourceScope::of($shop), 'orders', [$row], new Taking(Taking::INCREMENTAL, 'invented', 1));
        $case = DB::table('reconciliation_cases')->insertGetId(['company_id' => $co, 'kind' => 'order_payment', 'about' => 'orders', 'connect_source_id' => $shop->id, 'about_key' => '1001', 'currency' => 'KWD', 'state' => 'open', 'reason' => 'discrepancy',
            'expected' => '12.500', 'observed' => '10', 'difference' => '2.500', 'parts' => '[]', 'evidence' => '[]', 'on_day' => '2026-08-20', 'mark' => md5('1001'), 'opened_at' => now(), 'moved_at' => now()]);
        [$statement, $table] = self::files($owner, $co);
        $books = OdooConnection::create(['name' => 'دفاترُ المسح', 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test'])->id;
        $mirror = OdooCompany::create(['connection_id' => $books, 'odoo_id' => 1, 'name' => 'الواحة', 'currency_code' => 'KWD', 'company_id' => $co])->id;
        $told = ['connection_id' => $books, 'created_at' => now(), 'updated_at' => now()];
        DB::table('odoo_partners')->insert($told + ['id' => (string) Str::uuid(), 'odoo_id' => 7, 'name' => 'عميل مخترع']);
        DB::table('odoo_sales_orders')->insert($told + ['id' => (string) Str::uuid(), 'odoo_company_id' => $mirror, 'odoo_id' => 9, 'name' => 'S9', 'state' => 'draft', 'order_day' => '2026-08-20', 'currency_code' => 'KWD', 'amount_total' => '3', 'amount_untaxed' => '3', 'partner_odoo_id' => 7]);
        DB::table('audits')->where('id', '>', $last)->delete();
        [$m, $record] = ['/api/mobile/v1/ops', "dataset=orders&source={$shop->id}&key=1001"];

        return [
            'sources.files.index' => ["/sources/files?company=$co"], 'sources.files.show' => ["/sources/files/$statement", "/sources/files/$table?columns=1"], 'sources.files.template' => ['/sources/files/template?kind=bank'],
            'storesales.index' => ["/store-sales?company=$co"], 'sourcereview.index' => ["/source-review?company=$co", "/source-review?company=$co&tab=cases"],
            'sourcereview.join' => ["/source-review/join?company=$co&n=1001&q=S9", "/source-review/join?company=$co&order={$shop->id}|1001&partner=$books|7"],
            'sourcereview.case' => ["/source-review/cases/$case"], 'sourcereview.record' => ["/source-review/record?$record"],
            'mobile.ops.store_sales' => ["$m/store-sales?company=$co"], 'mobile.ops.source_review.questions' => ["$m/source-review/questions?company=$co"], 'mobile.ops.source_review.cases' => ["$m/source-review/cases?company=$co"],
            'mobile.ops.source_review.case' => ["$m/source-review/cases/$case"], 'mobile.ops.source_review.record' => ["$m/source-review/record?$record"],
        ];
    }

    /**
     * كشفٌ أُدخل، وجدولٌ أحضره غيرُ القارئ وينتظر من يقول ما تعنيه أعمدتُه. ولا يبقى منهما ملفٌّ على القرص.
     *
     * @return array{int, int}
     */
    private static function files(User $owner, string $co): array
    {
        [$source, $imports, $made] = [app(FileSources::class)->open($co, $owner, 'bank_account', 'كشوفُ المسح', 'KWD', 'Asia/Kuwait'), app(Imports::class), []];
        foreach (['sweep.sta' => ":20:SWEEP\r\n:25:0100200300\r\n:28C:1/1\r\n:60F:C260801KWD100,\r\n:61:2608050805C41,125NTRFS1//S1\r\n:86:Invented payment\r\n:62F:C260820KWD141,125\r\n-\r\n",
            'sweep.csv' => "Reference,Booked,Details,Paid out,Paid in\nW-1,13/08/2026,Invented rent,,512.375\n"] as $name => $contents) {
            file_put_contents($path = (string) tempnam(sys_get_temp_dir(), 'sweep'), $contents);
            $made[] = $one = $imports->now($imports->bring($source, $owner, ['name' => $name, 'extension' => substr($name, -3), 'bytes' => strlen($contents), 'sha256' => hash('sha256', $contents), 'path' => $path]));
            unlink($path);
        }
        $taken = $imports->now($imports->take($made[0], $owner, (string) $made[0]->looked_digest, array_column($made[0]->found['findings'], 'code'), 'Invented for the sweep.'));
        if ($taken->state !== ConnectImport::TAKEN) throw new \RuntimeException('لم يُدخل كشفُ المسح: ' . json_encode($taken->found));
        app(ForAWhile::class)->drop($made[1]);

        return [(int) $taken->id, (int) $made[1]->id];
    }
}
