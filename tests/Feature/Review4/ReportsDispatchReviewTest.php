<?php

namespace Tests\Feature\Review4;

use App\Models\HubNotification;
use App\Models\ReportDelivery;
use App\Models\ReportSchedule;
use App\Models\SavedView;
use App\Models\User;
use App\Support\Reports\ReportRun;
use App\Support\Reports\SavedReports;
use App\Support\Reports\Schedule\ReportDispatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Reports\ReportsCase;

/** مراجعةٌ مستقلّة: ما يصل، ولمن، وماذا يُقال حين لا يصل */
class ReportsDispatchReviewTest extends ReportsCase
{
    private function saved(User $u, string $key = 'profit', array $f = ['period' => 'last_month', 'compare' => 'previous'], string $name = 'ربحُ الشهر'): SavedView
    {
        $this->actingAs($u);

        return SavedReports::save($u, ReportRun::open($u, $key, $f + ['company' => $this->co->id]), $name);
    }

    /** @param list<User> $people */
    private function daily(User $u, SavedView $v, array $people, int $hour = 11): ReportSchedule
    {
        return SavedReports::schedule($u, $v, ['frequency' => 'daily', 'day' => null, 'hour' => $hour, 'people' => array_map(fn (User $p) => (string) $p->id, $people)]);
    }

    /** @return list<string> */
    private function bell(User $u): array
    {
        return HubNotification::query()->where('user_id', $u->id)->where('kind', ReportDispatch::KIND)->orderBy('created_at')->orderBy('id')->pluck('text')->all();
    }

    private function mate(string $name): User
    {
        $m = $this->manager();
        $m->update(['name' => $name]);

        return $m;
    }

    /** «يُقال لصاحبها مرّةً حين يتغيّر الحال»: وإن تعذّر الإرسالُ لغيره في التشغيل نفسِه */
    public function test_the_owner_is_told_who_was_lost_even_when_another_send_failed_first(): void
    {
        $this->story();
        $u = $this->manager();
        [$lost, $slow] = [$this->mate('سالم'), $this->mate('هدى')];
        $this->daily($u, $this->saved($u), [$lost, $slow]);
        $lost->update(['companies' => [$this->company('شركة أخرى')->id]]);
        $fail = true;
        HubNotification::creating(function (HubNotification $n) use (&$fail, $slow) {
            if ($fail && $n->user_id === $slow->id) throw new \RuntimeException('انقطعت القاعدة');
        });

        $this->travelTo('2026-06-15 11:00:05');
        ReportDispatch::run();
        $fail = false;
        $this->travelTo('2026-06-15 11:01:05');
        ReportDispatch::run();
        $this->assertCount(1, $this->bell($slow), 'وصل في المحاولة الثانية');
        foreach (['2026-06-16 11:00:05', '2026-06-17 11:00:05'] as $at) {
            $this->travelTo($at);
            ReportDispatch::run();
        }

        $told = array_filter($this->bell($u), fn (string $t) => str_contains($t, 'سالم'));
        $this->assertCount(1, $told, 'سالم لا يصله شيءٌ منذ ثلاثة أيّام، وصاحبُ الجدولة لم يُخبَر قطّ');
    }

    /** تعذّر الإرسالُ ثلاثاً فأُغلق الدور: يُقال ذلك في مكانٍ ما */
    public function test_a_send_that_failed_three_times_is_said(): void
    {
        $this->story();
        $u = $this->manager();
        $mate = $this->mate('هدى');
        $s = $this->daily($u, $this->saved($u), [$mate]);
        HubNotification::creating(function (HubNotification $n) use ($mate) {
            if ($n->user_id === $mate->id) throw new \RuntimeException('انقطعت القاعدة');
        });
        foreach (['11:00:05', '11:01:05', '11:02:05', '11:03:05'] as $at) {
            $this->travelTo("2026-06-15 {$at}");
            ReportDispatch::run();
        }
        $this->assertSame(['2026-06-15', ReportDispatch::FAILED, true], [$s->fresh()->last_slot, $s->fresh()->last_status, $s->fresh()->active], 'أُغلق الدورُ ولم يصل');
        $this->assertSame([], $this->bell($mate));

        $html = (string) $this->actingAs($u)->get(route('reportcenter.index'))->assertOk()->getContent();
        $this->assertTrue(str_contains($html, ReportDispatch::SAYS[ReportDispatch::FAILED]) || $this->bell($u) !== [], 'لا الصفحةُ تقول «تعذّر الإرسال» ولا وصل صاحبَها شيء: الظاهرُ أن كلَّ شيءٍ يسير');
    }

