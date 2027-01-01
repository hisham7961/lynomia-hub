<?php

namespace Tests\Feature\Review42;

use App\Models\Strategy\CapitalOption;
use App\Support\Insights\Strategy\Capital\CapitalDesk;
use App\Support\Insights\Strategy\Capital\CapitalTies;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Group\GroupFixture;
use Tests\TestCase;

/** قراران معاً على اتّصالين: الثاني يُودَع بين أوّل قراءةٍ في المعاملة وقفلِها */
class CapitalRaceTest extends TestCase
{
    use GroupFixture;

    protected $connectionsToTransact = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('اتصالان على قاعدةٍ واحدة: MySQL وحدَه');
        $this->bootGroup();
        CompanyFeatures::set($this->owner, SectionAccess::GROUP, (string) $this->head->id, true, 'تجربة');
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    private function option(string $title): CapitalOption
    {
        return CapitalDesk::write($this->owner, (string) $this->head->id, ['act' => 'start', 'title' => $title, 'need' => '100', 'yearly_return' => '50', 'currency' => 'KWD', 'basis' => 'estimated', 'source' => 'س']);
    }

    /** يُودع `$do` على اتّصالٍ آخر بعد أوّل قراءةٍ في معاملة القرار وقبل القفل */
    private function meanwhile(string $sql, array $with): void
    {
        config(['database.connections.other' => config('database.connections.mysql')]);
        $done = false;
        DB::listen(function ($q) use (&$done, $sql, $with) {
            if ($done || $q->connectionName !== 'mysql' || DB::connection('mysql')->transactionLevel() === 0 || ! str_contains($q->sql, 'strategic_capital')) return;
            $done = true;
            $this->assertSame(1, DB::connection('other')->affectingStatement($sql, $with));
        });
    }

    private function decide(string $id, string $to, string $seen): string
    {
        $u = $this->member([$this->head], ['okrs' => ['v' => 1, 'e' => 1], 'projects' => ['v' => 1, 'fieldsec' => 1], 'ideas' => ['v' => 1]], ['flags' => ['approve' => 1]]);
        try {
            CapitalDesk::close($u, $id, $to, 'قرارُ الثاني', $seen);

            return 'passed';
        } catch (ValidationException) {
            return 'refused';
        }
    }

    public function test_two_decisions_on_one_option(): void
    {
        $a = $this->option('أ');
        CapitalTies::tie($this->owner, (string) $this->option('بعيد')->id, (string) $this->option('أبعد')->id, 'either', null);   // الجدولُ ليس فارغاً
        $this->meanwhile("update strategic_capital_options set state = 'declined', close_reason = 'قرارُ الأوّل', closed_by = ?, closed_at = now() where id = ?", [$this->owner->id, $a->id]);
        $said = $this->decide((string) $a->id, 'taken', '');
        $this->assertSame(['refused', 'declined', 'قرارُ الأوّل'], [$said, $a->fresh()->state, $a->fresh()->close_reason]);
    }

    public function test_two_decisions_on_two_alternatives(): void
    {
        [$a, $b] = [$this->option('أ'), $this->option('ب')];
        CapitalTies::tie($this->owner, (string) $a->id, (string) $b->id, 'either', null);
        $seen = CapitalTies::print($b, CapitalTies::of([(string) $this->head->id]));
        $this->meanwhile("update strategic_capital_options set state = 'taken' where id = ?", [$a->id]);
        $said = $this->decide((string) $b->id, 'taken', $seen);
        $this->assertSame(['refused', CapitalOption::OPEN], [$said, $b->fresh()->state]);
    }
}
