<?php

namespace Tests\Feature\Workforce;

use App\Models\AiBudget;
use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\AiVoice;
use App\Models\Decision;
use App\Models\DecisionOption;
use App\Models\Meeting;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Drafts;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Voices;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Insights\Decisions\Evidence;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Mobile\MatchesMobileSpec;

/** (E-019 وE-013) رأيُهم في قرارٍ وورقتُهم لاجتماع: القرارُ لا يتغيّر بها، ولا قراراً إلا بإنسان */
class VoicesTest extends DigitalCase
{
    use InteractsWithMobileAuth, MatchesMobileSpec;

    private const SEES = ['decisions' => ['v' => 1, 'a' => 1, 'e' => 1], 'meetings' => ['v' => 1, 'a' => 1, 'e' => 1], 'projects' => ['v' => 1]];

    private const OPINION = ['act' => 'draft', 'text' => "أرجّح فتح فرع المدينة [#1].\nيبقى أثر الموسم غير معروف.", 'followup' => null];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRole($this->lead, ['matrix' => self::RIGHTS + self::SEES]);
        $this->project = (string) \App\Models\Project::create(['name' => 'تشغيل', 'company_id' => $this->alpha->id, 'status' => 'نشط'])->id;
        $this->replies = array_fill(0, 12, self::OPINION);
    }

    private string $project;

    private function voice(string $name = 'سعد', array $x = []): AiDeployment
    {
        return $this->hired($x + ['name' => $name, 'skills' => ['hub_stock_cover', 'hub_decision_case', 'hub_meeting']]);
    }

    private function decision(array $x = []): Decision
    {
        $d = Decision::create($x + ['title' => 'فتح فرع في المدينة', 'reason' => 'الطلب هناك يزيد', 'date' => '2026-12-30', 'status' => 'لم يبدأ', 'company_id' => $this->alpha->id, 'owner_id' => $this->lead->id]);
        $this->actingAs($this->lead->fresh())->post(route('decisions.case', $d->id), ['do' => 'option', 'name' => 'نفتحه في مارس', 'gain' => '12000', 'worst' => '-3000', 'cash_need' => '8000', 'law' => 'clear'])->assertSessionHasNoErrors();
        Evidence::attach($this->lead->fresh(), 'decisions', $d, ['role' => 'supports', 'kind' => 'statement', 'statement' => 'قال مدير المبيعات إن الطلب يكفي']);

        return $d;
    }

    private function meeting(array $x = []): Meeting
    {
        return Meeting::create($x + ['title' => 'اجتماع المخزون', 'dt' => '2027-01-02 10:00', 'agenda' => 'نقص كريم الشمس', 'status' => 'مجدول', 'company_id' => $this->alpha->id]);
    }

    private function asks(\Illuminate\Database\Eloquent\Model $row, array $who, array $x = [], ?User $by = null): array
    {
        return Voices::ask($by ?? $this->lead->fresh(), $row->getTable(), $row, $x + ['employees' => $who, 'cap' => '1', 'project' => $this->project]);
    }

    /** @return array<string, string> */
    private function caseRows(): array
    {
        $out = [];
        foreach (['decisions', 'decision_rounds', 'decision_options', 'evidence_links', 'meetings'] as $t) $out[$t] = (string) json_encode(DB::table($t)->orderBy('id')->get());

        return $out;
    }

    public function test_القرارُ_قبل_الجلسة_وبعدها_كما_هو_وكلٌّ_يكتب_في_مهمّته_بسقفٍ_من_سقفها(): void
    {
        [$a, $b] = [$this->voice(), $this->voice('ليلى')];
        $d = $this->decision();
        $was = $this->caseRows();

        $r = $this->asks($d, [$a->id, $b->id], ['question' => 'وماذا عن رمضان؟']);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));
        Runner::tick();
        $this->assertSame(2, AiRun::query()->where('state', 'review')->count(), (string) AiRun::query()->orderBy('id')->pluck('why'));
        $this->assertSame([500000, 500000], AiBudget::query()->where('scope_type', 'order')->orderBy('id')->pluck('limit_micro')->map(fn ($m) => (int) $m)->all());
        $this->assertSame(1, AiVoice::query()->distinct()->count('session_id'));

        // ما أُرسل: القضيةُ كما كُتبت، بلا اسم القرار في عنوان المهمّة
        $sent = (string) json_encode($this->sent[0], JSON_UNESCAPED_UNICODE);
        foreach (['فتح فرع في المدينة', 'نفتحه في مارس', '12000', 'قال مدير المبيعات', 'وماذا عن رمضان'] as $w) $this->assertStringContainsString($w, $sent);
        foreach (Task::query()->whereNotNull('assignee_deployment_id')->orderBy('id')->get() as $t) {
            $this->assertStringNotContainsString('المدينة', $t->title . $t->description);
            $this->assertNull($t->decision_id);
        }

        $page = $this->actingAs($this->lead->fresh())->get(route('m.show', ['decisions', $d->id]))->assertOk()->assertSee('أرجّح فتح فرع المدينة')->assertSee('<mark>بلا مصدر</mark>', false);
        $page->assertSee('آراء استشارية');
        $run = AiRun::query()->orderBy('id')->firstOrFail();
        $this->assertTrue(Orders::accept($this->lead->fresh(), $run->load('deployment'))['ok']);
        $this->assertSame($was, $this->caseRows());
        $this->actingAs($this->lead->fresh())->get(route('m.show', ['tasks', $run->task_id]))->assertOk()->assertSee('رأي في قرار')->assertSee('فتح فرع في المدينة');
    }

    public function test_من_لا_يرى_القرارَ_أو_سببَه_لا_يقرأ_رأياً_فيه(): void
    {
        $a = $this->voice();
        $d = $this->decision();
        $this->asks($d, [$a->id]);
        Runner::tick();
        $r = AiRun::query()->with('deployment')->firstOrFail();
        $this->assertSame('review', $r->state, (string) $r->why);
        $this->assertTrue(Drafts::readable($this->lead->fresh(), $r));

        $same = $this->person('زميل', [$this->alpha->id], self::RIGHTS + self::SEES);
        $this->assertTrue(Drafts::readable($same, $r));
        $this->assertFalse(Drafts::readable($this->person('بلا قرارات', [$this->alpha->id]), $r));
        $this->assertNull(Voices::record($this->person('شركة أخرى', [$this->beta->id], self::RIGHTS + self::SEES), 'decisions', $d->id));
        $this->actingAs($this->person('شركة أخرى ٢', [$this->beta->id], self::RIGHTS + self::SEES))->post(route('ai.workforce.voices.ask', ['decisions', $d->id]), ['employees' => [$a->id], 'cap' => '1'])->assertNotFound();

        // حُجب عنه السبب، أو أُضيف دليلٌ لا يراه: ما بُني على المحجوب لا يُقرأ
        $same->role->forceFill(['field_rules' => ['decisions' => ['reason' => 'hide']]])->save();
        $blind = User::findOrFail($same->id);
        $this->assertFalse(Drafts::readable($blind, $r));
        $this->assertSame([], array_filter(array_column(array_column(Voices::of($blind, 'decisions', $d), 'run'), 'draft')));
    }

    public function test_دليلٌ_لا_يراه_القارئ_يحجب_الرأيَ_المبنيَّ_عليه(): void
    {
        $a = $this->voice('سعد', ['role' => 'sales_follower', 'skills' => ['hub_decision_case', 'hub_customers_stopped']]);
        $d = $this->decision();
        $c = \App\Models\Client::create(['name' => 'عميل سري', 'company_id' => $this->alpha->id]);
        Evidence::attach($this->lead->fresh(), 'decisions', $d, ['role' => 'supports', 'kind' => 'record', 'link' => '/m/clients/' . $c->id, 'statement' => 'يشتري هناك']);
        $this->asks($d, [$a->id]);
        Runner::tick();
        $r = AiRun::query()->with('deployment')->firstOrFail();
        $this->assertSame('review', $r->state, (string) $r->why);
        $this->assertTrue(Drafts::readable($this->lead->fresh(), $r));
        $this->assertStringContainsString('عميل سري', (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE));
        $this->assertTrue(Drafts::readable($this->person('يرى العملاء', [$this->alpha->id], self::RIGHTS + self::SEES), $r));
        $this->assertFalse(Drafts::readable($this->person('زميل', [$this->alpha->id], ['clients' => []] + self::RIGHTS + self::SEES), $r));
    }

    public function test_مسؤولٌ_لا_يرى_القرارَ_لا_يُقال_فيه_رأيٌ_بحقّه(): void
    {
        $a = $this->voice();
        $d = $this->decision();
        $this->assertTrue($this->asks($d, [$a->id])['ok']);
        $this->setRole($this->lead, ['field_rules' => ['decisions' => ['reason' => 'hide']]]);
        Runner::tick();
        $r = AiRun::query()->firstOrFail();
        $this->assertSame('blocked', $r->state);
        $this->assertStringContainsString('لا يقرأ الآن السجل', $r->why);
        $this->assertSame([], $this->sent);
    }

    public function test_لا_يُسأل_بلا_سقفٍ_ولا_مرّتين_ولا_من_لا_مهارةَ_له_ولا_عن_نافذ(): void
    {
        $a = $this->voice();
        $plain = $this->hired(['name' => 'بلا مهارة']);
        $d = $this->decision();
        $this->assertStringContainsString('سقف', $this->asks($d, [$a->id], ['cap' => ''])['why']);
        $this->assertStringContainsString('سقف', $this->asks($d, [$a->id], ['cap' => '-1'])['why']);
        $this->assertFalse($this->asks($d, [$plain->id])['ok']);
        $this->assertFalse($this->asks($d, [])['ok']);
        $this->assertStringContainsString('المشروع', $this->asks($d, [$a->id], ['project' => ''])['why']);
        $this->assertSame(0, AiRun::query()->count());
        $this->assertTrue($this->asks($d, [$a->id])['ok']);
        $this->assertStringContainsString('لم يُحسم', $this->asks($d, [$a->id])['why']);
        $this->assertSame(1, AiVoice::query()->count());

        $o = $this->decision(['title' => 'قرار آخر', 'company_id' => null]);
        $this->assertStringContainsString('حدد شركته', $this->asks($o, [$a->id], [], $this->owner->fresh())['why']);
        $in = $this->decision(['title' => 'قرار نافذ']);
        DB::table('decision_rounds')->where('decision_id', $in->id)->update(['state' => 'agreed']);
        $this->assertNotNull(DecisionCase::inForce($in->id));
        $this->assertStringContainsString('نافذ', $this->asks($in, [$a->id])['why']);
    }

    public function test_ورقتُه_لاجتماعٍ_ليست_قراراً_حتى_يقرّ_إنسانٌ_سطراً_منها(): void
    {
        $this->replies = [['act' => 'draft', 'text' => "المقترحات:\n- نطلب 88 وحدة هذا الأسبوع [#2].\n- نراجع المورد شهرياً.", 'followup' => null]];
        $a = $this->voice();
        $m = $this->meeting();
        $was = $this->caseRows();
        $this->assertTrue($this->asks($m, [$a->id])['ok']);
        Runner::tick();
        $r = AiRun::query()->with('deployment')->firstOrFail();
        $this->assertSame('review', $r->state, (string) $r->why);
        $this->assertTrue(Orders::accept($this->lead->fresh(), $r)['ok']);
        $this->assertSame(0, Decision::query()->count());   // قبولُ الورقة ليس قراراً
        $this->assertSame($was, $this->caseRows());

        $v = AiVoice::query()->firstOrFail();
        $line = Voices::of($this->lead->fresh(), 'meetings', $m)[0]['lines'];
        $this->assertSame(['نطلب 88 وحدة هذا الأسبوع.', 'نراجع المورد شهرياً.'], array_column($line, 'text'));
        $url = route('ai.workforce.voices.adopt', $v->id);

        // مكتبٌ يطلب المراجعة: لا يُقرّ منها شيءٌ قبلها
        $o = \App\Models\AiOffice::query()->forceCreate(['company_id' => $this->alpha->id, 'name' => 'المخازن', 'responsible_user_id' => $this->lead->id, 'state' => 'open', 'needs_review' => true]);
        $a->forceFill(['office_id' => $o->id])->save();
        AiRun::query()->whereKey($r->id)->update(['state' => 'review']);
        $this->assertSame([], Voices::of($this->lead->fresh(), 'meetings', $m)[0]['lines']);
        $this->assertStringContainsString('مراجعة', Voices::adopt($this->lead->fresh(), $v, $line[0]['key'])['why']);
        AiRun::query()->whereKey($r->id)->update(['state' => 'accepted']);
        $a->forceFill(['office_id' => null])->save();

        $reader = $this->person('قارئ', [$this->alpha->id], self::RIGHTS + ['meetings' => ['v' => 1], 'decisions' => ['v' => 1]]);
        $this->assertSame([], Voices::of($reader, 'meetings', $m)[0]['lines']);
        $this->actingAs($reader)->post($url, ['key' => $line[0]['key']])->assertForbidden();   // من لا ينشئ القرارات يُردّ قبل أن يُبحث عن الورقة
        $this->actingAs($this->person('بعيد', [$this->beta->id], self::RIGHTS + self::SEES))->post($url, ['key' => $line[0]['key']])->assertNotFound();
        $this->actingAs($this->lead->fresh())->post($url, ['key' => hash('sha256', 'نبيع الشركة')])->assertSessionHas('err');
        $this->assertSame(0, Decision::query()->count());

        $this->actingAs($this->lead->fresh())->post($url, ['key' => $line[0]['key']])->assertSessionHas('ok');
        $d = Decision::query()->firstOrFail();
        $this->assertSame([$line[0]['text'], $m->id, $this->lead->id, 'لم يبدأ'], [$d->title, $d->meeting_id, $d->owner_id, $d->status]);
        $this->assertStringContainsString('وأقرّه ' . $this->lead->name, $d->notes);
        $this->actingAs($this->lead->fresh())->post($url, ['key' => $line[0]['key']])->assertSessionHas('err');
        $this->assertSame(1, Decision::query()->count());
        $this->assertSame('مجدول', $m->fresh()->status);
        $this->actingAs($this->lead->fresh())->get(route('m.show', ['meetings', $m->id]))->assertOk()->assertSee('أُقرّ')->assertSee('أقرّه قراراً');
    }

    public function test_هويّةُ_الموظف_الرقميّ_لا_تقرّ_ولا_تسأل(): void
    {
        $a = $this->voice();
        $m = $this->meeting();
        $this->asks($m, [$a->id]);
        Runner::tick();
        $him = \App\Support\Ai\Workforce\Acting::identity($this->lead->fresh(), $this->alpha->id, ['hub_meeting', 'hub_decision_case']);
        $this->assertNotNull(Voices::mayNotAdopt($him));
        $this->assertFalse($this->asks($m, [$a->id], [], $him)['ok']);
    }

    public function test_الجوالُ_يقرأ_ويسأل_ويقرّ(): void
    {
        $a = $this->voice();
        $m = $this->meeting();
        $this->withHeaders($this->bearer($this->mobileLogin($this->lead->fresh())['access_token']));
        $u = '/api/mobile/v1/ops/workforce/voices/';
        $this->assertMatchesSpec('mobile.ops.workforce.voices', $this->getJson($u . 'meetings/' . $m->id))->assertJsonPath('data.who.0.id', $a->id)->assertJsonPath('data.voices', []);
        $this->postJson($u . 'meetings/' . $m->id, ['employees' => [$a->id], 'cap' => '1', 'project' => $this->project], ['Idempotency-Key' => 'k-voice-0001'])->assertOk()->assertJsonCount(1, 'data.voices');
        Runner::tick();
        $x = $this->assertMatchesSpec('mobile.ops.workforce.voices', $this->getJson($u . 'meetings/' . $m->id))->json('data.voices.0');
        $this->postJson($u . $x['id'] . '/adopt', ['key' => $x['lines'][0]['key']], ['Idempotency-Key' => 'k-voice-0002'])->assertOk()->assertJsonPath('data.voices.0.lines.0.adopted', true);
        $this->assertSame(1, Decision::query()->count());
        $this->getJson($u . 'decisions/' . $m->id)->assertNotFound();
    }

    /** مهاراتُهم ومعرفتُهم تُكتب على الويب: الهاتفُ يأخذ مسارَ كلٍّ منهما بالشركة نفسِها */
    public function test_المهاراتُ_تدلّ_على_صفحتَي_الويب(): void
    {
        $this->voice();
        $r = $this->assertMatchesSpec('mobile.ops.workforce.learning', $this->withHeaders($this->bearer($this->mobileLogin($this->lead->fresh())['access_token']))->getJson('/api/mobile/v1/ops/workforce/learning'));
        $co = (string) $r->json('data.company');
        $this->assertSame($this->alpha->id, $co);
        $this->assertSame(['/ai/workforce/skills?company=' . $co, '/ai/workforce/knowledge?company=' . $co], [$r->json('data.web_url'), $r->json('data.knowledge_web_url')]);
        $this->flushHeaders()->actingAs($this->lead);
        foreach (['web_url', 'knowledge_web_url'] as $k) $this->get((string) $r->json('data.' . $k))->assertOk();
    }
}
