<?php

namespace Tests\Feature\Review30;

use App\Models\Connect\ConnectImport;
use App\Models\Company;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Identity\Matcher;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/** الجولةُ السادسة: ما يُقال في صفحة الإقفال بعد استرجاع ملفٍّ طوبقت حركاتُه */
class WhatChangedAfterClosingTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    private const SAYS = 'تغيّر بعد الإقفال';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-05-02 09:00:00');
    }

    /** أُعيد فتحُ الفترة لتُراجَع: تختفي العلامةُ في اللحظة التي يُحتاج إليها، ولم يُقفل شيءٌ من جديد. والصفحةُ تعد بأن تبقى حتى يُقفل */
    #[Test]
    public function reopening_the_period_does_not_clear_what_changed_in_it(): void
    {
        $this->close('2026-03-31');
        $this->takenBack($this->ours, '2026-03-12');
        self::assertTrue($this->isSaid($this->ours));

        DB::table(PeriodLock::TABLE)->update(['state' => 'reopened', 'reopened_at' => now(), 'reopened_by' => $this->owner->id]);
        $this->travel(1)->minutes();
        self::assertTrue($this->isSaid($this->ours), 'ذهبت العلامةُ بإعادة الفتح لا بإقفالٍ جديد');

        $this->close('2026-03-31');
        self::assertFalse($this->isSaid($this->ours));
    }

    /** إقفالُ الشهر التالي ليس إقفالاً لهذا الشهر من جديد */
    #[Test]
    public function closing_the_next_month_does_not_clear_it_and_another_company_is_told_nothing(): void
    {
        $this->close('2026-03-31');
        $this->close('2026-03-31', $this->ownBooks);
        $this->takenBack($this->ours, '2026-03-12');
        $this->close('2026-04-30');

        self::assertTrue($this->isSaid($this->ours));
        self::assertFalse($this->isSaid($this->ownBooks));
    }

    private function isSaid(Company $company): bool
    {
        return str_contains((string) $this->actingAs($this->owner)->get(route('closing.index', ['company' => $company->id]))->assertOk()->getContent(), self::SAYS);
    }

    private function close(string $through, ?Company $company = null): void
    {
        $company ??= $this->ours;
        CompanyFeatures::set($this->owner, Closings::FEATURE, (string) $company->id, true, 'تجربة');
        DB::table(PeriodLock::TABLE)->insert(['id' => (string) Str::uuid(), 'company_id' => $company->id, 'through' => $through, 'state' => PeriodLock::CLOSED, 'asked_by' => $this->owner->id, 'asked_at' => now(), 'decided_by' => $this->owner->id, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->travel(1)->minutes();
    }

    private function takenBack(Company $company, string $day): void
    {
        [$gate, $bank] = [$this->fileSource($company, 'payment_account', 'Invented gate'), $this->fileSource($company)];
        app(TakesFactsIn::class)->take(SourceScope::of($gate), 'payouts', [new Row('2026031', CarbonImmutable::parse("{$day}T10:00:00Z"), ['state' => 'paid', 'made_on' => $day, 'amount' => '250', 'currency' => 'KWD', 'reference' => 'PO-2026031'])], new Taking('test', 'invented', '1', '1'));
        $import = $this->takeFile($this->readAsProposed($this->bring($bank, 'bank.csv', "Date,Description,Amount\n{$day},GATE PO-2026031,250.000\n"), ['amounts' => 'point']));
        self::assertSame(2, app(Matcher::class)->propose((string) $company->id, 'transfer')->linked);
        self::assertSame(ConnectImport::UNDONE, $this->undoFile($import)->state);
        $this->travel(1)->minutes();
    }
}
