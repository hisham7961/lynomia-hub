<?php

namespace Tests\Feature\Reports;

use App\Models\HubNotification;
use App\Models\ReportDelivery;
use App\Models\ReportSchedule;
use App\Models\SavedView;
use App\Models\User;
use App\Support\Reports\SavedReports;
use App\Support\Reports\Schedule\Recurrence;
use App\Support\Reports\Schedule\ReportDispatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/** المحفوظُ والمجدول: يصل مرّةً، بحقِّ مستلمه يومَ يُرسل ويومَ يُفتح، وبلا رقمٍ في الإشعار */
class ReportScheduleTest extends ReportsCase
{
    /** @return array{0: User, 1: SavedView} */
    private function saved(string $key = 'profit', array $f = ['period' => 'last_month', 'compare' => 'previous'], string $name = 'ربحُ الشهر'): array
    {
        $u = $this->manager();
        $this->actingAs($u)->post(route('reportcenter.save', $key), $f + ['company' => $this->co->id, 'name' => $name])->assertRedirect()->assertSessionHasNoErrors();

        return [$u, SavedView::query()->where('user_id', $u->id)->where('module', 'report')->sole()];
    }

    private function plan(User $u, SavedView $v, array $people, array $x = []): ReportSchedule
    {
        $this->actingAs($u)->put(route('reportcenter.schedule', $v->id), $x + ['frequency' => 'monthly', 'monthday' => 3, 'hour' => 9, 'people' => array_map(fn (User $p) => (string) $p->id, $people)])->assertRedirect()->assertSessionHasNoErrors();

        return ReportSchedule::query()->where('saved_view_id', $v->id)->sole();
    }

    private function bell(User $u): array
    {
        return HubNotification::query()->where('user_id', $u->id)->where('kind', ReportDispatch::KIND)->orderBy('created_at')->orderBy('id')->get(['text', 'link'])->toArray();
    }

    public function test_a_relative_period_is_worked_out_on_the_day_it_is_sent_and_running_twice_sends_once(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $this->assertStringContainsString('period=last_month', $v->query);
        $this->assertStringNotContainsString('2026-05', $v->query, 'حُفظت الفترةُ أرقاماً');
        $mate = $this->manager();
        $this->plan($u, $v, [$u, $mate]);

        $this->artisan('hub:reports')->assertSuccessful();
        $this->assertSame([], $this->bell($u), 'أُرسل قبل موعده');

        $this->travelTo('2026-07-03 09:00:20');
        $this->synced($this->src);
        $this->booksOn();
        foreach (range(1, 3) as $_) $this->artisan('hub:reports')->assertSuccessful();
        foreach ([$u, $mate] as $who) {
            $got = $this->bell($who);
            $this->assertCount(1, $got);
            $this->assertStringContainsString('من 2026-06-01 إلى 2026-06-30', $got[0]['text']);
            $this->assertDoesNotMatchRegularExpression('/\d\.\d/', $got[0]['text'], 'رقمٌ من التقرير في الإشعار');
            $this->actingAs($who)->get($got[0]['link'])->assertOk()->assertSee('2026-06-30');
        }
        $this->assertSame(2, ReportDelivery::count());

        // والشهرُ التالي دورٌ جديدٌ بفترته
        $this->travelTo('2026-08-03 11:00:00');
        $this->artisan('hub:reports')->assertSuccessful();
        $this->assertStringContainsString('2026-07-31', $this->bell($mate)[1]['text']);
    }

    /** خادمان في اللحظة نفسها: الثاني يجد صفَّ الدور مأخوذاً وإن لم يرَ `last_slot` */
    public function test_two_schedulers_at_once_send_once(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $s = $this->plan($u, $v, [$u], ['frequency' => 'daily', 'hour' => 11]);
        $this->travelTo('2026-06-15 11:00:05');
        ReportDispatch::run();
        DB::table('report_schedules')->where('id', $s->id)->update(['last_slot' => null]);
        $this->assertSame(0, ReportDispatch::run()['sent']);
        $this->assertCount(1, $this->bell($u));
    }

