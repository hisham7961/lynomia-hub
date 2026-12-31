<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Matcher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * جوابان عن سؤالٍ واحدٍ في اللحظة نفسها، والقواعدُ معهما: كلُّ واحدٍ عمليةٌ واتصالٌ وحدَه، على MySQL.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Identity/TwoAtOnceAnswerOneQuestionTest.php
 */
class TwoAtOnceAnswerOneQuestionTest extends TestCase
{
    public function test_a_yes_and_a_no_at_the_same_moment_and_the_rules_with_them_leave_one_answer(): void
    {
        $this->race(function (Connection $db, string $company, array $sources, string $user): void {
            // عشرةُ أسئلةٍ بين متجرين، ومعها خمسةٌ يربطها الرمز
            $question = $db->table('fabric_entity_links')->where('company_id', $company)->where('state', 'proposed')->whereNull('valid_to')->orderBy('id')->get(['id', 'fabric_entity_id']);
            $this->assertCount(10, $question);
            foreach ([0, 1, 2] as $round) {
                $one = $question[$round];
                $lock = (string) $db->table('fabric_entities')->where('id', $one->fabric_entity_id)->value('lock_version');
                $came = $this->atOnce($company, [['yes', (string) $one->id, $lock, $user], ['no', (string) $one->id, $lock, $user], ['match']]);
                $answers = array_values(array_diff(array_column($came, 'came'), ['matched']));
                $this->assertCount(1, array_intersect($answers, ['yes', 'no']), 'جوابٌ واحدٌ يُقبل: ' . implode('، ', $answers));
                $this->assertCount(1, array_intersect($answers, ['answered_already', 'changed_meanwhile']), implode('، ', $answers));
                $this->assertSame(1, $db->table('fabric_entity_changes')->where('company_id', $company)->whereNotNull('made_by')->where('fabric_entity_id', $one->fabric_entity_id)->count());
                $this->assertSame(0, $db->table('fabric_entity_links')->where('id', $one->id)->where('state', 'proposed')->whereNull('valid_to')->count());
            }
            $this->assertStandsOnce($db, $company);
        });
    }

    /** ثلاثةُ تشغيلاتٍ للقواعد معاً لا تصنع شيئاً مرّتين ولا تسأل مرّتين */
    public function test_the_rules_running_three_times_at_once_link_and_ask_once(): void
    {
        $this->race(function (Connection $db, string $company): void {
            $came = $this->atOnce($company, [['match'], ['match'], ['match']]);
            $this->assertSame([10, 10], [array_sum(array_column($came, 'linked')), array_sum(array_column($came, 'asked'))]);
            $this->assertStandsOnce($db, $company);
            $this->assertSame(10, $db->table('fabric_entity_links')->where('company_id', $company)->where('state', 'proposed')->whereNull('valid_to')->count());
        }, isAsked: false);
    }

    private function assertStandsOnce(Connection $db, string $company): void
    {
        $standing = $db->table('fabric_entity_links')->where('company_id', $company)->whereNotNull('live_key');
        $this->assertSame((clone $standing)->count(), (clone $standing)->distinct()->count(DB::raw("concat(origin, '|', live_key)")));
        // ولا شيءَ بلا رابطٍ يقوم عليه سوى ما صار جزءاً من غيره
        $this->assertSame(0, $db->table('fabric_entities as e')->where('e.company_id', $company)->where('e.state', 'stands')->whereNotExists(static fn ($q) => $q->from('fabric_entity_links as l')->whereColumn('l.fabric_entity_id', 'e.id')->whereNotNull('l.live_key'))->count());
    }