    /** أوقفه صاحبُه والتشغيلُ جارٍ: لا يُرسل */
    public function test_a_schedule_stopped_while_the_run_is_on_is_not_sent(): void
    {
        $this->story();
        $u = $this->manager();
        $views = [$this->saved($u, name: 'الأوّل'), $this->saved($u, name: 'الثاني')];
        $plans = array_map(fn (SavedView $v) => $this->daily($u, $v, [$u]), $views);
        usort($plans, fn (ReportSchedule $a, ReportSchedule $b) => strcmp((string) $a->id, (string) $b->id));   // ترتيبُ المُرسِل
        $last = $plans[1]->report;
        $done = false;
        HubNotification::created(function () use (&$done, $last) {
            if (! $done) SavedReports::stop($last);
            $done = true;
        });
        $this->travelTo('2026-06-15 11:00:05');
        ReportDispatch::run();
        $this->assertFalse($plans[1]->fresh()->active);
        $this->assertCount(1, $this->bell($u), 'أُوقف «' . $last->name . '» قبل أن يحين إرسالُه في التشغيل نفسِه، فأُرسل');
    }

    /** أُخرج المستلمُ الثاني والإرسالُ عند الأوّل: لا يصله */
    public function test_a_recipient_removed_while_the_run_is_on_gets_nothing(): void
    {
        $this->story();
        $u = $this->manager();
        $people = [$this->mate('هدى'), $this->mate('سالم')];
        $s = $this->daily($u, $this->saved($u), $people);
        $order = $s->people()->orderBy('created_at')->orderBy('id')->pluck('user_id')->all();
        $done = false;
        HubNotification::created(function () use (&$done, $s, $order) {
            if (! $done) $s->people()->where('user_id', $order[1])->delete();
            $done = true;
        });
        $this->travelTo('2026-06-15 11:00:05');
        ReportDispatch::run();
        $this->assertSame(1, $s->people()->count());
        $this->assertSame([], $this->bell(User::findOrFail($order[1])), 'أُخرج من القائمة قبل دوره، فوصله التقرير');
    }

    /** أمرٌ بالدولار بلا سعر: المصدرُ كاملٌ والناقصُ سعرُ الصرف */
    public function test_the_reason_said_is_the_reason_there_is(): void
    {
        $this->order('2026-05-04', [[null, '100']], ['currency_code' => 'USD']);
        $u = $this->manager();
        $this->daily($u, $this->saved($u, 'sales_confirmed', ['period' => 'last_month', 'compare' => 'previous', 'by' => 'product'], 'مبيعات مايو'), [$u]);
        $a = ReportRun::open($u, 'sales_confirmed', ['company' => $this->co->id, 'period' => 'last_month'])->answer();
        $this->assertSame('missing_exchange_rate', $a['state'], (string) $a['reason']);
        $this->travelTo('2026-06-15 11:00:05');
        ReportDispatch::run();
        $this->assertStringNotContainsString('مصدرُه لم يصل كاملاً', $this->bell($u)[0], 'المصدرُ مستوردٌ حتى 2026-12-31. السببُ: ' . $a['reason']);
    }

    /** يقرأ المخزونَ ولا يقرأ المشتريات، وكلُّ ما يقرؤه وصل كاملاً: لا يُقال له كلَّ يومٍ إن المصدرَ لم يصل */
    public function test_stock_for_someone_without_purchases_is_not_called_an_unfinished_source(): void
    {
        $this->supplied();
        $this->item(3, 'حامل');
        $this->stock(3, '14');
        $u = $this->manager();
        $this->assertFalse(hub_can($u, 'purchases', 'v'));
        $this->daily($u, $this->saved($u, 'stock', ['state' => 'all'], 'المخزون'), [$u]);
        foreach (['2026-06-15', '2026-06-16', '2026-06-17'] as $day) {
            $this->travelTo("{$day} 11:00:05");
            ReportDispatch::run();
        }
        $this->assertSame([], array_values(array_filter($this->bell($u), fn (string $t) => str_contains($t, 'مصدرُه لم يصل كاملاً'))), 'المخزونُ والمبيعاتُ مستوردان حتى 2026-12-31، والناقصُ حقُّه في المشتريات');
    }