    public function test_a_recipient_who_lost_the_right_gets_nothing_and_the_owner_is_told_once(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $mate = $this->manager();
        $mate->update(['name' => 'سالم']);
        $this->plan($u, $v, [$u, $mate], ['frequency' => 'daily', 'hour' => 11]);
        $mate->update(['companies' => [$this->company('شركة أخرى')->id]]);

        foreach (['2026-06-15', '2026-06-16'] as $day) {
            $this->travelTo("{$day} 11:00:05");
            $this->artisan('hub:reports')->assertSuccessful();
        }
        $this->assertSame([], $this->bell($mate));
        $told = array_values(array_filter($this->bell($u), fn ($n) => str_contains($n['text'], 'سالم')));
        $this->assertCount(1, $told, 'قيل له مرّةً لا كلَّ يوم');
        $this->assertStringNotContainsString('شركة', $told[0]['text'], 'كُشف لصاحبها سببُ فقد زميله حقَّه');
        $this->actingAs($u)->get(route('reportcenter.index'))->assertSee('لا يفتح هذا التقرير');
    }

    public function test_an_old_link_does_not_open_after_the_right_is_withdrawn(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $mate = $this->manager();
        $this->plan($u, $v, [$mate], ['frequency' => 'daily', 'hour' => 11]);
        $this->travelTo('2026-06-15 11:00:05');
        $this->artisan('hub:reports');
        $link = $this->bell($mate)[0]['link'];
        $this->actingAs($mate)->get($link)->assertOk();
        $mate->update(['companies' => [$this->company('شركة أخرى')->id]]);
        $this->actingAs($mate->fresh())->get($link)->assertNotFound();
        // ونصُّ الإشعار القديم يحمل اسمَ التقرير، فيُطوى مع رابطه
        $this->actingAs($mate->fresh())->get(route('notifications.index'))->assertOk()->assertDontSee('ربحُ الشهر')->assertDontSee('قائمة الدخل');
    }

    public function test_an_owner_who_lost_the_right_stops_the_schedule(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $mate = $this->manager();
        $s = $this->plan($u, $v, [$mate], ['frequency' => 'daily', 'hour' => 11]);
        $u->role->update(['matrix' => ['tasks' => ['v' => 1]]]);
        $this->travelTo('2026-06-15 11:00:05');
        $this->artisan('hub:reports');
        $this->artisan('hub:reports');
        $this->assertFalse($s->fresh()->active);
        $this->assertSame([], $this->bell($mate));
        $this->assertCount(1, $this->bell($u));
        $this->actingAs($u->fresh())->get(route('reportcenter.index'))->assertOk()->assertSee('لم يعد يفتح لحسابك')->assertDontSee('قائمة الدخل');
    }

    public function test_a_source_that_has_not_arrived_is_said_instead_of_a_figure(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $this->plan($u, $v, [$u]);
        $this->travelTo('2026-07-03 09:00:20');   // الدفترُ مستوردٌ حتى ١٥ يونيو
        $this->artisan('hub:reports')->assertSuccessful();
        $this->assertStringContainsString('لم يكتمل', $this->bell($u)[0]['text']);
        $this->assertSame('incomplete', ReportDelivery::query()->sole()->status);
    }

    /** المصدرُ عند 23:45 والموعدُ منتصفَ الليل: ينتظر ولا يُقال «لم يكتمل»، والصفحةُ تقول ما ينتظره، ثم لا يُنتظر بعد ثلاث ساعات */
    public function test_a_source_that_is_arriving_is_waited_for_and_not_for_ever(): void
    {
        $this->world();
        [$u, $v] = $this->saved('profit', ['period' => 'month', 'compare' => 'previous'], 'الشهرُ حتى أمس');
        $s = $this->plan($u, $v, [$u], ['frequency' => 'daily', 'hour' => 0]);
        $this->booksOn(throughUtc: '2026-06-15 20:45:00');
        foreach (['00:00:05', '00:01:05', '02:59:05'] as $at) {
            $this->travelTo("2026-06-16 {$at}");
            $this->assertSame(['sent' => 0, 'incomplete' => 0, 'withheld' => 0, 'failed' => 0, 'stopped' => 0], ReportDispatch::run());
        }
        $this->assertSame([[], ReportDispatch::WAITING, null], [$this->bell($u), $s->fresh()->last_status, $s->fresh()->last_slot]);
        $this->actingAs($u)->get(route('reportcenter.index'))->assertSee(ReportDispatch::SAYS[ReportDispatch::WAITING]);

        $this->travelTo('2026-06-16 03:00:05');
        $this->assertSame(1, ReportDispatch::run()['incomplete']);
        $this->assertStringContainsString('مصدرُه لم يصل كاملاً', $this->bell($u)[0]['text']);
        $this->assertSame('2026-06-16', $s->fresh()->last_slot);

        // ومصدرٌ توقّف منذ يومٍ لا ينتظره: يُقال في موعده
        $this->travelTo('2026-06-17 00:00:05');
        $this->assertSame(1, ReportDispatch::run()['incomplete']);
        $this->assertCount(2, $this->bell($u));
    }

