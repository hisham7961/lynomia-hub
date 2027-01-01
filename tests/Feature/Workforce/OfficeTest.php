<?php

namespace Tests\Feature\Workforce;

use App\Models\AiDeployment;
use App\Models\AiHold;
use App\Models\AiOffice;
use App\Models\AiUsageEvent;
use App\Models\AuditEntry;
use App\Models\User;
use App\Support\Ai\Workforce\Acts;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Costs;
use App\Support\Ai\Workforce\Door;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Offices;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use PHPUnit\Framework\Attributes\DataProvider;

/** (E-002) المكاتبُ ومسؤولوها، والنسخةُ المعتمدةُ لا تُحرَّر ولا تُحذف، ولا تعيينَ بلا مسؤول */
class OfficeTest extends DigitalCase
{
    use \Tests\Feature\Mobile\InteractsWithMobileAuth;

    private User $head;

    private function office(array $x = []): AiOffice
    {
        $this->head ??= $this->person('رئيس المكتب', [$this->alpha->id]);
        $r = Offices::open($this->boss, $x + ['company' => (string) $this->alpha->id, 'name' => 'المخزون', 'responsible' => (string) $this->head->id]);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));

        return $r['office'];
    }

    public function test_لا_تعيينَ_في_مكتبٍ_بلا_مسؤولٍ_يصلح(): void
    {
        foreach (['', (string) $this->person('من شركة أخرى', [$this->beta->id])->id, 'nobody'] as $who) {
            $this->assertFalse(Offices::open($this->boss, ['company' => (string) $this->alpha->id, 'name' => 'x', 'responsible' => $who])['ok']);
        }
        $o = $this->office();
        $this->head->forceFill(['status' => 'موقوف'])->save();
        $r = Staff::create($this->boss, $this->terms(['office' => $o->id]));
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('مسؤول المكتب', $r['why']);
        // وشروطٌ بلا مسؤولٍ تُرفض كما كانت، ولا صفَّ يبقى
        $this->assertFalse(Staff::create($this->boss, $this->terms(['responsible' => '']))['ok']);
        $this->assertSame(0, AiDeployment::query()->count());
    }

    public function test_مكتبُ_شركةٍ_أخرى_أو_مغلقٌ_لا_يُعيَّن_فيه_ولا_يُنقل_إليه(): void
    {
        $far = AiOffice::create(['name' => 'بعيد', 'company_id' => (string) $this->beta->id, 'responsible_user_id' => (string) $this->owner->id, 'state' => 'open']);
        $o = $this->office();
        $this->assertTrue(Offices::close($this->boss, $o, 'انتهى')['ok']);
        $d = $this->hired();
        foreach ([$far->id, $o->id, 'nothing'] as $id) {
            $this->assertFalse(Staff::create($this->boss, $this->terms(['office' => $id]))['ok']);
            $this->assertFalse(Offices::move($this->boss, $d, $id)['ok']);
        }
        $this->assertNull($d->fresh()->office_id);
    }

    /** يرى من في مكتبه وكلفتَهم ويوقفهم، ولا يُسند ولا يعتمد ولا يعيد ولا يرفع إيقافَ الإدارة */
    public function test_ما_لمسؤول_المكتب_وما_ليس_له(): void
    {
        $o = $this->office();
        $r = $this->reviewed($d = $this->hired(['office' => $o->id]));
        $out = $this->hired(['name' => 'خارج المكتب']);
        $u = $this->head->fresh();
        $this->assertTrue(Door::open($u));
        $this->assertSame([$d->id], Staff::visible($u)->pluck('id')->all());
        $this->assertNull(Staff::find($u, $out->id));
        $this->assertNotNull(Board::card($u, Staff::find($u, $d->id))['cost']);
        $this->assertSame([$d->id], array_column(Costs::month($u)['rows'], 'id'));
        $this->assertNotNull(Orders::mayNotGive($u, $d->fresh()));
        $this->assertNotNull(Orders::mayNotRestart($u, $r->load('deployment')));
        Staff::draft($this->boss, $d, $this->terms(['level' => 2]));
        $this->assertNotNull(Staff::cannotDecide($u, $d->fresh(), $d->versions()->where('state', 'draft')->sole()));
        $this->assertFalse(Offices::change($u, $o, ['name' => 'لي', 'responsible' => (string) $u->id])['ok']);
        $this->assertFalse(HoldBook::place($u, 'deployment', 'x', null, $out)['ok']);

        $mine = HoldBook::place($u, 'office', 'أراجع', null, null, $o);
        $this->assertTrue($mine['ok']);
        $this->assertSame('held', Judge::of($d->id, Acts::DRAFT)->code);
        $this->assertTrue(Judge::of($out->id, Acts::DRAFT)->ok());
        $this->assertTrue(HoldBook::lift($u, $mine['hold'], 'انتهيت')['ok']);
        $his = HoldBook::place($this->boss, 'office', 'الإدارة', null, null, $o)['hold'];
        $this->assertFalse(HoldBook::lift($u, $his, 'أرفعه')['ok']);
        // من ليس من أهل المكتب لا يوقفه ولا يعرف بإيقافه
        $this->assertFalse(HoldBook::place($this->lead, 'office', 'x', null, null, $o)['ok']);
        $other = $this->person('مسؤول غيره', [$this->alpha->id]);
        $this->hired(['name' => 'ثالث', 'responsible' => (string) $other->id]);
        $this->assertSame([], Board::overview($other->fresh())['holds']);
        $this->assertCount(1, Board::overview($this->lead->fresh())['holds']);   // له موظفٌ فيه
    }

    public function test_مكتبٌ_فقد_مسؤولَه_يقف_من_فيه_حتى_يُسمّى_غيرُه(): void
    {
        $o = $this->office();
        $d = $this->hired(['office' => $o->id]);
        $this->assertTrue(Judge::of($d->id, Acts::DRAFT)->ok());
        $this->head->forceFill(['companies' => [$this->beta->id]])->save();
        $this->assertSame('person', Judge::of($d->id, Acts::DRAFT)->code);
        $this->given($this->hired(['name' => 'بلا مكتب']));
        $this->assertFalse(Door::sees($this->head->fresh(), $d->fresh()));
        $this->assertTrue(Offices::change($this->boss, $o, ['name' => 'المخزون', 'responsible' => (string) $this->lead->id])['ok']);
        $this->assertTrue(Judge::of($d->id, Acts::DRAFT)->ok());
    }

    public function test_لا_يُغلق_وفيه_من_يعمل_والكلفةُ_تبقى_على_مكتبها_بعد_النقل(): void
    {
        $o = $this->office();
        $this->reviewed($d = $this->hired(['office' => $o->id]));
        $this->assertFalse(Offices::close($this->boss, $o, 'x')['ok']);
        $this->assertTrue(Offices::move($this->boss, $d, null)['ok']);
        $this->given($d->fresh(), 'بعد النقل');
        Runner::tick();
        $this->assertSame([1, 1], [AiUsageEvent::query()->where('office_id', $o->id)->count(), AiUsageEvent::query()->whereNull('office_id')->count()]);
        $m = Costs::month($this->owner);
        $this->assertEqualsCanonicalizing(['المخزون', 'بلا مكتب'], array_column($m['offices'], 'name'));
        $this->assertSame($m['total']['calls'], array_sum(array_column($m['offices'], 'calls')));
        $this->assertTrue(Offices::close($this->boss, $o, 'انتهى')['ok']);
        $this->assertFalse(Door::open($this->head->fresh()));
    }

    /** سقفُ المكتب يجمع من فيه: الثاني يُمنع بما أنفقه الأوّل */
    public function test_سقفُ_المكتب_على_من_فيه_جميعاً(): void
    {
        $o = $this->office();
        $this->reviewed($this->hired(['office' => $o->id]));
        \App\Models\AiBudget::create(['key' => 'o', 'label' => 'المخزون', 'scope_type' => 'office', 'scope_id' => $o->id, 'period' => 'monthly', 'limit_micro' => 2_000, 'enforce' => true, 'enabled' => true]);
        $t = $this->given($this->hired(['name' => 'ثانٍ', 'office' => $o->id]));
        $this->sent = [];
        Runner::tick();
        $this->assertSame([], $this->sent);
        $this->assertStringContainsString('حدّها', (string) $this->run1($t)->why);
        $this->given($this->hired(['name' => 'خارجه']), 'غيرها');
        Runner::tick();
        $this->assertCount(1, $this->sent);
    }

    /** @return array<string, array{0:string}> */
    public static function settled(): array
    {
        return ['معتمدة' => ['approved'], 'مرفوضة' => ['rejected']];
    }

    #[DataProvider('settled')]
    public function test_نسخةٌ_حُسمت_لا_تُحرَّر_ولا_تُحذف(string $state): void
    {
        $d = $this->hired();
        if ($state === 'rejected') {
            Staff::draft($this->boss, $d, $this->terms(['level' => 2]));
            Staff::reject($this->lead, $d, $d->versions()->where('state', 'draft')->sole(), 'لا');
        }
        $v = $d->versions()->where('state', $state)->sole();
        foreach ([fn () => $v->update(['level' => 3]), fn () => $v->delete()] as $try) {
            try {
                $try();
                $this->fail('مرّت');
            } catch (\LogicException|\RuntimeException $e) {
                $this->assertNotNull($d->versions()->find($v->id));
            }
        }
        $this->assertNotSame(3, $d->versions()->find($v->id)->level);
    }

    public function test_الشاشةُ_من_فتحٍ_إلى_إيقاف_وكلُّها_خلف_الحقّ_ثم_الهوية(): void
    {
        $this->head = $this->person('رئيس المكتب', [$this->alpha->id]);
        $new = ['company' => (string) $this->alpha->id, 'name' => 'المبيعات', 'responsible' => (string) $this->head->id];
        $this->actingAs($this->boss)->post(route('ai.workforce.offices.open'), $new)->assertRedirect();
        $this->assertSame(0, AiOffice::query()->count(), 'بلا تأكيد الهوية');
        $this->identityConfirmed();
        $this->post(route('ai.workforce.offices.open'), $new)->assertSessionHas('ok');
        $o = AiOffice::query()->sole();
        $this->assertSame(1, AuditEntry::query()->where('action', Offices::AUDIT_OPEN)->where('record_id', $o->id)->count());
        $this->post(route('ai.workforce.store'), $this->terms(['office' => $o->id]))->assertSessionHas('ok');
        $d = AiDeployment::query()->sole();
        $this->get('/ai/workforce')->assertOk()->assertSee('المبيعات')->assertSee('موظف رقمي واحد')->assertDontSee('أغلق المكتب');
        $this->get('/ai/workforce/' . $d->id)->assertOk()->assertSee('مكتب المبيعات')->assertSee('انقله إلى مكتب');

        $this->actingAs($this->head)->get('/ai/workforce')->assertOk()->assertSee('إيقاف المكتب')->assertDontSee('مكتب جديد')->assertDontSee('عدّله');
        $this->post(route('ai.workforce.move', $d->id), ['office' => ''])->assertSessionHas('err');
        $this->post(route('ai.workforce.offices.change', $o->id), $new)->assertSessionHas('err');
        $this->post(route('ai.workforce.offices.close', $o->id), ['why' => 'x'])->assertSessionHas('err');
        $this->post(route('ai.workforce.hold'), ['scope' => 'office', 'office' => $o->id, 'why' => 'أراجع'])->assertSessionHas('ok');
        $this->assertSame([$o->id, (string) $this->alpha->id], array_values(AiHold::query()->sole()->only(['office_id', 'company_id'])));
        $this->get('/ai/workforce')->assertOk()->assertSee('مكتب المبيعات موقوف');

        $far = $this->person('مدير بيتا', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1]);
        $this->actingAs($far)->get('/ai/workforce')->assertOk()->assertDontSee('المبيعات');
        $this->post(route('ai.workforce.offices.close', $o->id), ['why' => 'x'])->assertNotFound();
        $this->post(route('ai.workforce.hold'), ['scope' => 'office', 'office' => $o->id, 'why' => 'x'])->assertNotFound();
    }

    public function test_الجوالُ_يقرأ_المكاتبَ_ويوقف_واحداً(): void
    {
        $o = $this->office();
        $this->hired(['office' => $o->id]);
        $h = $this->bearer($this->mobileLogin($this->head->fresh())['access_token']);
        $got = $this->getJson('/api/mobile/v1/ops/workforce', $h)->assertOk()->json('data');
        $this->assertSame([$o->id, 1, true, false], [$got['offices'][0]['id'], $got['offices'][0]['employees'], $got['offices'][0]['can']['stop'], $got['offices'][0]['can']['manage']]);
        $this->assertSame('المخزون', $got['employees'][0]['office']['name']);
        $this->postJson('/api/mobile/v1/ops/workforce/holds', ['scope' => 'office', 'office' => $o->id, 'why' => 'أراجع'], $h)->assertCreated()->assertJsonPath('data.hold.office', 'المخزون');
        $far = $this->bearer($this->mobileLogin($this->lead->fresh())['access_token']);
        $this->postJson('/api/mobile/v1/ops/workforce/holds', ['scope' => 'office', 'office' => $o->id, 'why' => 'x'], $far)->assertNotFound();
    }

    public function test_شاشةُ_الميزانيّات_تفتح_وتسمّي_المكتب(): void
    {
        $o = \App\Support\Ai\Workforce\Offices::open($this->boss, ['company' => (string) $this->alpha->id, 'name' => 'مكتب المخزون', 'responsible' => (string) $this->lead->id]);
        $this->assertTrue($o['ok'], (string) ($o['why'] ?? ''));
        $this->actingAs($this->owner)->get(route('ai.budgets.index'))->assertOk()->assertSee('>مكتب المخزون<', false);
    }
}
