<?php

namespace Tests\Feature\Strategy;

use App\Models\Ticket;
use App\Support\Insights\Strategy\Flow\FlowBook;
use App\Support\Insights\Strategy\Flow\Stages;
use App\Support\Insights\Strategy\Flow\Stays;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** كم يبقى العملُ في كلِّ مرحلة: من سجلِّ التدقيق وحدَه، بحسابٍ يُعاد بالورقة والقلم (E-051) */
class FlowMeasureTest extends TestCase
{
    use FlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFlow();
    }

    public function test_المدةُ_من_سجل_التدقيق_مرحلةً_مرحلة(): void
    {
        $this->solved();
        $this->goes(['2026-06-20 09:00' => 'جديدة']);
        $this->goes(['2026-06-30 09:00' => 'قيد المعالجة']);

        $p = $this->flow();
        $new = self::at($p, 'جديدة');
        $work = self::at($p, 'قيد المعالجة');
        // 1 و2 و3 و4 و50 ساعة: الوسيطُ ثلاث، والمتوسطُ اثنتا عشرة لأن واحدةً تأخرت
        $this->assertSame([5, 3 * 3600, 12 * 3600, 1, 12 * 86400], [$new['count'], $new['median'], $new['mean'], $new['standing'], $new['oldest']]);
        $this->assertSame([5, 3 * 86400, 3 * 86400, 1, 2 * 86400], [$work['count'], $work['median'], $work['mean'], $work['standing'], $work['oldest']]);
        // 60 ساعةً من 420
        $this->assertSame([14, 86, null], [$new['share'], $work['share'], self::at($p, 'بانتظار العميل')['median']]);
        $this->assertSame([5, 75 * 3600], [$p['whole']['count'], $p['whole']['median']]);
        $this->assertSame([2, 5, 0, 0, []], [$p['standing'], $p['passed'], $p['back'], $p['late'], $p['unmeasured']]);
        $this->assertSame('أكثرُ الوقت يمرُّ في «قيد المعالجة»: 86٪ منه. نصفُ ما خرج منها بقي فيها 3 أيّام أو أكثر، من 5 سجلات.', $p['where']);
        $this->assertSame('يقف فيها الآن سجل واحد، منذ 12 يوماً.', $new['said']);
        $this->assertSame('لا شيءَ يقف فيها الآن. ننتظر فيها غيرَنا.', self::at($p, 'بانتظار العميل')['said']);
        $this->assertSame(['جديدة', 'قيد المعالجة'], array_column($p['oldest'], 'stage'), 'الأقدمُ أولاً');
    }

    public function test_كلُّ_عمليةٍ_بمراحلها_من_سجل_الوحدات(): void
    {
        $open = ['tickets' => ['جديدة', 'قيد المعالجة', 'بانتظار العميل'], 'requests' => ['جديد', 'قيد التقييم', 'بانتظار الاعتماد', 'معتمد', 'قيد التنفيذ'], 'purchases' => ['مسودة', 'بانتظار الاعتماد', 'معتمد', 'أُرسل للمورد'], 'approvals' => ['معلّق'], 'tasks' => ['جديدة', 'قيد التنفيذ', 'متوقفة']];
        $this->assertSame(array_keys($open), self::modules());
        foreach ($open as $module => $stages) {
            $path = [];
            foreach ([...$stages, Stages::ALL[$module]['done'][0]] as $k => $s) $path['2026-06-' . sprintf('%02d', 1 + $k * 2) . ' 09:00'] = $s;
            $this->goes($path, $module);
            $p = $this->flow($module);
            $this->assertSame($stages, array_column($p['stages'], 'name'), $module);
            foreach ($p['stages'] as $s) $this->assertSame([1, 0], [$s['count'], $s['standing']], "{$module}: {$s['name']}");
            $this->assertSame([1, 0, []], [$p['whole']['count'], $p['standing'], $p['unmeasured']], $module);
            // وكلُّ ما يُنهي العملَ من حالات الوحدة حقاً
            foreach (Stages::ALL[$module]['done'] as $s) $this->assertSame($s, Stages::of($module, $s), $module);
            foreach ([...Stages::ALL[$module]['others'], ...Stages::ALL[$module]['stamps']] as $s) $this->assertSame($s, Stages::of($module, $s), $module);
        }
    }

    public function test_قليلٌ_يُقال_عددُه_ولا_يُقال_وسيطُه(): void
    {
        for ($i = 1; $i <= 4; $i++) $this->goes(["2026-06-0{$i} 09:00" => 'جديدة', "2026-06-1{$i} 09:00" => 'تم الحل']);

        $p = $this->flow();
        $s = self::at($p, 'جديدة');
        $this->assertSame([4, null, null, 100], [$s['count'], $s['median'], $s['mean'], $s['share']]);
        $this->assertSame('أكثرُ الوقت يمرُّ في «جديدة»: 100٪ منه. ولم يخرج منها إلا 4 سجلات.', $p['where']);
        $this->assertSame([4, null], [$p['whole']['count'], $p['whole']['median']]);
        $this->goes(['2026-06-05 09:00' => 'معلّق', '2026-06-06 09:00' => 'معتمد'], 'approvals');
        $this->assertSame('لم يخرج من «معلّق» إلا سجل واحد، فلا يُقال كم يبقى فيها العملُ عادةً.', $this->flow('approvals')['where']);
        // وخامسةٌ تكفي
        $this->goes(['2026-06-05 09:00' => 'جديدة', '2026-06-15 09:00' => 'تم الحل']);
        $this->assertSame(10 * 86400, self::at($this->flow(), 'جديدة')['median']);
    }

    public function test_المدةُ_التي_قبلها_للمقارنة_ولا_تُجمع_إليها(): void
    {
        $this->solved('2026-02-10');   // قبل 90 يوماً، وفي التسعين التي قبلها
        $this->solved('2025-11-01');   // قبل المدتين

        $s = self::at($this->flow(), 'قيد المعالجة');
        $this->assertSame([0, null, 3 * 86400, 5], [$s['count'], $s['median'], $s['was'], $s['was_count']]);
        $this->assertSame([10, 0], [self::at($this->flow(days: 180), 'قيد المعالجة')['count'] + self::at($this->flow(days: 180), 'قيد المعالجة')['was_count'], self::at($this->flow(days: 30), 'قيد المعالجة')['was_count']]);
        $this->solved();
        $s = self::at($this->flow(), 'قيد المعالجة');
        $this->assertSame([5, 3 * 86400, 3 * 86400, 5], [$s['count'], $s['median'], $s['was'], $s['was_count']]);
    }

    public function test_ما_عاد_إلى_مرحلةٍ_يُعدّ_وتُحسب_مدتاه(): void
    {
        $this->goes(['2026-06-01 09:00' => 'قيد المعالجة', '2026-06-02 09:00' => 'بانتظار العميل', '2026-06-05 09:00' => 'قيد المعالجة', '2026-06-06 09:00' => 'تم الحل', '2026-06-10 09:00' => 'قيد المعالجة']);

        $p = $this->flow();
        $s = self::at($p, 'قيد المعالجة');
        $this->assertSame([2, 1, 22 * 86400], [$s['count'], $s['standing'], $s['oldest']], 'أُعيد فتحُها فتقف منذ أُعيدت');
        $this->assertSame([1, 1, 0], [$p['back'], $p['passed'], $p['whole']['count']]);
    }

    /** لا يُخمَّن متى تغيّرت حالٌ بلا قيد */
    public function test_ما_نقصه_وقتٌ_يُعدّ_ولا_يُقدَّر(): void
    {
        // أُدخل بلا قيد: يقف ولا يُعرف منذ متى
        DB::table('tickets')->insert(['id' => (string) Str::uuid(), 'subject' => 'من ملف', 'status' => 'قيد المعالجة', 'company_id' => $this->co->id, 'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00']);
        // غُيّرت حالُه من خلف السجل، ثم انتهى
        $cut = $this->goes(['2026-06-01 09:00' => 'جديدة']);
        DB::table('tickets')->where('id', $cut->id)->update(['status' => 'قيد المعالجة']);
        $this->travelTo('2026-06-20 09:00');
        $cut->refresh()->update(['status' => 'تم الحل']);
        $this->travelTo('2026-07-02 09:00');
        // حالٌ ليست من حالات الوحدة، وما سُجّل منتهياً، وما لا شركةَ له
        DB::table('tickets')->where('id', $this->goes(['2026-06-01 09:00' => 'جديدة'])->id)->update(['status' => 'في الأرشيف القديم']);
        $this->goes(['2026-06-01 09:00' => 'مغلقة']);
        $this->goes(['2026-06-01 09:00' => 'جديدة'], x: ['company_id' => null]);

        $p = $this->flow();
        $work = self::at($p, 'قيد المعالجة');
        $this->assertSame([0, 1, null, 'يقف فيها الآن سجل واحد.'], [$work['count'], $work['standing'], $work['oldest'], $work['said']]);
        $this->assertSame([0, 0], [self::at($p, 'جديدة')['count'], self::at($p, 'جديدة')['standing']]);
        $this->assertSame([1, []], [$p['whole']['count'], $p['oldest']], 'ما فُتح وانتهى معلومان يُعرف طولُه كلُّه');
        $this->assertSame([
            'لا يُعرف منذ متى يقف سجل واحد: لا قيدَ في سجل التدقيق بدخول المرحلة.',
            'خرج من مرحلةٍ لا يُعرف متى بدأت سجل واحد، فلم يُحسب وقتُها.',
            'بلا حالٍ، أو بحالٍ ليست من حالات الوحدة: سجل واحد.',
            'سُجّل منتهياً من يومه، فلا مدةَ له: سجل واحد.',
            'بلا شركة، فلا يُحسب في هذه الشركة ولا في غيرها: سجل واحد.',
        ], $p['unmeasured']);
    }

    public function test_وقتُ_النهاية_من_عموده_إن_لم_يُقيَّد(): void
    {
        $a = $this->goes(['2026-06-01 09:00' => 'أُرسل للمورد'], 'purchases');
        DB::table('purchases')->where('id', $a->id)->update(['status' => 'مستلم', 'received_at' => '2026-06-11 09:00:00', 'updated_at' => '2026-06-11 09:00:00']);
        $p = $this->flow('purchases');
        $this->assertSame([1, 0], [$p['whole']['count'], self::at($p, 'أُرسل للمورد')['count']], 'طولُه معلوم، ومدةُ مرحلته لا');
        // والملغى لا يكتب عمودَ الاستلام: ما فيه من وقتٍ ليس وقتَ إلغائه
        DB::table('purchases')->where('id', $a->id)->update(['status' => 'ملغى']);
        $this->assertSame(0, $this->flow('purchases')['whole']['count']);
    }

    public function test_كتابةٌ_أخرى_للحال_نفسِها_ليست_انتقالاً(): void
    {
        $this->goes(['2026-06-01 09:00' => 'جديده', '2026-06-04 09:00' => 'جديدة', '2026-06-06 09:00' => 'تم الحل']);

        $p = $this->flow();
        $this->assertSame([1, 1, 0], [self::at($p, 'جديدة')['count'], $p['passed'], $p['back']]);
        $this->assertSame(5 * 86400, Stays::of('tickets', DB::table('tickets')->get(['id', 'status', 'created_at'])->all())[(string) Ticket::query()->firstOrFail()->id]['done'] - strtotime('2026-06-01 09:00'));
    }

    public function test_المؤرشفُ_والمحذوفُ_لا_يقفان(): void
    {
        $this->goes(['2026-06-01 09:00' => 'جديدة'], x: ['archived' => true]);
        $this->goes(['2026-06-01 09:00' => 'جديدة'])->delete();
        $this->assertSame([0, []], [$this->flow()['standing'], $this->flow()['oldest']]);
    }

    /** السقفُ يُبقي الأقدمَ الواقف ويقول كم بقي */
    /** لا شركةَ في سجل الطلب نفسِه: شركتُه شركةُ مشروعه، وما لا مشروعَ له لا يُنسب إلى واحدة */
    public function test_الطلبُ_لشركة_مشروعه(): void
    {
        $other = $this->company('شركة البحر');
        $this->feature(SectionAccess::VALUE, $other);
        $theirs = $this->project('مشروعُ البحر', [], $other);
        $this->goes(['2026-06-20 09:00' => 'جديد'], 'requests');
        foreach ([0, 1] as $n) $this->goes(['2026-06-21 09:00' => 'جديد'], 'requests', ['project_id' => $theirs->id]);
        $this->goes(['2026-06-22 09:00' => 'جديد'], 'requests', ['project_id' => null]);
        $u = $this->reader([$this->co->id, $other->id], self::flowMatrix());
        foreach ([[$this->co, 1], [$other, 2]] as [$c, $n]) {
            $p = FlowBook::one($u, (string) $c->id, 'requests', 90);
            $this->assertSame([$n, $n], [$p['standing'], FlowBook::lateIn((string) $c->id, 'requests', 'جديد', 5)]);
            $this->assertStringContainsString('بلا شركة', implode(' ', $p['unmeasured']));
        }
    }

    public function test_السقفُ_لا_يُسكت_الأقدم(): void
    {
        $old = $this->goes(['2026-04-20 09:00' => 'جديدة']);
        $row = fn (int $i) => ['id' => (string) Str::uuid(), 'subject' => "تذكرة {$i}", 'status' => 'جديدة', 'company_id' => $this->co->id, 'created_at' => '2026-06-15 09:00:00', 'updated_at' => '2026-06-15 09:00:00'];
        foreach (array_chunk(array_map($row, range(1, 3001)), 500) as $some) DB::table('tickets')->insert($some);

        $p = $this->flow();
        $this->assertSame([3000, (string) $old->id], [$p['standing'], $p['oldest'][0]['id']]);
        $this->assertContains('بقي مما لم يُقرأ لكثرته سجلان.', $p['unmeasured']);
    }

    public function test_المدةُ_بكلماتٍ_تُقرأ(): void
    {
        foreach ([30 => 'أقل من دقيقة', 60 => 'دقيقة واحدة', 119 => 'دقيقتين', 5399 => '90 دقيقةً', 5400 => 'ساعتين', 3 * 3600 => '3 ساعات', 47 * 3600 => '47 ساعةً', 48 * 3600 => 'يومين', 60 * 86400 => '60 يوماً'] as $s => $said) $this->assertSame($said, Stays::said($s), (string) $s);
        $this->assertSame([null, 7, 3, 2], [Stays::median([]), Stays::median([7]), Stays::median([9, 1, 3]), Stays::median([4, 1])]);
    }
}
