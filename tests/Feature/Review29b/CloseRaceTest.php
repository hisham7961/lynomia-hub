<?php

namespace Tests\Feature\Review29b;

use App\Models\FinDocument;
use App\Models\User;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** مراجعة 29ب: معاملةٌ مفتوحةٌ تحفظ مستنداً، واعتُمد الإقفالُ على اتصالٍ آخر بعد أن قرأت: `PeriodLock` يقرأ صورتَها القديمة */
class CloseRaceTest extends TestCase
{
    public function test_مستندٌ_يُحفظ_بعد_اعتماد_الإقفال_من_معاملةٍ_بدأت_قبله(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('اتصالان يحتاجان خادمَ قاعدة');

        $was = config('database.default');
        foreach (['race', 'race2'] as $c) config(["database.connections.{$c}" => config("database.connections.{$was}")]);
        $db = DB::connection('race');
        $head = $db->table('audit_chain')->where('id', 1)->value('head');
        $last = (int) $db->table('audits')->max('id');
        [$co, $role, $asker, $signer, $ask] = array_map(fn () => (string) Str::uuid(), range(1, 5));
        $now = ['created_at' => now(), 'updated_at' => now()];
        $refused = false;
        $day = now()->subMonth();
        try {
            foreach (['race', 'race2'] as $c) DB::connection($c)->statement('SET SESSION innodb_lock_wait_timeout = 3');
            $db->table('companies')->insert(['id' => $co, 'name_ar' => 'سباقُ الإقفال'] + $now);
            $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];
            $db->table('roles')->insert(['id' => $role, 'name' => "race{$role}", 'is_owner' => false, 'scope' => 'all', 'flags' => json_encode(['approve' => 1]), 'matrix' => json_encode(['entries' => $all, 'fin' => $all])] + $now);
            foreach ([$asker, $signer] as $id) $db->table('users')->insert(['id' => $id, 'name' => $id, 'email' => "{$id}@example.test", 'password' => 'x', 'role_id' => $role, 'status' => 'نشط', 'companies' => json_encode([$co])] + $now);
            $db->table('company_features')->insert(['id' => (string) Str::uuid(), 'company_id' => $co, 'feature_key' => Closings::FEATURE, 'enabled' => true, 'reason' => 'سباق'] + $now);
            $db->table(PeriodLock::TABLE)->insert(['id' => $ask, 'company_id' => $co, 'through' => now()->subDay()->toDateString(), 'state' => 'asked', 'asked_by' => $asker, 'asked_at' => now()] + $now);

            // المعاملةُ الأولى قرأت شيئاً، كتنفيذ موافقةٍ أو قبول عرض
            $db->beginTransaction();
            $db->table('companies')->where('id', $co)->value('id');

            DB::setDefaultConnection('race2');
            $r = Closings::act(User::findOrFail($signer), $co, 'approve', ['id' => $ask]);
            $this->assertTrue($r['ok'], (string) $r['why']);
            $this->assertSame('closed', DB::connection('race2')->table(PeriodLock::TABLE)->where('id', $ask)->value('state'));

            DB::setDefaultConnection('race');
            try {
                FinDocument::create(['doc_no' => 'RACE-1', 'kind' => 'فاتورة مبيعات', 'date' => $day->toDateString(), 'total' => 100, 'paid' => 0, 'state' => 'مرسلة', 'company_id' => $co, 'currency' => 'د.ك']);
                $db->commit();
            } catch (ValidationException) {
                $refused = true;
                $db->rollBack();
            }
            $this->assertSame([true, 0], [$refused, DB::connection('race2')->table('fin_documents')->where('company_id', $co)->count()], 'مستندٌ في فترةٍ أُقفلت قبل حفظه');
        } finally {
            while ($db->transactionLevel() > 0) $db->rollBack();
            DB::setDefaultConnection($was);
            $docs = $db->table('fin_documents')->where('company_id', $co)->pluck('id')->all();
            $db->table('record_versions')->whereIn('record_id', $docs)->delete();
            $db->table('audits')->where('id', '>', $last)->delete();
            $db->table('fin_documents')->where('company_id', $co)->delete();
            $db->table('notifications_hub')->whereIn('user_id', [$asker, $signer])->delete();
            foreach ([PeriodLock::TABLE, 'company_features'] as $t) $db->table($t)->where('company_id', $co)->delete();
            $db->table('users')->whereIn('id', [$asker, $signer])->delete();
            $db->table('roles')->where('id', $role)->delete();
            $db->table('companies')->where('id', $co)->delete();
            $db->table('audit_chain')->where('id', 1)->update(['head' => $head]);
            DB::purge('race');
            DB::purge('race2');
        }
    }
}
