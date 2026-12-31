<?php

namespace Tests\Feature\Strategy;

use App\Models\KpiDef;
use App\Models\Strategy\Improvement;
use App\Models\Strategy\ImprovementValue;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\WorthBook;
use App\Support\Insights\Strategy\Worth\WorthDesk;
use App\Support\Insights\Strategy\Worth\WorthWatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** شركةٌ تبيع بعشرة دنانيرَ كلَّ يوم وتقيس أثرَ مهمةٍ على مبيعاتها. واليومُ الثاني من يوليو 2026 */
trait WorthFixture
{
    use MarketFixture;

    protected const SALES = 'figure:sales.confirmed';

    /** يعلّق التحسينات ويعمل فيها */
    protected User $keeper;

    /** يحمل رايةَ الاعتماد ولم يعمل في شيء */
    protected User $judge;

    protected Task $task;

    protected function bootWorth(): void
    {
        $this->bootStrategy();
        $this->feature(SectionAccess::VALUE);
        $this->keeper = $this->reader([$this->co->id], self::worthMatrix());
        $this->judge = $this->reader([$this->co->id], self::worthMatrix(), ['flags' => ['approve' => 1]]);
        $this->task = Task::create(['title' => 'إعادة كتابة صفحة الدفع', 'company_id' => $this->co->id, 'status' => 'جديدة']);
        $this->sells('2026-06-01', '2026-07-01', '10');
    }

    /** @return array<string, array<string, int>> */
    protected static function worthMatrix(): array
    {
        return array_fill_keys(['okrs', 'krs', 'tasks', 'changes', 'ideas', 'tickets', 'fin'], ['v' => 1, 'a' => 1, 'e' => 1]);
    }

    protected function sells(string $from, string $to, string $each): void
    {
        for ($d = Carbon::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) $this->order($d->toDateString(), [[1, $each]]);
    }

    /** @param array<string, mixed> $x */
    protected function improve(array $x = [], ?User $u = null): Improvement
    {
        return WorthDesk::open($u ?? $this->keeper, (string) $this->co->id, $x + ['name' => 'صفحةُ دفعٍ أقصر', 'module' => 'tasks', 'record' => $this->task->id, 'gauge' => self::SALES, 'days' => 30, 'expected' => '90', 'note' => 'تجربةُ مايو زادت ثلاثة دنانيرَ في اليوم']);
    }

    protected function does(string $day, ?Task $t = null, ?User $u = null): void
    {
        $this->travelTo($day . ' 12:00');
        $this->actingAs($u ?? $this->keeper);
        ($t ?? $this->task)->refresh()->update(['status' => 'مكتملة', 'completed_at' => now()]);
    }

    /** نُفِّذ في العاشر من يوليو، وبِيع بعده بـ`$each` كلَّ يوم، وفحص المجدولُ بعد أيامه */
    protected function measured(string $each = '12', array $x = []): Improvement
    {
        $i = $this->improve($x);
        $this->does('2026-07-10');
        $this->sells('2026-07-11', '2026-08-09', $each);
        $this->travelTo('2026-08-10 09:00');
        WorthWatch::check($i->id);

        return $i->refresh();
    }

    /** @param array<string, mixed> $x */
    protected function attests(Improvement $i, ?User $u = null, array $x = []): ImprovementValue
    {
        $s = Stage::of($i);

        return WorthDesk::attest($u ?? $this->judge, $i, $x + ['amount' => (string) $s->measured?->amount, 'beside' => 'لا نعرف شيئاً غيرَه'], WorthBook::sum($i, $s));
    }

    /** مؤشرُ التذاكر المفتوحة: نقصانُه تحسّن */
    protected function kpi(array $x = []): KpiDef
    {
        return KpiDef::create($x + ['name' => 'تذاكرُ لم تُحلّ', 'unit' => 'تذكرة', 'good' => 'down', 'sort' => 1, 'active' => true, 'formula' => ['a' => ['agg' => 'count', 'module' => 'tickets', 'col' => '', 'st' => 'جديدة'], 'combine' => 'none']]);
    }

    protected function tickets(int $n): void
    {
        for ($i = 0; $i < $n; $i++) Ticket::create(['subject' => "تذكرة {$i}", 'company_id' => $this->co->id, 'status' => 'جديدة']);
    }

    /** @return list<string> مفاتيحُ التنبيهات القائمة بلا معرّفها */
    protected function alerts(): array
    {
        return DB::table('alert_instances')->where('dedup_key', 'like', 'value:im:%')->where('status', '!=', 'resolved')->orderBy('id')->pluck('dedup_key')->map(fn ($k) => explode(':', $k)[2])->all();
    }

    /** @param callable(): mixed $do */
    protected function whyNot(callable $do): string
    {
        try {
            $do();
        } catch (\Illuminate\Validation\ValidationException $e) {
            return (string) collect($e->errors())->flatten()->first();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return (string) $e->getStatusCode();
        }

        return 'قُبل';
    }
}
