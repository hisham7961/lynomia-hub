<?php

namespace Tests\Feature\Review35;

use App\Models\Group\GroupRun;
use App\Models\User;
use App\Support\Group\Entries;
use App\Support\Group\Runs;
use App\Support\Group\Statement;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** قرارٌ يدخل من اتصالٍ ثانٍ ويُثبَّت بعد أن بدأت معاملةُ الأوّل وقبل قفلها: يُرى، ولا يُكتب فوقه */
class SecondRaceTest extends TestCase
{
    use ReviewWorld;

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function pairs(): array
    {
        return ['اعتمادٌ على اعتماد' => ['approve', 'approve', 'approved'], 'ردٌّ على اعتماد' => ['approve', 'refuse', 'approved'], 'اعتمادٌ على ردّ' => ['refuse', 'approve', 'refused'], 'سحبٌ على اعتماد' => ['approve', 'withdraw', 'approved'],
            'اعتمادٌ على سحب' => ['withdraw', 'approve', 'withdrawn'], 'اعتمادٌ وقد كُتب قيد' => ['entry', 'approve', 'waiting'], 'اعتمادٌ وقد كُتب إعداد' => ['setup', 'approve', 'waiting'], 'إرسالان' => ['submit', 'submit', 'waiting']];
    }

    #[DataProvider('pairs')]
    public function test_the_second_sees_the_first(string $first, string $second, string $state): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('يحتاج خادمَ قاعدة');
        config(['database.connections.race' => config('database.connections.mysql')]);
        try {
            $this->bootBooks();
            $maker = $this->member();
            $of = fn () => $this->member(null, ['approvals' => ['v' => 1, 'e' => 1]], ['flags' => ['approve' => 1]]);
            [$one, $two] = [$of(), $of()];
            $this->ready($maker);
            $r = $first === 'submit' ? null : $this->submitted($maker);
            $hash = Statement::live($this->group->fresh(), '2026-06-01', '2026-06-30')['hash'];
            while (DB::transactionLevel() > 0) DB::commit();
            $act = fn (string $do, User $u) => match ($do) {
                'submit' => Runs::submit($maker, $this->group->fresh(), '2026-06-01', '2026-06-30', $hash, 'فرق'),
                'setup' => $this->settle($maker, ['basis' => 'قولٌ آخر']),
                'entry' => Entries::write($maker, $this->group, ['kind' => 'other', 'title' => 'متأخّر', 'note' => 'x', 'lines' => [['line' => 'asset_cash', 'company' => (string) $this->head->id, 'debit' => '1'], ['line' => 'asset_receivable', 'company' => (string) $this->head->id, 'credit' => '1']]], [(string) $this->head->id, (string) $this->sub->id], ['2026-06-01', '2026-06-30']),
                default => Runs::decide($do === 'withdraw' ? $u->newQuery()->findOrFail($maker->id) : $u, (string) $r->id, $do, $r->hash, 'سبب'),
            };
            $did = false;
            Event::listen(TransactionBeginning::class, function (TransactionBeginning $e) use (&$did, $act, $first, $one) {
                if ($did || $e->connectionName !== 'mysql') return;
                $did = true;
                DB::setDefaultConnection('race');
                try {
                    // حسابُه من الاتصال الثاني: وإلا قرأ دورَه داخلَ معاملة الأوّل فثبّت لقطتَها، وذاك من الاختبار لا من الشيفرة
                    $act($first, User::on('race')->findOrFail($one->id));
                } finally {
                    DB::setDefaultConnection('mysql');
                }
            });
            $said = 'مرّ';
            try {
                $act($second, $two);
            } catch (\Throwable $e) {
                $said = $e::class . ': ' . $e->getMessage();
            }
            $this->assertTrue($did);
            $this->assertNotSame('مرّ', $said);
            $this->assertSame([$state], GroupRun::query()->orderBy('id')->pluck('state')->all(), $said);
            if (in_array($first, ['approve', 'refuse'], true)) $this->assertSame((string) $one->id, (string) GroupRun::query()->sole()->decided_by);
        } finally {
            DB::setDefaultConnection('mysql');
            DB::purge('race');
            RefreshDatabaseState::$migrated = false;
        }
    }
}