    /** «كلَّ يومٍ 00:00» مع استيرادٍ كلَّ ربع ساعة: يصله «جاهز» حين يكتمل المصدرُ بعد دقائق */
    public function test_a_report_due_at_midnight_is_sent_once_its_source_arrives(): void
    {
        $this->story();
        $u = $this->manager();
        $this->daily($u, $this->saved($u, 'profit', ['period' => 'month', 'compare' => 'previous'], 'الشهرُ حتى أمس'), [$u], 0);
        foreach (['2026-06-16', '2026-06-17', '2026-06-18'] as $day) {
            $eve = \Carbon\CarbonImmutable::parse($day)->subDay()->toDateString();
            $this->booksOn(throughUtc: "{$eve} 20:45:00");     // 23:45 بتوقيت الكويت
            $this->travelTo("{$day} 00:00:05");
            ReportDispatch::run();
            $this->booksOn(throughUtc: "{$eve} 21:15:00");     // اكتمل يومُ أمس عند 00:15
            $this->travelTo("{$day} 00:16:05");
            ReportDispatch::run();
            $this->travelTo("{$day} 09:00:05");
            ReportDispatch::run();
        }
        $this->assertNotSame([], array_values(array_filter($this->bell($u), fn (string $t) => str_contains($t, 'جاهز'))), 'ثلاثةُ أيّامٍ كلُّها «لم يكتمل»، والمصدرُ اكتمل بعد ربع ساعةٍ كلَّ يوم: ' . implode(' | ', $this->bell($u)));
    }

    /** يوميٌّ في 23:00 وتوقّف الخادمُ حتى 00:20: الأصلُ يعوّضه حتى السادسة صباحاً */
    public function test_a_daily_turn_missed_over_midnight_is_made_up(): void
    {
        $this->story();
        $u = $this->manager();
        $this->daily($u, $this->saved($u), [$u], 23);
        $this->travelTo('2026-06-15 22:59:05');
        ReportDispatch::run();
        $this->booksOn();
        $this->travelTo('2026-06-16 00:20:05');
        ReportDispatch::run();
        $this->assertCount(1, $this->bell($u), 'دورُ 15 يونيو 23:00 سقط بلا أثر: لا وصل ولا قيل إنه فات');
    }

    /** صفحةُ التقارير تقرأ حالَ كلِّ مستلمٍ، لا كلَّ ما أُرسل إليه منذ سنة */
    public function test_the_page_does_not_load_every_delivery_ever_made(): void
    {
        $this->story();
        $u = $this->manager();
        $s = $this->daily($u, $this->saved($u), [$u]);
        $rows = [];
        for ($i = 1; $i <= 300; $i++) $rows[] = ['id' => (string) Str::uuid(), 'schedule_id' => $s->id, 'slot' => now()->subDays($i)->toDateString(), 'user_id' => $u->id, 'status' => 'sent', 'created_at' => now()->subDays($i), 'updated_at' => now()->subDays($i)];
        DB::table('report_deliveries')->insert($rows);
        $read = 0;
        ReportDelivery::retrieved(function () use (&$read) {
            $read++;
        });
        $this->actingAs($u)->get(route('reportcenter.index'))->assertOk();
        $this->assertLessThanOrEqual(20, $read, "مستلمٌ واحدٌ وجدولةٌ واحدة: قُرئ {$read} صفّاً");
    }

    /** نموذجُ المستلمين لا يسأل القاعدةَ مرّةً لكلِّ حساب */
    public function test_the_list_of_recipients_does_not_ask_once_per_account(): void
    {
        $this->story();
        $u = $this->manager();
        $v = $this->saved($u);
        $count = function () use ($u, $v): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($u)->get(route('reportcenter.index', ['plan' => $v->id]))->assertOk();

            return count(DB::getQueryLog());
        };
        $count();
        $before = $count();
        for ($i = 0; $i < 30; $i++) $this->reader([$this->co->id], self::booksMatrix(true, true));
        // تصحيحُ القياس لا التوقّع: إنشاءُ أيِّ حسابٍ يُفرغ مخابئَ الغلاف (العدّاداتُ والتقويم)، فيزيد أوّلُ فتحٍ بعده 29 استعلاماً
        // سواءٌ كان الجديدُ حساباً أو ستّين. فيُفتح مرّةً قبل العدّ كما في `$before`، ويبقى ما يتبع عددَ الحسابات: كان 30 وصار صفراً
        $count();
        $after = $count();
        $this->assertLessThan(10, $after - $before, "30 حساباً جديداً زادت {$before} استعلاماً إلى {$after}");
    }
}
