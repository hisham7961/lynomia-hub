<?php

namespace Tests\Feature\Strategy;

use App\Models\AuditEntry;
use App\Models\HubNotification;
use App\Models\Idea;
use App\Models\Strategy\ImprovementValue;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\WorthBook;
use App\Support\Insights\Strategy\Worth\WorthDesk;
use App\Support\Platform\TwoPeople;
use Tests\TestCase;

/** القيمةُ المتحققة لا يصدّقها من نفّذ، والمتوقَّعُ لا يصير متحققاً بمرور الوقت */
class WorthAttestTest extends TestCase
{
    use WorthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootWorth();
    }

    /** يحمل رايةَ الاعتماد @param array<string, array<string, int>> $less */
    private function approver(array $less = [], array $role = []): User
    {
        return $this->reader([$this->co->id], $less + self::worthMatrix(), $role + ['flags' => ['approve' => 1]]);
    }

    public function test_لا_يصدّقها_من_عمل_فيها(): void
    {
        // من كانت المهمةُ بيده يوماً، ومن حرّك حالَها، ومن علّق التحسين، ومن قال ما يُنتظر منه
        [$held, $moved, $opened, $hoped] = [$this->approver(), $this->approver(), $this->approver(), $this->approver()];
        // علّقه ولم يقل ما ينتظره: يدُه في الرقم الذي يُقابَل به
        $i = $this->improve(['expected' => null, 'note' => null], $opened);
        WorthDesk::expect($hoped, $i, ['expected' => '50', 'note' => 'تقديرٌ أحدث']);
        $this->actingAs($this->keeper);
        $this->task->update(['assignee_id' => $held->id]);
        $this->task->update(['assignee_id' => $this->keeper->id]);
        $this->does('2026-07-10', null, $moved);
        $this->sells('2026-07-11', '2026-08-09', '12');
        $this->travelTo('2026-08-10 09:00');
        WorthDesk::measure($this->keeper, $i);
        // يُسأل من يملك أن يصدّق وحدَه
        $this->assertEqualsCanonicalizing([(string) $this->owner->id, (string) $this->judge->id], HubNotification::query()->where('link', WorthDesk::link($i))->pluck('user_id')->map('strval')->all());
        foreach (compact('held', 'moved', 'opened', 'hoped') as $who => $u) {
            $this->assertSame('عملتَ في هذا التحسين، فيصدّقه غيرُك', WorthDesk::bar($u, $i), $who);
            $this->assertSame('403', $this->whyNot(fn () => $this->attests($i, $u)), $who);
            $this->assertFalse(WorthBook::all($u, (string) $this->co->id)['groups']['measured'][0]['yours'], $who);
        }
        $this->assertSame([0, 'measured'], [ImprovementValue::where('kind', 'attested')->count(), Stage::of($i)->name]);
        // ومن لم يعمل يصدّقها
        $this->assertNull(WorthDesk::bar($this->judge, $i));
        $this->attests($i);
        $this->assertSame([$this->judge->id, 'attested', []], [ImprovementValue::where('kind', 'attested')->sole()->written_by, Stage::of($i)->name, $this->alerts()]);
        $this->assertSame(0, AuditEntry::where('action', TwoPeople::AUDIT_OWNER_SELF)->count());
    }

    public function test_مديرُ_المشروع_الذي_نفّذ_الفكرةَ_ممّن_عمل(): void
    {
        $lead = $this->approver();
        $idea = Idea::create(['title' => 'فكرة', 'company_id' => $this->co->id, 'status' => 'معتمدة', 'project_id' => $this->project('تنفيذ الفكرة', ['manager_id' => $lead->id])->id]);
        $i = $this->improve(['module' => 'ideas', 'record' => $idea->id]);
        $this->assertContains((string) $lead->id, WorthDesk::hands($i));
        $this->assertNotContains((string) $this->judge->id, WorthDesk::hands($i));
    }

    public function test_من_يصدّق(): void
    {
        $i = $this->measured();
        $no = fn (User $u) => WorthDesk::bar($u, $i);
        $this->assertStringContainsString('رايةَ الاعتماد', (string) $no($this->reader([$this->co->id], self::worthMatrix())));
        $this->assertStringContainsString('لمن يعدّل الأهداف', (string) $no($this->approver(['okrs' => ['v' => 1]])));
        $this->assertStringContainsString('لا تقرأ ما قيس به', (string) $no($this->approver(['fin' => []])));
        $this->assertStringContainsString('لا تقرأ السجلَّ', (string) $no($this->approver(['tasks' => []])));
        $left = $this->approver();
        $left->forceFill(['status' => 'موقوف'])->save();
        $this->assertStringContainsString('رايةَ الاعتماد', (string) $no($left));
        // وكلُّهم يُردّ من الفعل نفسِه
        foreach ([$this->reader([$this->co->id], self::worthMatrix()), $this->approver(['okrs' => ['v' => 1]]), $this->approver(['fin' => []])] as $u) $this->assertSame('403', $this->whyNot(fn () => $this->attests($i, $u)));
        $this->assertSame('404', $this->whyNot(fn () => $this->attests($i, $this->approver(['tasks' => []]))));
        $this->assertSame(0, ImprovementValue::where('kind', 'attested')->count());
        // المالكُ يصدّق ما عمل فيه، ويُكتب ذلك استثناءً باسمه
        $j = $this->improve(['record' => Task::create(['title' => 'عمل', 'company_id' => $this->co->id, 'status' => 'جديدة'])->id], $this->owner);
        $this->assertNull(WorthDesk::bar($this->owner, $j));
        $this->attests($i, $this->owner);
        $this->assertSame(0, AuditEntry::where('action', TwoPeople::AUDIT_OWNER_SELF)->count(), 'لم يعمل فيه، فلا استثناء');
        $this->travelTo('2026-08-12 12:00');
        Task::query()->whereKey($j->record_id)->firstOrFail()->update(['status' => 'مكتملة', 'completed_at' => now()]);
        $this->sells('2026-08-13', '2026-09-11', '11');
        $this->travelTo('2026-09-12 09:00');
        WorthDesk::measure($this->owner, $j);
        $this->attests($j, $this->owner);
        $this->assertSame([1, $this->owner->id], [AuditEntry::where('action', TwoPeople::AUDIT_OWNER_SELF)->count(), ImprovementValue::where('improvement_id', $j->id)->where('kind', 'attested')->sole()->written_by]);
    }

    public function test_لا_يُصدَّق_أكثرُ_مما_قيس(): void
    {
        $i = $this->measured();
        $try = fn (array $x) => $this->whyNot(fn () => $this->attests($i, null, $x));
        $this->assertStringContainsString('أكثرُ مما قيس: أفضل بـ60.000 د.ك', $try(['amount' => '61']));
        $this->assertStringContainsString('أكثرُ مما قيس', $try(['amount' => '-10', 'note' => 'x']));
        $this->assertStringContainsString('لا تنسب إليه كلَّ ما قيس', $try(['amount' => '20']));
        $this->assertStringContainsString('عملةَ الكلفة', $try(['cost' => '5']));
        $this->assertSame(0, ImprovementValue::where('kind', 'attested')->count());
        $this->attests($i, null, ['amount' => '20', 'note' => 'كان في الشهر نفسه عرض', 'cost' => '30', 'cost_currency' => 'KWD']);
        $v = WorthBook::page($this->judge, $i)['values']['attested'][0];
        // عشرون ربحاً وثلاثون كلفة: خسارة
        $this->assertSame(['أفضل بـ20.000 د.ك', '30.000 د.ك', 'أسوأ بـ10.000 د.ك', 'lost'], [$v['said'], $v['cost'], $v['net'], $v['outcome']]);
        $this->assertStringContainsString('صُدِّقت هذه القراءةُ من قبل', $try([]));
    }

    public function test_الكلفةُ_غيرُ_المعلومة_ليست_صفراً(): void
    {
        $i = $this->measured();
        $this->attests($i);
        $v = WorthBook::page($this->judge, $i)['values']['attested'][0];
        $this->assertSame([null, null, 'won'], [$v['cost'], $v['net'], $v['outcome']]);
        $text = self::plainText((string) $this->actingAs($this->judge)->get(route('value.show', $i->id))->assertOk()->getContent());
        $this->assertStringContainsString('كلفتُه غيرُ معلومة', $text);
        $this->assertStringNotContainsString(' 0.000', $text);
    }

    public function test_كلفةٌ_بعملةٍ_أخرى_لا_تُطرح(): void
    {
        $i = $this->measured();
        $this->attests($i, null, ['cost' => '100', 'cost_currency' => 'USD']);
        $v = WorthBook::page($this->judge, $i)['values']['attested'][0];
        $this->assertSame(['100.00 USD', null, 'won'], [$v['cost'], $v['net'], $v['outcome']]);
    }

    public function test_خسارةٌ_تُصدَّق_ولا_تُترك(): void
    {
        $i = $this->measured('7');
        $this->assertStringContainsString('لا يُترك', $this->whyNot(fn () => WorthDesk::drop($this->keeper, $i, 'لم ينجح')));
        $this->attests($i);
        $v = WorthBook::page($this->judge, $i)['values']['attested'][0];
        $this->assertSame(['أسوأ بـ90.000 د.ك', 'lost'], [$v['said'], $v['outcome']]);
    }

    public function test_لا_يُصدَّق_غيرُ_ما_رُئي(): void
    {
        $i = $this->measured();
        $seen = WorthBook::sum($i, Stage::of($i));
        // دخل بيعٌ متأخر وقُرئ المقياسُ من جديد بعد أن فُتحت الصفحة
        $this->order('2026-08-01', [[1, '40']]);
        WorthDesk::measure($this->keeper, $i);
        $this->assertStringContainsString('تغيّر ما قيس بعد أن فتحت الصفحة', $this->whyNot(fn () => WorthDesk::attest($this->judge, $i, ['amount' => '60', 'beside' => 'لا شيء', 'note' => 'x'], $seen)));
        $this->assertSame(0, ImprovementValue::where('kind', 'attested')->count());
    }

    public function test_المتوقَّعُ_لا_يصير_متحقِّقاً_بمرور_الوقت(): void
    {
        $i = $this->improve();
        $this->does('2026-07-10');
        $this->synced($this->src, '2026-07-10 20:59:59');
        $this->travelTo('2027-02-01 09:00');
        $this->artisan('hub:strategy-watch')->assertExitCode(0);
        $page = WorthBook::page($this->keeper, $i);
        $this->assertSame(['unread', 'أفضل بـ90.000 د.ك', null, null], [$page['stage'], $page['expected'], $page['measured'], $page['attested']]);
        $this->assertStringContainsString('لا شيءَ يُصدَّق', $this->whyNot(fn () => $this->attests($i, null, ['amount' => '90'])));
        // ولا يُكتب متوقَّعٌ بعد أن عُرف ما كان
        $this->assertStringContainsString('قبل أن يبدأ التنفيذ', $this->whyNot(fn () => WorthDesk::expect($this->keeper, $i, ['expected' => '1', 'note' => 'x'])));
    }

    public function test_المتوقَّعُ_نسخٌ_بأساسها(): void
    {
        $i = $this->improve(['expected' => null, 'note' => null]);
        $this->assertNull(WorthBook::page($this->keeper, $i)['expected']);
        $say = fn (?string $n, ?string $note = 'رأيُ الفريق') => $this->whyNot(fn () => WorthDesk::expect($this->keeper, $i, ['expected' => $n, 'note' => $note]));
        $this->assertStringContainsString('أكبر من صفر', $say('0'));
        $this->assertStringContainsString('على أيِّ أساس', $say('10', null));
        $this->assertSame(['قُبل', 'قُبل', 'قُبل'], [$say('10'), $say('10'), $say('12')]);
        $this->assertSame(['10.000000', '12.000000'], ImprovementValue::where('kind', 'expected')->orderBy('id')->pluck('amount')->all(), 'ضغطتان قولٌ واحد');
        $this->assertSame([1, 'أفضل بـ12.000 د.ك'], [ImprovementValue::whereNull('ended_at')->count(), WorthBook::page($this->keeper, $i)['expected']]);
        // بدأ العمل: لا يُعدَّل ما نُنتظر
        $this->task->update(['status' => 'قيد التنفيذ']);
        $this->assertStringContainsString('قبل أن يبدأ التنفيذ', $say('15'));
    }

    public function test_تُرك_أو_توقّف_سجلُّه(): void
    {
        $i = $this->improve();
        $this->task->update(['status' => 'ملغاة']);
        $this->assertSame(['stopped', 'أُلغيت المهمة'], [Stage::of($i)->name, Stage::of($i)->why]);
        $this->task->delete();
        $this->assertSame(['stopped', 'حُذفت المهمة'], [Stage::of($i)->name, Stage::of($i)->why]);
        $this->assertSame('حُذفت المهمة.', WorthBook::page($this->keeper, $i)['said'], 'من كان يقرأ السجلَّ يقرأ أن تحسينَه توقّف');
        WorthDesk::drop($this->keeper, $i, 'تركنا الفكرة');
        $page = WorthBook::page($this->keeper, $i->refresh());
        $this->assertSame(['dropped', 'تركه قارئ في 2026-07-02: تركنا الفكرة'], [$page['stage'], $page['said']]);
        // السببُ نصٌّ حرٌّ قد يذكر الرقم: لمن يقرأ المقياس
        $this->assertSame('تركه قارئ في 2026-07-02.', WorthBook::page($this->reader([$this->co->id], ['fin' => []] + self::worthMatrix()), $i)['said']);
    }
}
