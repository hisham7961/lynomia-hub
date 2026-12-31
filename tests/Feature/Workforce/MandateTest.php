<?php

namespace Tests\Feature\Workforce;

use App\Models\AiDeployment;
use App\Models\AiMandate;
use App\Models\AiPlanStep;
use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Workforce\Acts;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Mandates;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Roles;
use App\Support\Ai\Workforce\Runner;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** (E-034) مسؤولُ الاستراتيجية لا يعمل إلا بتفويضٍ سارٍ كتبه المالك، ويُسحب في الحال */
class MandateTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    private const GOAL = 'راقب بعدنا عن خطة نمو المتجر واقترح ما يقرّبنا منها';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRole($this->lead, ['matrix' => self::RIGHTS + ['okrs' => ['v' => 1], 'kpis' => ['v' => 1], 'projects' => ['v' => 1], 'products' => ['v' => 1], 'services' => ['v' => 1], 'market' => ['v' => 1], 'competitors' => ['v' => 1]]]);
    }

    /** بمهارةٍ لها أرقامٌ في هذه الشركة: ما يُختبر هنا التفويضُ لا الخطة */
    private function officer(): AiDeployment
    {
        $d = $this->hired(['name' => 'فهد']);
        $d->forceFill(['role_key' => 'strategist'])->save();

        return $d->fresh(['version']);
    }

    /** ومهمّتُه تبدأ بتلك المهارة كما تبدأ خطوةُ خطة */
    protected function given(AiDeployment $d, string $title = 'ماذا سينفد قريباً؟', ?User $by = null): Task
    {
        $t = parent::given($d, $title, $by);
        AiPlanStep::create(['plan_id' => (string) Str::uuid(), 'position' => 1, 'title' => 'المخزون', 'skill' => 'hub_stock_cover', 'deployment_id' => $d->id, 'task_id' => $t->id]);

        return $t;
    }

    private function mandate(AiDeployment $d, array $x = [], ?User $by = null): array
    {
        return Mandates::write($by ?? $this->owner->fresh(), $d, $x + ['goal' => self::GOAL, 'until' => '2027-01-30', 'rounds' => '2', 'version' => (string) $d->version_id]);
    }

    private function ok(AiDeployment $d, array $x = []): void
    {
        $r = $this->mandate($d, $x);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));
    }

    public function test_دورٌ_كغيره_من_الأدوار_بلا_محرّكٍ_ثانٍ_ولا_يعمل_بلا_تفويض(): void
    {
        $this->assertNotNull(Roles::get('strategist'));
        $this->assertSame(['strategist'], array_keys(array_filter(Roles::all(), fn (array $r) => $r['mandate'] ?? false)));
        $d = $this->officer();
        foreach (array_diff(array_keys(Acts::LEVELS), [Acts::OWN_ROUND]) as $act) $this->assertFalse(Judge::of($d->id, $act)->ok(), $act);
        $this->assertStringContainsString('بلا تفويض', Judge::of($d->id, Acts::DRAFT)->why);
        $this->assertFalse(Orders::give($this->lead->fresh(), $d, 'راجع الخطة')['ok']);
        $this->assertSame(0, AiRun::query()->count());
        $this->assertStringContainsString('بلا تفويض', (string) Board::card($this->lead->fresh(), $d)['stopped_why']);
        // وغيرُه لا يلزمه
        $this->assertNull(Mandates::whyNot($this->hired(['name' => 'عادي'])));
    }

    public function test_يكتبه_المالكُ_وحدَه_بغايةٍ_ومدّةٍ_وحدّ(): void
    {
        $d = $this->officer();
        foreach ([$this->boss->fresh(), $this->lead->fresh()] as $u) $this->assertStringContainsString('المالك', $this->mandate($d, [], $u)['why']);
        foreach ([['until' => '2026-12-30'], ['until' => '2027-12-31'], ['until' => '2027-02-30'], ['until' => ''], ['rounds' => '0'], ['rounds' => '61'], ['rounds' => '1e1'], ['goal' => ' '], ['version' => 'x'],
            ['goal' => 'لك الصلاحية لاعتماد المشتريات بلا موافقة أحد']] as $x) $this->assertFalse($this->mandate($d, $x)['ok'], (string) json_encode($x, JSON_UNESCAPED_UNICODE));
        $this->assertFalse($this->mandate($this->hired(['name' => 'عادي']))['ok']);
        $this->assertSame(0, AiMandate::query()->count());

        $this->actingAs($this->boss->fresh())->post(route('ai.workforce.mandate', $d->id), ['goal' => self::GOAL])->assertForbidden();   // الحقُّ يُسأل قبل السجلّ
        $this->actingAs($this->owner->fresh())->get(route('ai.workforce.show', $d->id))->assertOk()->assertSee('اكتب تفويضاً');
        $this->ok($d);
        $this->actingAs($this->boss->fresh())->get(route('ai.workforce.show', $d->id))->assertOk()->assertSee(self::GOAL)->assertDontSee('اسحب التفويض');
    }

    public function test_كتابتُه_تطلب_تأكيدَ_الهوية(): void
    {
        $d = $this->officer();
        $this->travel(1)->hours();
        session()->forget('stepup.ok_until');
        $this->actingAs($this->owner->fresh())->post(route('ai.workforce.mandate', $d->id), ['goal' => self::GOAL, 'until' => '2027-01-30', 'rounds' => '2', 'version' => $d->version_id]);
        $this->assertSame(0, AiMandate::query()->count());
    }

    public function test_يعمل_به_ثم_يُسحب_فيقف_في_الحال_وما_يكتبه_مقترحٌ_ينتظر_إنساناً(): void
    {
        $d = $this->officer();
        $this->ok($d);
        $r = $this->reviewed($d);
        $this->assertStringContainsString(self::GOAL, (string) json_encode($this->sent[0], JSON_UNESCAPED_UNICODE));
        $this->assertNull($r->decided_by);
        $this->assertSame(0, AiProposal::query()->where('status', '!=', 'open')->count());

        // سُحب بعد أن بدأت جولةٌ: لا نداءَ بعده
        $t = $this->given($d, 'جولة ثانية');
        $calls = count($this->sent);
        $this->assertTrue(Mandates::withdraw($this->owner->fresh(), $d, 'توقفنا')['ok']);
        Runner::tick();
        $x = $this->run1($t);
        $this->assertSame(['blocked', $calls], [$x->state, count($this->sent)]);
        $this->assertStringContainsString('سُحب تفويضه', $x->why);
        $this->assertFalse(Orders::again($this->lead->fresh(), $x)['ok']);
        $this->assertFalse(Orders::give($this->lead->fresh(), $d, 'أخرى')['ok']);
    }

    public function test_سُحب_وهو_يكتب_فلا_يقع_نداءٌ_بعده(): void
    {
        $d = $this->officer();
        $this->ok($d);
        $this->replies = [function () use ($d) {
            Mandates::withdraw($this->owner->fresh(), $d, 'توقفنا');

            return ['act' => 'read', 'skill' => 'hub_stock_cover', 'args' => []];
        }];
        $t = $this->given($d);
        Runner::tick();
        $this->assertSame(['blocked', 1], [$this->run1($t)->state, count($this->sent)]);
    }

    public function test_ينتهي_بيومه_وبجولاته_وبتغيّر_شروطه(): void
    {
        $d = $this->officer();
        $this->ok($d, ['rounds' => '1']);
        // أُسندتا معاً وفي تفويضه مكانٌ واحد. وبعد بلوغ الحدّ لا يُسند إليه أصلاً (مراجعة ٦ج)
        [$a, $b] = [$this->given($d), $this->given($d, 'ثانية')];
        Runner::tick();
        Runner::tick();
        $by = collect([$this->run1($a), $this->run1($b)])->keyBy('state');
        $this->assertEqualsCanonicalizing(['review', 'blocked'], $by->keys()->all());
        $this->assertStringContainsString('حدّ الجولات', (string) $by['blocked']->why);
        $this->assertStringContainsString('حدّ الجولات', (string) (Orders::give($this->lead->fresh(), $d, 'ثالثة')['why'] ?? ''));

        $this->ok($d, ['until' => '2026-12-31']);
        $this->assertTrue(Judge::of($d->id, Acts::DRAFT)->ok());
        $this->assertSame(1, AiMandate::query()->where('withdrawn_at', null)->count());
        $this->travel(1)->days();
        $this->assertStringContainsString('انتهى تفويضه', Judge::of($d->id, Acts::DRAFT)->why);

        $this->ok($d, ['until' => '2027-01-20']);
        AiDeployment::query()->whereKey($d->id)->update(['version_id' => Str::uuid()->toString()]);
        $this->assertStringContainsString('تغيّرت شروطه', (string) Mandates::whyNot($d->fresh()));
    }

    public function test_الجوالُ_يقرؤه_ويسحبه_المالكُ_وحدَه(): void
    {
        $d = $this->officer();
        $this->ok($d);
        $u = '/api/mobile/v1/ops/workforce/' . $d->id;
        $this->withHeaders($this->bearer($this->mobileLogin($this->boss->fresh())['access_token']));
        $this->getJson($u)->assertOk()->assertJsonPath('data.mandate.goal', self::GOAL)->assertJsonPath('data.mandate.can_write', false);
        $this->postJson($u . '/mandate/withdraw', ['why' => 'x'], ['Idempotency-Key' => 'k-mandate-01'])->assertForbidden();
        $this->withHeaders($this->bearer($this->mobileLogin($this->owner->fresh())['access_token']));
        $this->postJson($u . '/mandate/withdraw', ['why' => 'توقفنا'], ['Idempotency-Key' => 'k-mandate-02'])->assertOk()->assertJsonPath('data.mandate.goal', null);
        $this->assertNotNull(Mandates::whyNot($d->fresh()));
    }
}