    /** @param list<list<string>> $workers @return list<array<string, mixed>> */
    private function atOnce(string $company, array $workers): array
    {
        $at = microtime(true) + 3;
        $running = [];
        foreach ($workers as $its) {
            $process = proc_open([PHP_BINARY, base_path('tests/Support/identity_worker.php'), (string) $at, $company, ...$its], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_filter(getenv(), 'is_string'));
            $running[] = [$process, $pipes];
        }
        $came = [];
        foreach ($running as [$process, $pipes]) {
            [$said, $err] = [(string) stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2])];
            $this->assertSame(0, proc_close($process), 'سقطت عمليّة: ' . mb_substr($said . $err, 0, 1500));
            // ومن سقط عند الكتابة لا يقول شيئاً: لا يكفي أن يخرج بسلام
            $this->assertArrayHasKey('came', (array) json_decode($said, true), 'سقطت عمليّة: ' . mb_substr($said . $err, 0, 1500));
            $came[] = (array) json_decode($said, true);
        }

        return $came;
    }

    /** @param callable(Connection, string, list<string>, string): void $then */
    private function race(callable $then, bool $isAsked = true): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('عملان معاً يحتاجان خادمَ قاعدة');

        // اتصالٌ خارج معاملة الاختبار: ما يكتبه تراه العمليات، ويُمحى في النهاية بيده
        $was = config('database.default');
        config(['database.connections.race' => config("database.connections.{$was}")]);
        $db = DB::connection('race');
        $head = $db->table('audit_chain')->where('id', 1)->value('head');
        [$company, $account, $user] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $sources = [(string) Str::uuid(), (string) Str::uuid()];
        try {
            $db->table('companies')->insert(['id' => $company, 'name_ar' => 'شركةُ السباق', 'created_at' => now(), 'updated_at' => now()]);
            $db->table('users')->insert(['id' => $user, 'name' => 'متسابق', 'email' => "{$user}@example.test", 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            $db->table('connect_accounts')->insert(['id' => $account, 'company_id' => $company, 'provider' => 'invented', 'name' => 'سباق', 'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            foreach ($sources as $at => $source) $db->table('connect_sources')->insert(['id' => $source, 'company_id' => $company, 'connect_account_id' => $account, 'held_by' => $company, 'kind' => 'store', 'source_key' => "race{$at}", 'live_key' => $source,
                'name' => "سباق {$at}", 'currency' => 'KWD', 'state' => 'given', 'created_at' => now(), 'updated_at' => now()]);
            $db->table('company_features')->insert(['id' => (string) Str::uuid(), 'company_id' => $company, 'feature_key' => FactScope::FEATURE, 'enabled' => true, 'reason' => 'سباق', 'created_at' => now(), 'updated_at' => now()]);
            DB::setDefaultConnection('race');
            foreach ($sources as $at => $source) {
                $rows = [];
                foreach (['Lavender soap', 'Oak table', 'Green lamp', 'Winter coat', 'Copper kettle', 'Garden chair', 'Paper notebook', 'Silver spoon', 'Cotton towel', 'Leather wallet'] as $n => $name) {
                    $rows[] = new Row("n{$n}", CarbonImmutable::parse('2026-03-02T10:00:00Z'), ['product_key' => "n{$n}", 'name' => $name, 'state' => 'live', 'price' => '5', 'currency' => 'KWD']);
                }
                for ($n = 0; $n < 5; $n++) $rows[] = new Row("s{$n}", CarbonImmutable::parse('2026-03-02T10:00:00Z'), ['product_key' => "s{$n}", 'name' => "Parcel {$at}{$n}", 'sku' => "RACE-{$n}", 'state' => 'live', 'price' => '5', 'currency' => 'KWD']);
                $this->app->make(TakesFactsIn::class)->take(SourceScope::of(ConnectSource::query()->findOrFail($source)), 'listings', $rows, new Taking(Taking::INCREMENTAL, 'invented', 1));
            }
            if ($isAsked) $this->app->make(Matcher::class)->propose($company, 'product');
            DB::setDefaultConnection($was);
            $then($db, $company, $sources, $user);
        } finally {
            DB::setDefaultConnection($was);
            foreach (['fabric_entity_changes', 'fabric_entity_links', 'fabric_entities', 'fabric_listings', 'fabric_records'] as $table) $db->table($table)->where('company_id', $company)->delete();
            $db->table('fabric_turns')->whereIn('connect_source_id', [...$sources, $company])->delete();
            foreach (['audits' => 'record_id', 'company_features' => 'company_id', 'connect_sources' => 'company_id'] as $table => $by) $db->table($table)->where($by, $company)->delete();
            // ورأسُ السلسلة يعود مع قيودها، وإلا انكسر فحصُها في كلِّ اختبارٍ بعده
            $db->table('audit_chain')->where('id', 1)->update(['head' => $head]);
            $db->table('connect_accounts')->where('id', $account)->delete();
            $db->table('users')->where('id', $user)->delete();
            $db->table('companies')->where('id', $company)->delete();
            DB::purge('race');
        }
    }
}