    /** ثلاثُ محاولاتٍ لا أقلَّ ولا أكثر، ويُقال لصاحبها من لم يصله، وما وصل غيرَه لا يتكرّر */
    public function test_a_send_that_keeps_failing_is_told_to_the_owner_by_name(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        [$ok, $bad] = [$this->manager(), $this->manager()];
        $bad->update(['name' => 'هدى']);
        $s = $this->plan($u, $v, [$ok, $bad], ['frequency' => 'daily', 'hour' => 11]);
        $down = true;
        HubNotification::creating(function (HubNotification $n) use ($bad, &$down) {
            if ($down && $n->user_id === $bad->id) throw new \RuntimeException('انقطعت القاعدة');
        });
        foreach (['2026-06-15 11:00:05', '2026-06-15 11:01:05'] as $at) {
            $this->travelTo($at);
            $this->assertSame(1, ReportDispatch::run()['failed']);
            $this->assertNull($s->fresh()->last_slot, 'أُغلق الدورُ قبل المحاولة الثالثة');
        }
        $this->actingAs($u)->get(route('reportcenter.index'))->assertSee(ReportDispatch::SAYS[ReportDispatch::FAILED]);
        foreach (['2026-06-15 11:02:05', '2026-06-15 11:03:05', '2026-06-16 11:00:05', '2026-06-16 11:01:05', '2026-06-16 11:02:05'] as $at) {
            $this->travelTo($at);
            ReportDispatch::run();
        }
        $this->assertCount(2, $this->bell($ok), 'مرّةً في كلِّ يوم');
        $told = array_column($this->bell($u), 'text');
        $this->assertCount(1, $told, 'قيل له مرّةً لا كلَّ يوم');
        $this->assertStringContainsString('هدى', $told[0]);

        $down = false;
        $this->travelTo('2026-06-17 11:00:05');
        ReportDispatch::run();
        $this->assertCount(1, $this->bell($bad));
        $this->assertSame(['sent', 'sent'], $s->people()->orderBy('created_at')->orderBy('id')->pluck('last_status')->all());
    }

    /** تعذّر على واحدٍ وغيرُه ينتظر المصدر: ثلاثُ محاولاتٍ لا واحدةٌ كلَّ دقيقةٍ ثلاثَ ساعات، ولمن انتظر محاولاتُه كاملةً بعدها */
    public function test_a_failure_is_not_retried_all_the_time_another_waits(): void
    {
        $this->world();
        [$u, $v] = $this->saved('profit', ['period' => 'month', 'compare' => 'previous'], 'الشهرُ حتى أمس');
        [$bad, $late] = [$this->manager(), $this->manager()];
        $bad->update(['name' => 'هدى']);
        $s = $this->plan($u, $v, [$late, $bad], ['frequency' => 'daily', 'hour' => 0]);
        $this->booksOn(throughUtc: '2026-06-15 20:45:00');
        $down = $bad->id;
        DB::listen(function (QueryExecuted $q) use (&$down) {
            if (preg_match('/^select \* from .users. where /', $q->sql) && in_array($down, $q->bindings, true)) throw new \RuntimeException('انقطعت القاعدة');
        });
        $failed = [];
        foreach (['00:00:05', '00:01:05', '00:02:05', '00:03:05', '01:00:05'] as $at) {
            $this->travelTo("2026-06-16 {$at}");
            $failed[] = ReportDispatch::run()['failed'];
        }
        $this->assertSame([[1, 1, 1, 0, 0], ReportDispatch::WAITING, null], [$failed, $s->fresh()->last_status, $s->fresh()->last_slot]);
        $down = $late->id;
        $this->travelTo('2026-06-16 03:00:05');
        $this->assertSame([1, null], [ReportDispatch::run()['failed'], $s->fresh()->last_slot]);
        $down = null;
        $this->travelTo('2026-06-16 03:01:05');
        ReportDispatch::run();
        $this->assertSame([[], 1, ReportDispatch::FAILED, '2026-06-16'], [$this->bell($bad), count($this->bell($late)), $s->fresh()->last_status, $s->fresh()->last_slot]);
        $this->assertCount(1, array_filter(array_column($this->bell($u), 'text'), fn (string $t) => str_contains($t, 'تعذّر إرسالُه إلى هدى')));
    }

