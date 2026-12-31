<?php

namespace Tests\Feature\Strategy;

use App\Models\Change;
use App\Models\HubNotification;
use App\Models\Idea;
use App\Models\Strategy\Improvement;
use App\Models\Strategy\ImprovementValue;
use App\Models\Task;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\WorthBook;
use App\Support\Insights\Strategy\Worth\WorthDesk;
use App\Support\Insights\Strategy\Worth\WorthWatch;
use App\Support\Ops\AlertFindings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** شاشاتُ قيمة التحسينات: ما تقوله، ومن يراها، وما يُكتب منها */
class WorthScreensTest extends TestCase
{
    use WorthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWorth();
    }

    private function send(array $in, ?User $u = null)
    {
        return $this->actingAs($u ?? $this->keeper)->post(route('value.act'), $in);
    }

    private function text(string $url, User $u): string
    {
        return html_entity_decode(self::plainText((string) $this->actingAs($u)->get($url)->assertOk()->getContent()));
    }

    /** @return array<string, mixed> */
    private function form(array $x = []): array
    {
        return $x + ['do' => 'open', 'name' => 'صفحةُ دفعٍ أقصر', 'on' => 'tasks:' . $this->task->id, 'gauge' => self::SALES, 'days' => '30', 'expected' => '٩٠', 'note' => 'تجربةُ مايو'];
    }

    public function test_الطريقُ_كاملاً(): void
    {
        $this->actingAs($this->keeper)->get(route('value.index', ['on' => 'tasks:' . $this->task->id]))->assertOk()->assertSee('قِس أثرَ تحسينٍ لم يبدأ')->assertSee('value="tasks:' . $this->task->id . '" selected', false)->assertSee('المبيعات');
        $this->send($this->form())->assertSessionHasNoErrors();
        $i = Improvement::sole();
        $url = route('value.show', $i->id);
        $this->assertStringContainsString('خطُّ الأساس: 300.000 د.ك', $this->text($url, $this->keeper));
        $this->does('2026-07-10');
        $this->sells('2026-07-11', '2026-08-09', '12');
        $this->travelTo('2026-08-10 09:00');
        $this->artisan('hub:strategy-watch')->assertExitCode(0);
        // من لم يعمل يُشعَر، ويفتح من إشعاره، ويصدّق
        $n = HubNotification::query()->where('user_id', $this->judge->id)->sole();
        $this->assertSame(['improvement', $i->id], [NotificationLink::screen($n)['name'], NotificationLink::screen($n)['params']['id']]);
        $this->assertSame(0, HubNotification::query()->where('user_id', $this->keeper->id)->count());
        $list = $this->text(route('value.index'), $this->judge);
        foreach (['ينتظر تصديقَك', 'أفضل بـ90.000 د.ك', 'قيس: أفضل بـ60.000 د.ك، ولم يُصدَّق', 'غير معلوم'] as $see) $this->assertStringContainsString($see, $list);
        $this->assertStringNotContainsString('صدّق ما تحقّق', $this->text($url, $this->keeper));
        $this->assertStringContainsString('صدّق ما تحقّق', $this->text($url, $this->judge));
        $in = ['do' => 'attest', 'improvement' => $i->id, 'amount' => '45', 'beside' => 'عرضُ نهاية الشهر', 'note' => 'ربعُه من العرض', 'cost' => '٢٠', 'cost_currency' => 'KWD', 'seen' => WorthBook::sum($i, Stage::of($i))];
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
        $this->send($in, $this->judge)->assertRedirect($url)->assertSessionHasNoErrors();
        $text = $this->text($url, $this->judge);
        foreach (['صُدِّقت قيمتُه', 'أفضل بـ45.000 د.ك', 'بعد كلفته: أفضل بـ25.000 د.ك', 'عرضُ نهاية الشهر', 'ليس دليلاً على أنه سببُه'] as $see) $this->assertStringContainsString($see, $text);
        $this->assertStringNotContainsString('صدّق ما تحقّق', $text);
    }

    public function test_التصديقُ_يطلب_تأكيدَ_الهوية_ولا_يُطلب_ممّن_لا_حقَّ_له(): void
    {
        $i = $this->measured();
        $in = ['do' => 'attest', 'improvement' => $i->id, 'amount' => '60', 'beside' => 'لا شيء', 'seen' => WorthBook::sum($i, Stage::of($i))];
        $this->withSession(['stepup.ok_until' => 0]);
        $this->actingAs($this->judge)->get(route('value.show', $i->id))->assertSee('أكّدها أولاً');
        $this->send($in, $this->judge)->assertRedirect();
        $this->assertStringContainsString(parse_url(route('stepup.show'), PHP_URL_PATH), (string) $this->send($in, $this->judge)->headers->get('Location'));
        $this->send($in, $this->keeper)->assertForbidden();
        $this->assertSame(0, ImprovementValue::where('kind', 'attested')->count());
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
        $this->send($in, $this->judge)->assertSessionHasNoErrors();
        $this->assertSame(1, ImprovementValue::where('kind', 'attested')->count());
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وقدرةٌ_مطفأة(): void
    {
        $i = $this->measured();
        $seen = WorthBook::sum($i, Stage::of($i));
        $acts = [['do' => 'expect', 'expected' => '5', 'note' => 'x'], ['do' => 'drop', 'why' => 'x'], ['do' => 'measure'], ['do' => 'attest', 'amount' => '60', 'beside' => 'x', 'seen' => $seen], ['do' => 'task']];
        $all = function (int $status, User $u) use ($acts, $i) {
            foreach ($acts as $in) $this->send($in + ['improvement' => $i->id], $u)->assertStatus($status);
            $this->assertSame([2, 'open', 1], [ImprovementValue::count(), $i->fresh()->state, Task::count()]);
        };
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::VALUE, $other);
        $far = $this->reader([$other->id], self::worthMatrix(), ['flags' => ['approve' => 1]]);
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
        $this->assertStringNotContainsString('صفحةُ دفعٍ أقصر', $this->text(route('value.index'), $far));
        $this->assertSame(['groups' => [], 'counts' => [], 'more' => 0], WorthBook::all($far, (string) $this->co->id));
        $this->get(route('value.index', ['company' => $this->co->id]))->assertNotFound();
        $this->get(route('value.show', $i->id))->assertNotFound();
        $all(404, $far);
        $this->send($this->form(['company' => $this->co->id]), $far)->assertNotFound();
        $this->send($this->form(), $far)->assertSessionHasErrors('on');
        // تنبيهُه وإشعارُه لا يصلان شركةً أخرى
        $visible = fn (User $u) => AlertFindings::visible(DB::table('alert_instances'), $u)->where('dedup_key', 'like', 'value:%')->count();
        $this->assertSame([0, 1], [$visible($far), $visible($this->judge)]);
        // دورٌ بلا الأهداف، وحسابٌ محدودٌ بمشاريع
        foreach ([$this->reader([$this->co->id], ['okrs' => []] + self::worthMatrix()), $this->reader([$this->co->id], self::worthMatrix(), ['scope' => 'proj'])] as $u) {
            $this->actingAs($u)->get(route('value.index'))->assertForbidden();
            $this->get(route('value.show', $i->id))->assertForbidden();
            $all(403, $u);
            $this->assertSame(0, $visible($u));
        }
        // يقرأ ولا يكتب
        $eyes = $this->reader([$this->co->id], ['okrs' => ['v' => 1]] + self::worthMatrix());
        $text = $this->text(route('value.show', $i->id), $eyes);
        foreach (['اقرأ المقياسَ', 'صدّق ما', 'اتركه'] as $no) $this->assertStringNotContainsString($no, $text);
        $this->assertStringNotContainsString('اكتب خطَّ الأساس', $this->text(route('value.index'), $eyes));
        foreach (array_slice($acts, 0, 4) as $in) $this->send($in + ['improvement' => $i->id], $eyes)->assertForbidden();
        $this->send($this->form(), $eyes)->assertForbidden();
        // قدرةٌ مطفأة
        $this->feature(SectionAccess::VALUE, null, false);
        $this->actingAs($this->judge)->get(route('value.show', $i->id))->assertNotFound();
        $this->assertSame([], WorthBook::all($this->judge, (string) $this->co->id)['groups'], 'القارئُ نفسُه يسأل عن القدرة');
        $this->get(route('value.index'))->assertOk()->assertSee('لم تُفعَّل قيمةُ التحسينات')->assertDontSee('صفحةُ دفعٍ أقصر');
        $all(404, $this->judge);
        $this->assertSame([0, true], [$visible($this->judge), NotificationLink::withheld($this->judge, ['link' => WorthDesk::link($i)])]);
    }

    public function test_من_لا_يقرأ_المقياسَ_لا_يرى_رقماً(): void
    {
        $i = $this->measured();
        $this->attests($i, null, ['amount' => '45', 'note' => 'ربعُه من عرضٍ بخمسةَ عشر', 'cost' => '20', 'cost_currency' => 'KWD', 'beside' => 'عرضٌ زاد خمسةَ عشر ديناراً']);
        $blind = $this->reader([$this->co->id], ['fin' => []] + self::worthMatrix());
        foreach ([route('value.index'), route('value.show', $i->id)] as $url) {
            $text = $this->text($url, $blind);
            $this->assertStringContainsString('صفحةُ دفعٍ أقصر', $text);
            foreach (['300.000', '360.000', '90.000', '60.000', '45.000', '25.000', '20.000', 'المبيعات المؤكدة', 'خمسةَ عشر', 'تحسّنٌ صُدِّق', 'تجربةُ مايو'] as $no) $this->assertStringNotContainsString($no, $text, $no);
        }
        // ولا يختاره مقياساً
        $this->assertArrayNotHasKey('figure', WorthBook::choices($blind, (string) $this->co->id)['gauges']);
        $new = Task::create(['title' => 'عمل', 'company_id' => $this->co->id, 'status' => 'جديدة']);
        $this->send($this->form(['on' => "tasks:{$new->id}"]), $blind)->assertSessionHasErrors('gauge');
        // ونصُّ التنبيه بلا رقم: من يقرؤه قد لا يقرأ المقياس
        $this->order('2026-08-01', [[1, '40']]);
        WorthWatch::check($i->id);
        foreach (DB::table('alert_instances')->where('dedup_key', 'like', 'value:%')->get() as $a) $this->assertDoesNotMatchRegularExpression('/\d{2,}\.\d|د\.ك/u', $a->title . $a->body);
    }

    public function test_من_لا_يقرأ_السجلَّ_أو_حالَه_لا_يرى_التحسين(): void
    {
        $i = $this->measured();
        $roles = [['tasks' => []] + self::worthMatrix(), self::worthMatrix()];
        foreach ([[], ['field_rules' => ['tasks' => ['status' => 'hide']]]] as $n => $role) {
            $u = $this->reader([$this->co->id], $roles[$n], $role + ['flags' => ['approve' => 1]]);
            $this->assertStringNotContainsString('صفحةُ دفعٍ أقصر', $this->text(route('value.index'), $u));
            $this->get(route('value.show', $i->id))->assertNotFound();
            $this->send(['do' => 'measure', 'improvement' => $i->id], $u)->assertNotFound();
            $this->assertSame([0, true], [HubNotification::query()->where('user_id', $u->id)->count(), NotificationLink::withheld($u, ['link' => WorthDesk::link($i)])]);
        }
        $this->assertFalse(NotificationLink::withheld($this->judge, ['link' => WorthDesk::link($i)]));
        // ومن حُجب عنه اسمُه وحدَه يقرأ التحسينَ بلا اسم مهمته
        $u = $this->reader([$this->co->id], self::worthMatrix(), ['field_rules' => ['tasks' => ['title' => 'hide']]]);
        $text = $this->text(route('value.show', $i->id), $u);
        $this->assertStringNotContainsString('إعادة كتابة صفحة الدفع', $text);
        $this->assertStringContainsString('أفضل بـ60.000 د.ك', $text);
        $this->assertStringNotContainsString('إعادة كتابة صفحة الدفع', $this->text(route('value.index'), $u));
    }

    public function test_ما_حدث_غيرُه_يُعرض_على_من_يصدّق(): void
    {
        $i = $this->measured();
        $other = Task::create(['title' => 'مهمةٌ ثانية', 'company_id' => $this->co->id, 'status' => 'جديدة']);
        $this->travelTo('2026-07-02 10:00');
        $this->improve(['name' => 'خصمُ أول طلب', 'record' => $other->id]);
        $this->does('2026-07-20', $other);
        Change::create(['title' => 'نقلُ الخادم', 'company_id' => $this->co->id, 'status' => 'منفّذ', 'done_at' => '2026-07-15 10:00']);
        Change::create(['title' => 'تغييرٌ قبلها', 'company_id' => $this->co->id, 'status' => 'منفّذ', 'done_at' => '2026-07-05 10:00']);
        $this->travelTo('2026-08-10 09:00');
        $text = $this->text(route('value.show', $i->id), $this->judge);
        foreach (['خصمُ أول طلب', 'يُقاس بالمقياس نفسِه', 'نقلُ الخادم', 'ليس دليلاً على أنه سببُه'] as $see) $this->assertStringContainsString($see, $text);
        $this->assertStringNotContainsString('تغييرٌ قبلها', $text);
    }

    public function test_ما_حدث_غيرُه_بحقِّ_من_يقرأ(): void
    {
        $i = $this->measured();
        $this->travelTo('2026-07-02 10:00');
        $idea = Idea::create(['title' => 'فكرةٌ لأهلها', 'company_id' => $this->co->id, 'status' => 'معتمدة']);
        $this->improve(['name' => 'خصمُ أول طلب', 'module' => 'ideas', 'record' => $idea->id]);
        $this->travelTo('2026-07-20 12:00');
        $this->actingAs($this->keeper);
        $idea->update(['status' => 'مُنجزة']);
        Change::create(['title' => 'نقلُ الخادم', 'company_id' => $this->co->id, 'status' => 'منفّذ', 'done_at' => '2026-07-15 10:00']);
        $this->travelTo('2026-08-10 09:00');
        $url = route('value.show', $i->id);
        foreach (['خصمُ أول طلب', 'نقلُ الخادم'] as $see) $this->assertStringContainsString($see, $this->text($url, $this->judge));
        // جارٌ على سجلٍّ لا يقرؤه يُقال بلا اسمه، وتغييرٌ لا يقرأ حالَه لا يُقال
        $text = $this->text($url, $this->reader([$this->co->id], ['ideas' => []] + self::worthMatrix(), ['field_rules' => ['changes' => ['status' => 'hide']]]));
        $this->assertStringContainsString('تحسينٌ لا يظهر لحسابك', $text);
        foreach (['خصمُ أول طلب', 'فكرةٌ لأهلها', 'نقلُ الخادم'] as $no) $this->assertStringNotContainsString($no, $text, $no);
    }

    public function test_مدخلٌ_معطوب_يقول_ما_يُصلحه(): void
    {
        foreach (['name' => '', 'on' => 'tickets:' . $this->task->id, 'gauge' => '', 'days' => '13', 'expected' => '12,5x'] as $f => $bad) $this->send($this->form([$f => $bad]))->assertSessionHasErrors($f);
        $this->send($this->form(['gauge' => 'figure:no.such']))->assertSessionHasErrors('gauge');
        $this->send($this->form(['note' => '']))->assertSessionHasErrors('note');
        $this->send($this->form(['on' => ['x']]))->assertSessionHasErrors('on');
        $this->send(['do' => 'nothing', 'improvement' => $this->improve()->id])->assertStatus(422);
        $this->send(['do' => 'drop', 'improvement' => 'x'])->assertSessionHasErrors('improvement');
        $this->actingAs($this->keeper)->get(route('value.index', ['on' => ['a']]))->assertOk();
        $this->get(route('value.index', ['company' => 'x']))->assertNotFound();
        $this->assertSame(1, Improvement::count());
        $i = Improvement::sole();
        $this->send(['do' => 'drop', 'improvement' => $i->id])->assertSessionHasErrors('why');
        $this->send(['do' => 'task', 'improvement' => $i->id])->assertSessionHasErrors('measure');
    }

    public function test_ما_لم_يُقَس_له_مهمةٌ_واحدة(): void
    {
        $i = $this->improve();
        $this->does('2026-07-10');
        $this->synced($this->src, '2026-07-25 21:00:00');
        $this->travelTo('2026-08-14 09:00');
        for ($n = 0; $n < 2; $n++) $this->send(['do' => 'task', 'improvement' => $i->id])->assertSessionHasNoErrors();
        $t = Task::query()->where('id', '!=', $this->task->id)->sole();
        $this->assertSame([$this->co->id, '🛠 معالجة: تحسينُ «صفحةُ دفعٍ أقصر» لم يُقَس'], [$t->company_id, $t->title]);
        $this->assertStringContainsString('وصل المصدرُ حتى 2026-07-25', (string) $t->description);
    }

    public function test_صفحةُ_السجل_تقود_إلى_قياس_أثره(): void
    {
        $add = fn (string $on) => e(route('value.index', ['company' => $this->co->id, 'on' => $on], false)) . '#add';
        $page = fn (User $u, string $m, string $id) => (string) $this->actingAs($u)->get(route('m.show', [$m, $id]))->assertOk()->getContent();
        $change = Change::create(['title' => 'نقلُ المستودع', 'company_id' => $this->co->id, 'status' => 'مقترح']);
        $idea = \App\Models\Idea::create(['title' => 'توصيلٌ في ساعة', 'company_id' => $this->co->id, 'status' => 'جديدة']);
        foreach (['tasks' => $this->task->id, 'changes' => $change->id, 'ideas' => $idea->id] as $m => $id) $this->assertStringContainsString($add("{$m}:{$id}"), $page($this->keeper, $m, $id), $m);
        // والرابطُ يختار السجلَّ في النموذج
        $this->get(route('value.index', ['company' => $this->co->id, 'on' => "changes:{$change->id}"]))->assertSee('value="changes:' . $change->id . '" selected', false);

        $i = $this->improve();
        $eyes = $this->reader([$this->co->id], ['okrs' => ['v' => 1]] + self::worthMatrix());
        foreach ([[$this->keeper, 'قِس أثرَه بمقياسٍ آخر', true], [$eyes, 'يُقاس أثرُه في', false]] as [$u, $say, $may]) {
            $html = $page($u, 'tasks', $this->task->id);
            $this->assertStringContainsString(e(WorthDesk::link($i)), $html);
            $this->assertStringContainsString($say, $html);
            $this->assertSame($may, str_contains($html, '#add'));
        }
        // بدأ التنفيذ: لا يُعلَّق به جديد
        $this->does('2026-07-10');
        $this->assertStringNotContainsString('#add', $page($this->keeper, 'tasks', $this->task->id));
        // ولا شيءَ منه لمن لا يقرأ القسمَ أو حالَ السجل، ولا في شركةٍ لم يُفعَّل لها
        foreach ([$this->reader([$this->co->id], ['okrs' => []] + self::worthMatrix()), $this->reader([$this->co->id], self::worthMatrix(), ['field_rules' => ['tasks' => ['status' => 'hide']]])] as $u) $this->assertStringNotContainsString('أثرُه', $page($u, 'tasks', $this->task->id));
        $this->feature(SectionAccess::VALUE, null, false);
        $this->assertStringNotContainsString('أثرُه', $page($this->keeper, 'tasks', $this->task->id));
    }

    /** المهمةُ يقرؤها من لا يقرأ القيمة: تاريخُها لا يقول إن تحسيناً عُلِّق بها ولا ما كُتب مع تصديقه */
    public function test_تاريخُ_السجل_لا_يحمل_ما_كُتب_عن_قيمته(): void
    {
        $i = $this->measured();
        $this->actingAs($this->owner);
        $this->attests($i, $this->owner, ['amount' => '45', 'beside' => 'عرضٌ زاد خمسةَ عشر ديناراً', 'note' => 'ربعُه من العرض']);
        $eyes = $this->reader([$this->co->id], ['tasks' => ['v' => 1]]);
        $html = (string) $this->actingAs($eyes)->get(route('m.show', ['tasks', $this->task->id]))->assertOk()->assertSee('ما جرى على هذا السجل')->getContent();
        foreach (['خمسةَ عشر', WorthDesk::AUDIT_ACTION, 'صفحةُ دفعٍ أقصر', 'قيمتَه'] as $no) $this->assertStringNotContainsString($no, $html, $no);
        // والأثرُ محفوظٌ عند الشركة
        $log = DB::table('audits')->where('action', WorthDesk::AUDIT_ACTION)->orderBy('id')->get();
        $this->assertSame([['okrs'], [null], [(string) $this->co->id]], [$log->pluck('module')->unique()->all(), $log->pluck('record_id')->unique()->all(), $log->pluck('company_id')->unique()->all()]);
        $this->assertSame([$i->id], $log->map(fn ($a) => json_decode($a->after, true)['improvement'])->unique()->values()->all());
        // وآخرُ النشاط يقرؤه من يقرأ الأهدافَ وحدَها، فلا يسمّي له تحسيناً على مهمةٍ لا يقرؤها
        foreach (['صفحةُ دفعٍ أقصر', 'خمسةَ عشر'] as $no) $this->assertStringNotContainsString($no, (string) json_encode($log, JSON_UNESCAPED_UNICODE), $no);
    }

    public function test_حالاتٌ_فارغة_صادقة(): void
    {
        $eyes = $this->reader([$this->co->id], ['okrs' => ['v' => 1]]);
        $this->assertStringContainsString('لا تحسينَ يُقاس في هذه الشركة بعد', $this->text(route('value.index'), $eyes));
        $this->assertStringContainsString('لم يبدأ تنفيذُها', $this->text(route('value.index'), $this->reader([$this->co->id], ['okrs' => ['v' => 1, 'e' => 1], 'fin' => ['v' => 1]])));
        $this->assertStringContainsString('لا مقياسَ يقرأ حسابُك أرقامَه', $this->text(route('value.index'), $this->reader([$this->co->id], ['okrs' => ['v' => 1, 'e' => 1], 'tasks' => ['v' => 1]])));
    }

    public function test_عددُ_الاستعلامات_لا_يزيد_بعدد_التحسينات(): void
    {
        $add = function (int $n) {
            for ($k = 0; $k < $n; $k++) $this->improve(['name' => "تحسين {$k}", 'record' => Task::create(['title' => "عمل {$k}", 'company_id' => $this->co->id, 'status' => 'جديدة'])->id]);
        };
        $count = function (): int {
            $this->actingAs($this->judge)->get(route('value.index'))->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('value.index'))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $add(2);
        $before = $count();
        $add(8);
        $this->assertLessThanOrEqual($before + 1, $count());
    }
}
