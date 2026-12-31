<?php

namespace Tests\Feature\Books;

use App\Models\AiFinding;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Auditor\Auditor;
use App\Support\Ai\Auditor\AuditorSignals;
use App\Support\Ai\Auditor\Detectors\BooksFindings;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\Cache;

/** ما رصده راصدُ الدفاتر يصير ملاحظةً عند المدقّق، ومنها إلى «اسأل»، لقارئ الدفاتر وحدَه (C-034) */
class BooksFindingsTest extends BooksCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->chart();
        CompanyFeatures::set($this->owner, BooksWatch::FEATURE, $this->co->id, true, 'تجربة');
        // نقدٌ سالب
        $this->entry('2026-05-02', [[60, '1500', '0'], [10, '0', '1500']]);
    }

    private function round(): void
    {
        BooksWatch::check($this->co->id);
        $r = Auditor::run();
        $this->assertNull($r[BooksFindings::KEY]['error']);
        Cache::flush();
    }

    private function asks(array $companies, array $matrix): User
    {
        $u = $this->reader($companies, $matrix);
        $u->role->forceFill(['flags' => [AskPolicy::FLAG => 1] + (array) $u->role->flags])->save();

        return $u->fresh();
    }

    /** @return list<string> */
    private function told(User $u, array $args = []): array
    {
        $this->actingAs($u);
        $r = AskTools::run('hub_findings', $args, $u);
        $this->assertTrue($r['ok'], (string) $r['error']);

        return array_column($r['rows'], 'finding');
    }

    public function test_ملاحظةُ_الدفاتر_تُحفظ_عند_المدقّق_وتصل_الأداةَ_لقارئها(): void
    {
        $this->round();

        $f = AiFinding::query()->where('detector', BooksFindings::KEY)->sole();
        $this->assertSame(['open', 'companies', $this->co->id], [$f->status, $f->subject_module, $f->subject_id]);
        $u = $this->asks([$this->co->id], $this->booksMatrix(cash: true));
        $this->assertStringContainsString('رصيدُ نقدٍ سالبٌ', $this->told($u)[0]);
        $this->assertCount(1, $this->told($u, ['module' => 'fin']), 'ومن سأل عن المالية يجدها');
        $this->assertStringContainsString('/company-books/lines', (string) AuditorSignals::visibleTo($u)[0]['url']);
        $this->assertStringNotContainsString('1500', $f->summary . $f->suggestion, 'بلا مبالغ');
    }

    public function test_ولا_تصل_من_لا_يقرأ_الدفاتر(): void
    {
        $this->round();
        $full = $this->booksMatrix(cash: true);
        $without = fn (string $m) => array_replace($full, [$m => ['v' => 0]]);

        $this->assertSame([], $this->told($this->asks([$this->co->id], $without('fin'))), 'بلا مالية');
        $this->assertSame([], $this->told($this->asks([$this->co->id], $without('banks'))), 'رصيدُ بنكٍ لمن لا يرى البنوك');
        $this->assertSame([], $this->told($this->asks([$this->company('شركة باء')->id], $full)), 'شركةٌ أخرى');

        $masked = $this->asks([$this->co->id], $full);
        $masked->role->forceFill(['field_rules' => ['banks' => ['balance' => 'hide']]])->save();
        $this->assertSame([], $this->told($masked->fresh()), 'الرصيدُ محجوب');
    }

    public function test_وتُغلق_حين_يُغلق_تنبيهُها_وتبقى_والمصدرُ_متأخر(): void
    {
        $this->round();
        $this->booksOn(throughUtc: '2026-06-13 09:00:00');
        $this->round();
        $this->assertSame('open', AiFinding::query()->where('detector', BooksFindings::KEY)->sole()->status, 'المجهولُ لا يُشفي');

        $this->booksOn(throughUtc: '2026-06-15 06:00:00');
        $this->entry('2026-06-10', [[10, '9000', '0'], [30, '0', '9000']]);
        $this->round();
        $this->assertSame('resolved', AiFinding::query()->where('detector', BooksFindings::KEY)->sole()->status);

        CompanyFeatures::set($this->owner, BooksWatch::FEATURE, $this->co->id, false, 'إطفاء');
        $this->round();
        $this->assertSame(0, AiFinding::query()->where('detector', BooksFindings::KEY)->where('status', 'open')->count());
    }

    public function test_ومن_يراها_تنبيهاً_لا_تُعرض_له_مرّتين(): void
    {
        $this->round();
        $this->actingAs($this->owner);
        $titles = array_filter(array_column(hub_recommendations(true), 'title'), fn ($t) => str_contains((string) $t, 'رصيدُ نقدٍ سالبٌ'));
        $this->assertLessThanOrEqual(1, count($titles));

        $u = $this->asks([$this->co->id], $this->booksMatrix(cash: true));
        $seen = function (User $u): int {
            $this->actingAs($u);

            return count(array_filter(array_column(\App\Support\Insights\ActionCenter::feed(true)['signals'], 'title'), fn ($t) => str_contains((string) $t, 'رصيدُ نقدٍ سالبٌ')));
        };
        $this->assertSame(0, $seen($u), 'يقرأ المالية ولا يعدّلها: يسأل عنها، ولا يرفضها عن غيره');
        $m = $u->role->matrix;
        $m['fin']['e'] = 1;
        $u->role->forceFill(['matrix' => $m])->save();
        $this->assertSame(1, $seen($u->fresh()));
        $this->actingAs($this->owner);
        $this->assertNotSame([], AuditorSignals::visibleTo($this->owner, null, true));
    }
}