    /** ما قيل لصاحب الجدولة يحمل اسمَ التقرير: يُطوى بعد سحبه، وبعد حذف المحفوظ كذلك */
    public function test_what_the_owner_was_told_is_folded_with_his_right(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $mate = $this->manager();
        $mate->update(['name' => 'سالم']);
        $this->plan($u, $v, [$mate], ['frequency' => 'daily', 'hour' => 11]);
        $mate->update(['companies' => [$this->company('شركة أخرى')->id]]);
        $this->travelTo('2026-06-15 11:00:05');
        ReportDispatch::run();
        $page = fn () => $this->actingAs($u->fresh())->get(route('notifications.index'))->assertOk();
        $page()->assertSee('ربحُ الشهر');
        $this->actingAs($u)->delete(route('reportcenter.saved.destroy', $v->id))->assertRedirect();
        $page()->assertSee('ربحُ الشهر');
        $u->update(['companies' => [$this->company('ثالثة')->id]]);
        $page()->assertDontSee('ربحُ الشهر');
    }

    /** صفحةُ الإشعارات تسأل عن الحقّ مرّةً لا مرّةً لكلِّ إشعار تقرير */
    public function test_fifty_report_notifications_ask_once_about_the_right(): void
    {
        $this->world();
        $u = $this->manager();
        $ask = function () use ($u): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($u)->get(route('notifications.index'))->assertOk();

            return count(DB::getQueryLog());
        };
        $tell = function (int $n) use ($u) {
            foreach (range(1, $n) as $i) HubNotification::create(['user_id' => $u->id, 'kind' => ReportDispatch::KIND, 'text' => "تقريرٌ {$i} جاهز", 'read' => false, 'created_at' => now()->subMinutes($i),
                'link' => route('reportcenter.show', ['key' => ['profit', 'receivable', 'sales_confirmed'][$i % 3], 'company' => $this->co->id, 'period' => 'last_month'], false)]);
        };
        $tell(3);
        $ask();
        $few = $ask();
        $tell(47);
        $ask();
        $many = $ask();
        $this->assertLessThanOrEqual($few + 3, $many, "ثلاثةُ إشعاراتٍ {$few} استعلاماً، وخمسون {$many}");
    }

    /** القيدُ بوحدة التقرير وشركته في كلِّ حال، وحذفُ محفوظٍ مجدولٍ يُسجّل إيقافَه */
    public function test_the_log_of_a_schedule_carries_its_module_and_company(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $this->plan($u, $v, [$u]);
        $this->actingAs($u)->delete(route('reportcenter.saved.destroy', $v->id))->assertRedirect();
        $module = \App\Support\Reports\ReportCatalogue::definition('profit')->module;
        foreach ([SavedReports::AUDIT_ON, SavedReports::AUDIT_OFF] as $action) {
            $row = \App\Models\AuditEntry::query()->where('action', $action)->sole();
            $this->assertSame([$module, $this->co->id, null], [$row->module, $row->company_id, $row->record_id], $action);
        }
        $this->actingAs($u)->delete(route('reportcenter.schedule.stop', $v->id))->assertNotFound();
    }

    public function test_only_people_who_open_the_report_are_offered_and_accepted(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $out = $this->reader([$this->company('شركة أخرى')->id], self::booksMatrix(true, true));
        $role = $this->reader([$this->co->id], ['tasks' => ['v' => 1]]);
        $gone = $this->manager();
        $gone->update(['status' => 'موقوف']);
        $def = \App\Support\Reports\ReportCatalogue::find($u, 'profit');
        $may = array_keys(SavedReports::eligible($def, $this->co->id));
        $this->assertContains((string) $u->id, $may);
        foreach ([$out, $role, $gone] as $x) {
            $this->assertNotContains((string) $x->id, $may);
            $this->actingAs($u)->put(route('reportcenter.schedule', $v->id), ['frequency' => 'daily', 'hour' => 9, 'people' => [(string) $x->id]])->assertSessionHasErrors('people');
        }
        $this->assertSame(0, ReportSchedule::count());
        // ومن يُعرض مستلماً يفتحه فعلاً، ومن لا يُعرض لا يفتحه
        foreach (User::with('role')->orderBy('id')->get() as $x) {
            $opens = $x->isActive() && \App\Support\Reports\ReportRun::open($x, 'profit', ['company' => $this->co->id]) !== null;
            $this->assertSame($opens, in_array((string) $x->id, $may, true), (string) $x->name);
        }
    }

    public function test_a_saved_report_belongs_to_its_owner(): void
    {
        $this->world();
        [$u, $v] = $this->saved();
        $mate = $this->manager();
        $this->plan($u, $v, [$mate]);
        foreach ([['put', 'reportcenter.schedule'], ['delete', 'reportcenter.schedule.stop'], ['delete', 'reportcenter.saved.destroy']] as [$m, $r]) {
            $this->actingAs($mate)->{$m}(route($r, $v->id), ['frequency' => 'daily', 'hour' => 9, 'people' => [(string) $mate->id]])->assertNotFound();
        }
        // المستلمُ يُخرج نفسَه، ولا يُخرج غيرَه
        $row = ReportSchedule::query()->sole()->people()->sole();
        $this->actingAs($u)->delete(route('reportcenter.received.leave', $row->id))->assertNotFound();
        $this->actingAs($mate)->get(route('reportcenter.index'))->assertSee('ربحُ الشهر');
        $this->actingAs($mate)->delete(route('reportcenter.received.leave', $row->id))->assertRedirect();
        $this->assertSame(0, ReportSchedule::query()->sole()->people()->count());

        $this->actingAs($u)->delete(route('reportcenter.saved.destroy', $v->id))->assertRedirect();
        $this->assertSame([0, 0], [SavedView::query()->where('module', 'report')->count(), ReportSchedule::count()]);
    }

    public function test_fixed_dates_are_not_scheduled(): void
    {
        $this->world();
        [$u, $v] = $this->saved('profit', ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']);
        $this->actingAs($u)->put(route('reportcenter.schedule', $v->id), ['frequency' => 'daily', 'hour' => 9, 'people' => [(string) $u->id]])->assertSessionHasErrors('frequency');
        $this->assertSame(0, ReportSchedule::count());
    }

    public function test_the_turn_and_its_name(): void
    {
        $s = fn (string $f, ?int $d, int $h, string $since = '2026-01-01') => new ReportSchedule(['frequency' => $f, 'day' => $d, 'hour' => $h, 'since' => $since]);
        $at = fn (string $t) => CarbonImmutable::parse($t);
        $slot = fn (ReportSchedule $x, string $t) => Recurrence::turn($x, $at($t))['slot'] ?? null;
        $this->assertSame([null, '2026-06-15'], [$slot($s('daily', null, 9), '2026-06-15 08:59'), $slot($s('daily', null, 9), '2026-06-15 23:00')]);
        // الأحد ١٤ يونيو من أسبوع ٢٤، ويُعوَّض الاثنين باسمه نفسِه، ولا يُعوَّض بعد خمسة أيّام
        $w = $s('weekly', 7, 9);
        $this->assertSame(['2026-W24', '2026-W24', null], [$slot($w, '2026-06-14 09:00'), $slot($w, '2026-06-15 10:00'), $slot($w, '2026-06-20 10:00')]);
        $m = $s('monthly', 28, 9);
        $this->assertSame(['2026-05', '2026-06'], [$slot($m, '2026-06-10 10:00'), $slot($m, '2026-06-28 09:00')], 'ما فات في مايو يُعوَّض في يونيو باسم مايو');
        $this->assertNull($slot($s('monthly', 3, 9, '2026-06-05 12:00'), '2026-06-06 10:00'), 'موعدٌ سبق إنشاءَ الجدولة لم يفُت');
        // اليوميُّ الذي فات عبر منتصف الليل يُعوَّض باسم يومه حتى السادسة، وموعدُ اليوم أولى به
        $d = $s('daily', null, 23);
        $this->assertSame(['2026-06-15', '2026-06-15', null], [$slot($d, '2026-06-16 00:20'), $slot($d, '2026-06-16 05:59'), $slot($d, '2026-06-16 06:00')]);
        $this->assertSame(['2026-06-15', '2026-06-16'], [$slot($s('daily', null, 3), '2026-06-16 02:59'), $slot($s('daily', null, 3), '2026-06-16 03:00')]);
        $this->assertNull($slot($s('daily', null, 23, '2026-06-15 23:30'), '2026-06-16 00:20'), 'جُدول بعد موعد أمس');
    }
}
