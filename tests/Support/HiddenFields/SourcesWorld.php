<?php

namespace Tests\Support\HiddenFields;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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
        $row = new Row('1001', CarbonImmutable::parse('2026-08-20T10:00:00Z'), ['number' => '1001', 'placed_at' => '2026-08-20T09:00:00Z', 'state' => 'placed', 'currency' => 'KWD', 'goods' => '10', 'shipping' => '2.500', 'total' => '12.500'], []);
        app(TakesFactsIn::class)->take(SourceScope::of($shop), 'orders', [$row], new Taking(Taking::INCREMENTAL, 'invented', 1));
        $case = DB::table('reconciliation_cases')->insertGetId(['company_id' => $co, 'kind' => 'order_payment', 'about' => 'orders', 'connect_source_id' => $shop->id, 'about_key' => '1001', 'currency' => 'KWD', 'state' => 'open', 'reason' => 'discrepancy',
            'expected' => '12.500', 'observed' => '10', 'difference' => '2.500', 'parts' => '[]', 'evidence' => '[]', 'on_day' => '2026-08-20', 'mark' => md5('1001'), 'opened_at' => now(), 'moved_at' => now()]);
        DB::table('audits')->where('id', '>', $last)->delete();
        [$m, $record] = ['/api/mobile/v1/ops', "dataset=orders&source={$shop->id}&key=1001"];

        return [
            'storesales.index' => ["/store-sales?company=$co"], 'sourcereview.index' => ["/source-review?company=$co", "/source-review?company=$co&tab=cases"],
            'sourcereview.case' => ["/source-review/cases/$case"], 'sourcereview.record' => ["/source-review/record?$record"],
            'mobile.ops.store_sales' => ["$m/store-sales?company=$co"], 'mobile.ops.source_review.questions' => ["$m/source-review/questions?company=$co"], 'mobile.ops.source_review.cases' => ["$m/source-review/cases?company=$co"],
            'mobile.ops.source_review.case' => ["$m/source-review/cases/$case"], 'mobile.ops.source_review.record' => ["$m/source-review/record?$record"],
        ];
    }
}
