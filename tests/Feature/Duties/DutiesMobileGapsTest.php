<?php

namespace Tests\Feature\Duties;

use App\Models\Attachment;
use App\Models\ContinuityExercise;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\Dependency;
use App\Models\Document;
use App\Models\EvidenceLink;
use App\Models\Policy;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Ask\Tools\DutiesLateTool;
use App\Support\Ai\Ask\Tools\RecoveryPlansTool;
use App\Support\Collaboration\Inbox;
use App\Support\Insights\CeoBoard;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyWatch;
use App\Support\Insights\Duties\RiskClosure;
use App\Support\Insights\Duties\Written;
use App\Support\Insights\ExpiryRadar;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Mobile\MatchesMobileSpec;
use Tests\TestCase;

/** الموعدُ المحجوبُ لا يُقال عنه «ملتزم»، والدليلُ يُسحب ويُسند سجلّاً من الهاتف، والمخاطرُ كلُّها تصل، والتمرينُ لا يُعرض حيث يُرفض */
class DutiesMobileGapsTest extends TestCase
{
    use DutiesFixture, InteractsWithMobileAuth, MatchesMobileSpec;

    private const B = '/api/mobile/v1/ops/';

    private const M = ['compliance' => ['v' => 1, 'e' => 1], 'obligations' => ['v' => 1, 'e' => 1], 'issues' => ['v' => 1, 'e' => 1], 'policies' => ['v' => 1, 'e' => 1], 'files' => ['v' => 1], 'contracts' => ['v' => 1],
        'deps' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    private function phone(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    private function web(User $u): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    /** @param array<string, array<string, string>> $rules @param array<string, array<string, int>>|null $matrix */
    private function masked(array $rules, ?array $matrix = null): User
    {
        return $this->person($matrix ?? self::M, [], ['field_rules' => $rules]);
    }

    /** @param array<string, mixed> $more */
    private function prove(string $module, $row, array $more): EvidenceLink
    {
        $this->web($this->owner)->post(route('compliance.proof', [$module, $row->id]), ['do' => 'file', 'file' => $this->paper()] + $more)->assertSessionHasNoErrors();

        return EvidenceLink::query()->where('record_id', $row->id)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
    }

    /** ثلاثةٌ: ملتزمٌ بدليله، ومتأخّرٌ مكتوبٌ «ملتزم»، ومعفى @return array<string, string> */
    private function three(): array
    {
        $ok = $this->duty(['title' => 'أ رخصةٌ سارية', 'due' => '2027-12-31', 'status' => 'ملتزم']);
        $this->prove('compliance', $ok, ['valid_until' => '2028-12-31']);
        $late = $this->duty(['title' => 'ب رخصةٌ فاتت', 'due' => '2027-03-01', 'every_months' => 12, 'status' => 'ملتزم']);
        $out = $this->duty(['title' => 'ج معفاة', 'due' => '2027-03-01', 'status' => 'معفى']);

        return ['ok' => $ok->id, 'late' => $late->id, 'closed' => $out->id];
    }

    // ── الموعدُ المحجوب ──

    public function test_من_حُجب_عنه_الموعدُ_لا_يُقال_له_ملتزمٌ_ولا_متأخّر(): void
    {
        $id = $this->three();
        foreach (['due', 'everyMonths'] as $field) {
            $h = $this->phone($this->masked(['compliance' => [$field => 'hide']]));
            $d = $h->getJson(self::B . 'compliance')->assertOk()->json('data');
            $by = collect($d['items'])->keyBy('id');
            foreach (['ok', 'late'] as $was) {
                $x = $by[$id[$was]];
                $this->assertSame(['withheld', 'لا يظهر لك', 'موعدُه محجوبٌ عنك', null, null, null, null, []], [$x['state'], $x['state_label'], $x['why'], $x['due'], $x['deadline'], $x['days'], $x['claim'], $x['notes']], $field . ': ' . $was);
            }
            $this->assertSame(['closed', null], [$by[$id['closed']]['state'], $by[$id['closed']]['due']]);
            $this->assertSame([0, 0, 2, 1], [$d['counts']['ok'], $d['counts']['late'], $d['counts']['withheld'], $d['counts']['closed']]);
            $this->assertContains('withheld', array_column($d['states'], 'key'));
            $this->assertSame(['many'], array_column($d['week'], 'kind'), 'ما فات يُسمّى لمن حُجب عنه موعدُه');
            $this->assertSame(['withheld', false], [$d['week'][0]['state'], $d['week'][0]['do']]);
            $h->getJson(self::B . 'compliance?state=withheld')->assertOk()->assertJsonPath('data.count', 2);
            $h->getJson(self::B . 'compliance?state=ok')->assertOk()->assertJsonPath('data.count', 0);
            foreach (['ok', 'late'] as $was) $h->getJson(self::B . 'compliance/compliance/' . $id[$was])->assertOk()->assertJsonPath('data.duty.state', 'withheld')->assertJsonPath('data.duty.claim', null);
        }
    }

    public function test_والويبُ_والمساعدُ_يقولان_القولَ_نفسَه(): void
    {
        $id = $this->three();
        $u = $this->masked(['compliance' => ['due' => 'hide']]);
        $w = $this->web($u);
        $w->get(route('compliance.board', ['tab' => 'duties']))->assertOk()->assertSee('لا يظهر لك 2')->assertDontSee('ملتزم')->assertDontSee('متأخر');
        $week = $w->get(route('compliance.board'))->assertOk()->assertSee('موعدُها محجوبٌ عنك')->assertDontSee('لا شيءَ متأخّرٌ')->viewData('s')['week'];
        $this->assertSame([['many', 'withheld', null]], array_map(fn (array $x) => [$x['kind'], $x['state'], $x['do']], $week));
        $w->get(route('m.show', ['compliance', $id['ok']]))->assertOk()->assertSee('لا يظهر لك.')->assertDontSee('دليلُه سارٍ');
        foreach (['face', 'table'] as $shape) $w->get(route('m.index', ['compliance', 'shape' => $shape]))->assertOk()->assertSee('لا يظهر لك');

        $said = (new DutiesLateTool())->run($u, []);
        $this->assertSame([], $said->rows);
        $this->assertStringContainsString('لا يُعرف حالُ 2', $said->note);
        $n = collect($said->measured)->pluck('value', 'label');
        $this->assertSame(['0', '0', '2'], [$n['عددُ الالتزامات: ملتزم'], $n['عددُ الالتزامات: متأخر'], $n['عددُ الالتزامات: لا يظهر لك']]);
        $this->assertSame([false, false], array_column((new DutiesLateTool())->run($u, ['state' => 'withheld'])->rows, 'has_owner'));
        $blind = $this->masked(['compliance' => ['ownerId' => 'hide']]);
        $this->assertSame([null], array_column((new DutiesLateTool())->run($blind, ['state' => 'late'])->rows, 'has_owner'), 'مسؤولٌ محجوبٌ يُقال عنه «بلا مسؤول»');
        $sees = (new DutiesLateTool())->run($this->person(self::M), []);
        $this->assertStringNotContainsString('لا يُعرف حالُ', $sees->note);
        $this->assertNotContains('عددُ الالتزامات: لا يظهر لك', array_column($sees->measured, 'label'));
    }

    public function test_ولوحةُ_المالك_والرادارُ_والواردُ_والقانونيّةُ_لا_تعدّ_ما_لا_يراه(): void
    {
        $u = $this->masked(['compliance' => ['due' => 'hide'], 'obligations' => ['everyMonths' => 'hide']]);
        $this->duty(['title' => 'ب فات', 'due' => '2027-03-02', 'owner_id' => $u->id]);
        $c = Contract::create(['title' => 'عقد', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري']);
        $of = fn (string $title) => ContractObligation::create(['title' => $title, 'contract_id' => $c->id, 'company_id' => $this->co->id, 'due' => '2027-03-03', 'every_months' => 3, 'status' => 'قائم', 'owner_id' => $u->id]);
        [$met, $late] = [$of('ج ثبت'), $of('د فات')];
        $this->prove('obligations', $met, ['issued_at' => '2027-03-01']);
        $this->web($u);
        cache()->flush();
        $this->assertSame([], array_values(array_filter(array_column(CeoBoard::governance(), 'label'), fn (string $x) => str_contains($x, 'متأخرة'))), 'لوحةُ المالك تعدّ متأخّراً ما حُجب موعدُه');
        $this->assertSame([], array_values(array_filter(ExpiryRadar::scan(true, $u), fn (array $i) => in_array($i['module'], ['compliance', 'obligations'], true))));
        $in = collect(Inbox::items($u))->whereIn('kind', ['compliance', 'obligation'])->pluck('why', 'title')->sortKeys()->all();
        // وما ثبت بدليله لا يعود مطلوباً منه ولا مستحقّاً في الشاشة القانونيّة لأنّ دوريّتَه محجوبة: حُكم به ولم يُقل
        $this->assertSame(['د فات' => 'لا يظهر لك: موعدُه محجوبٌ عنك'], $in);
        $legal = $this->get(route('legal'))->assertOk();
        $this->assertSame([1, [$late->id]], [$legal->viewData('obligationsN'), $legal->viewData('obligations')->pluck('id')->all()]);
    }

    public function test_وللقراءة_فقط_وللمالك_تبقى_كما_هي(): void
    {
        $id = $this->three();
        foreach ([$this->owner, $this->masked(['compliance' => ['due' => 'ro', 'everyMonths' => 'ro']])] as $u) {
            $d = $this->phone($u)->getJson(self::B . 'compliance')->assertOk()->json('data');
            $this->assertSame([1, 1, 0], [$d['counts']['ok'], $d['counts']['late'], $d['counts']['withheld']]);
            $this->assertSame(['ok', 'late', 'closed'], array_map(fn (string $k) => collect($d['items'])->firstWhere('id', $id[$k])['state'], ['ok', 'late', 'closed']));
            $this->assertSame([$id['late'], null, true], [$d['week'][0]['id'], $d['week'][0]['state'], $d['week'][0]['do']]);
        }
        $this->phone($this->person(self::M, [$this->other->id]))->getJson(self::B . 'compliance/compliance/' . $id['ok'])->assertNotFound();
    }

    // ── المسؤول ──

    public function test_المسؤولُ_باسمه_والمحجوبُ_غيرُ_من_لم_يُعيَّن(): void
    {
        $who = $this->person(['compliance' => ['v' => 1]]);
        $his = $this->duty(['title' => 'أ لها صاحب', 'owner_id' => $who->id]);
        $none = $this->duty(['title' => 'ب بلا صاحب']);
        $risk = $this->risk(['assignee_id' => $who->id]);
        $see = function (User $u) use ($his, $none, $risk): array {
            $h = $this->phone($u);
            $d = $h->getJson(self::B . 'compliance')->assertOk()->json('data');
            $one = fn (string $m, string $id, string $k) => $h->getJson(self::B . "compliance/{$m}/{$id}")->assertOk()->json('data.' . $k);
            $of = fn (array $x) => [$x['owner'], $x['owner_hidden'], $x['owner_id']];
            $list = array_map(fn (string $id) => $of(collect($d['items'])->firstWhere('id', $id)), [$his->id, $none->id]);
            $this->assertSame($list, [$of($one('compliance', $his->id, 'duty')), $of($one('compliance', $none->id, 'duty'))]);
            $this->assertSame($of($d['risks'][0]), $of($one('issues', $risk->id, 'risk')));

            return [...$list, $of($d['risks'][0])];
        };
        $his3 = [$who->name, false, $who->id];
        $this->assertSame([$his3, [null, false, null], $his3], $see($this->person(self::M)));
        $dark = $this->masked(['compliance' => ['ownerId' => 'hide'], 'issues' => ['assigneeId' => 'hide']]);
        $this->assertSame(array_fill(0, 3, [null, true, null]), $see($dark));
        $w = $this->web($dark);
        foreach (['duties', 'risks'] as $tab) $w->get(route('compliance.board', ['tab' => $tab]))->assertOk()->assertSee('لا يظهر لك')->assertDontSee('بلا مسؤول')->assertDontSee($who->name);
        $this->web($this->person(self::M))->get(route('compliance.board', ['tab' => 'duties']))->assertSee('بلا مسؤول')->assertSee($who->name);
    }

    // ── الدليل ──

    public function test_الدليلُ_يُفتح_ملفُّه_ويُسحب_من_الهاتف(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $e = $this->prove('compliance', $d, ['valid_until' => '2028-12-31']);
        $one = self::B . 'compliance/compliance/' . $d->id;
        $out = $one . '/evidence/' . $e->id . '/withdraw';

        $adds = $this->phone($this->person(['compliance' => ['v' => 1, 'attach' => 1]]));
        $adds->getJson($one)->assertOk()->assertJsonPath('data.can_attach', true)->assertJsonPath('data.evidence.0.can_withdraw', false);
        $adds->postJson($out)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->phone($this->person(['compliance' => ['v' => 1]]))->postJson($out)->assertForbidden();
        $this->phone($this->person(self::M, [$this->other->id]))->postJson($out)->assertNotFound();
        $this->assertNull($e->fresh()->withdrawn_at);

        $h = $this->phone($this->person(self::M));
        $r = $h->getJson($one)->assertOk()->assertJsonPath('data.evidence.0.can_withdraw', true)->assertJsonPath('data.evidence.0.record', null)->json('data');
        $this->assertSame(hub_upload_cap()['bytes'], $r['upload_max_bytes']);
        $file = $r['evidence'][0]['attachment'];
        $this->assertSame([(string) $e->source_id, 'رخصة.pdf', true], [$file['id'], $file['original_name'], $file['can']['download']]);
        $h->get('/api/mobile/v1/files/' . $file['id'] . '/download')->assertOk();
        foreach ([1, 2] as $x) $h->postJson($out, [], ['Idempotency-Key' => 'w-1'])->assertOk()->assertJsonPath('data.evidence', [])->assertJsonPath('data.duty.state', 'none');
        $h->postJson($out)->assertNotFound();
        $this->assertNotNull($e->fresh()->withdrawn_at);
        $this->assertSame(1, Attachment::count(), 'السحبُ حذف الملفَّ من مرفقات السجلّ');
    }

    public function test_دليلٌ_لا_يُرى_لا_يُسمّى_ولا_يُسحب_وآخرُ_دليلِ_خطرٍ_مغلقٍ_يبقى(): void
    {
        $c = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري', 'date_end' => '2028-06-30']);
        $d = $this->duty(['due' => '2027-12-31']);
        $this->web($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'link', 'link' => route('m.show', ['contracts', $c->id])])->assertSessionHasNoErrors();
        $e = EvidenceLink::sole();
        $blind = $this->phone($this->person(['compliance' => ['v' => 1, 'e' => 1]]));
        $blind->getJson(self::B . 'compliance/compliance/' . $d->id)->assertOk()->assertJsonPath('data.evidence', [])->assertJsonPath('data.evidence_withheld', true)->assertDontSee('عقدُ الصيانة');
        $blind->postJson(self::B . "compliance/compliance/{$d->id}/evidence/{$e->id}/withdraw")->assertNotFound();
        $this->assertNull($e->fresh()->withdrawn_at);

        $i = $this->risk();
        $proof = $this->prove('issues', $i, ['issued_at' => '2027-03-01']);
        $i->update(['status' => RiskClosure::CLOSED[0]]);
        $h = $this->phone($this->person(self::M));
        $h->postJson(self::B . "compliance/issues/{$i->id}/evidence/{$proof->id}/withdraw")->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('message', 'الخطرُ مغلقٌ بهذا الدليل. أسنِد بديلاً عنه أو أعد فتحَ الخطر، ثم اسحبه.');
        $this->assertNull($proof->fresh()->withdrawn_at);
    }

    public function test_سجلٌّ_يُسند_دليلاً_من_الهاتف_بتاريخه(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $one = self::B . 'compliance/compliance/' . $d->id;
        $f = Document::create(['name' => 'شهادةُ الدفاع المدني', 'company_id' => $this->co->id]);
        $h = $this->phone($this->person(self::M));
        $may = $h->getJson($one)->assertOk()->json('data.linkable');
        $this->assertSame(['contracts', 'files'], collect($may)->pluck('key')->sort()->values()->all(), 'ما يُثبت ممّا يراه هذا القارئ وحدَه');
        $body = ['link' => 'm/files/' . $f->id, 'seen_on' => '2027-02-01'];
        foreach ([1, 2] as $x) {
            $r = $h->postJson($one . '/evidence/link', $body, ['Idempotency-Key' => 'l-1'])->assertCreated()->json('data');
            $this->assertSame([['module' => 'files', 'id' => $f->id], null, '2027-02-01', null], [$r['evidence'][0]['record'], $r['evidence'][0]['attachment'], $r['evidence'][0]['dated'], $r['evidence'][0]['stale']]);
        }
        $this->assertSame(1, EvidenceLink::count());

        $far = Contract::create(['title' => 'عقدُ التلّ', 'type' => 'توريد', 'company_id' => $this->other->id, 'status' => 'ساري']);
        $t = Task::create(['title' => 'جدّد', 'company_id' => $this->co->id, 'status' => 'منجزة']);
        foreach (['m/contracts/' . $far->id, 'm/tasks/' . $t->id, 'm/files/' . $f->id . 'x', ''] as $bad) $h->postJson($one . '/evidence/link', ['link' => $bad])->assertStatus(422);
        $this->assertSame(1, EvidenceLink::count());
        $risk = $this->risk();
        $this->assertContains('tasks', $h->getJson(self::B . 'compliance/issues/' . $risk->id)->assertOk()->json('data.linkable.*.key'), 'عملٌ تمّ يُثبت زوالَ خطر');

        // ونموذجُ الويب يكتب التاريخَ نفسَه: كان يضيع فيبقى الدليلُ «بلا تاريخ»
        $on = $this->duty(['due' => '2027-12-31']);
        $this->web($this->owner)->post(route('compliance.proof', ['compliance', $on->id]), ['do' => 'link', 'link' => route('m.show', ['files', $f->id]), 'seen_on' => '2027-02-01'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-01', EvidenceLink::where('record_id', $on->id)->sole()->seen_on?->toDateString());

        $reads = $this->phone($this->person(['compliance' => ['v' => 1], 'files' => ['v' => 1]]));
        $reads->getJson($one)->assertOk()->assertJsonPath('data.linkable', []);
        $reads->postJson($one . '/evidence/link', $body)->assertForbidden();
        $this->phone($this->person(self::M, [$this->other->id]))->postJson($one . '/evidence/link', $body)->assertNotFound();
    }

    // ── الأسبوعُ والمخاطر ──

    public function test_بندُ_الأسبوع_يقول_أيملكه_القارئ_والجامعُ_يحمل_مرشحَه(): void
    {
        $this->duty(['title' => 'فاتت', 'due' => '2027-03-01']);
        foreach (['أ', 'ب'] as $x) $this->duty(['title' => 'بلا دليل ' . $x, 'due' => '2027-12-31']);
        $this->duty(['title' => 'بلا موعد', 'due' => null]);
        $edits = $this->phone($this->person(self::M));
        $w = $edits->getJson(self::B . 'compliance')->assertOk()->json('data.week');
        $this->assertSame([['duty', null, true], ['many', 'none', true], ['many', 'unknown', true]], array_map(fn (array $x) => [$x['kind'], $x['state'], $x['do']], $w));
        foreach (['none' => 2, 'unknown' => 1] as $state => $n) $edits->getJson(self::B . 'compliance?state=' . $state)->assertOk()->assertJsonPath('data.count', $n);
        $this->assertSame([false, false, false], $this->phone($this->person(['compliance' => ['v' => 1]]))->getJson(self::B . 'compliance')->assertOk()->json('data.week.*.do'));
    }

    public function test_المخاطرُ_بصفحاتٍ_والمغلقةُ_بلا_دليلٍ_تُقال(): void
    {
        foreach (range(1, 53) as $n) $this->risk(['title' => sprintf('خطر %02d', $n)]);
        $gone = $this->risk(['title' => 'أُغلق بلا دليل']);
        DB::table('issues')->where('id', $gone->id)->update(['status' => RiskClosure::CLOSED[0]]);
        $h = $this->phone($this->person(self::M));
        $d = $h->getJson(self::B . 'compliance')->assertOk()->json('data');
        $this->assertSame([50, 53, 1, [['id' => $gone->id, 'title' => 'أُغلق بلا دليل']]], [count($d['risks']), $d['risks_count'], $d['closed_unproven_count'], $d['closed_unproven']]);

        $two = $h->getJson(self::B . 'compliance/risks?page=2&company=' . $this->co->id)->assertOk();
        $this->assertSame([3, 53, 2, 2], [count($two->json('data')), $two->json('total'), $two->json('page'), $two->json('last_page')]);
        foreach (['page' => 2, 'per' => 50, 'total' => 53, 'last_page' => 2, 'has_more' => false] as $k => $v) $two->assertJsonPath('meta.' . $k, $v);
        $h->getJson(self::B . 'compliance/risks')->assertOk()->assertJsonPath('meta.has_more', true)->assertJsonPath('data', $d['risks']);
        $this->assertSame(53, collect($d['risks'])->merge($two->json('data'))->pluck('id')->unique()->count());
        $h->getJson(self::B . 'compliance/risks?page=99999999999999999999')->assertOk()->assertJsonPath('data', []);
        $h->getJson(self::B . 'compliance?page=99999999999999999999')->assertOk()->assertJsonPath('data.items', []);

        // والمغلقُ يُفتح بحكمه: ما ينقصه، ثم بدليله
        $h->getJson(self::B . 'compliance/issues/' . $gone->id)->assertOk()->assertJsonPath('data.risk.closed', true)->assertJsonPath('data.risk.needs', 'مغلقٌ بلا دليلٍ قائم. أسنِد دليلَه أو أعد فتحَه')->assertJsonPath('data.risk.late', false);
        $h->getJson(self::B . 'compliance/issues/' . $d['risks'][0]['id'])->assertOk()->assertJsonPath('data.risk.closed', false);

        $dark = $this->phone($this->masked(['issues' => ['status' => 'hide', 'title' => 'hide']]));
        $dark->getJson(self::B . 'compliance')->assertOk()->assertJsonPath('data.closed_unproven', [])->assertJsonPath('data.closed_unproven_count', 0);
        $dark->getJson(self::B . 'compliance/issues/' . $gone->id)->assertOk()->assertJsonPath('data.risk.closed', null)->assertDontSee('أُغلق بلا دليل')->assertDontSee('مغلقٌ بلا دليلٍ');
        $this->phone($this->person(['compliance' => ['v' => 1]]))->getJson(self::B . 'compliance/risks')->assertForbidden();
        $far = $this->phone($this->person(self::M, [$this->other->id]));
        $far->getJson(self::B . 'compliance/risks')->assertForbidden();
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->other->id, true, 'س');
        $far->getJson(self::B . 'compliance/risks')->assertOk()->assertJsonPath('total', 0);
        $far->getJson(self::B . 'compliance/risks?company=' . $this->co->id)->assertNotFound();
    }

    /** قسمٌ يُعلنه `sections` ولا يصل منه شيء */
    public function test_وإجراءاتُ_العمل_تصل_كما_على_الويب(): void
    {
        $u = $this->person(self::M);
        $live = $this->plan(['title' => 'أ إجراءُ الصرف', 'owner_id' => $u->id, 'review_date' => '2027-01-01'], Written::PROCEDURE);
        $this->approved($live, $u);
        Written::write($u, $live, ['body' => 'خطواتٌ أدقّ', 'seen' => null]);
        Written::send($u, $live);
        $this->plan(['title' => 'ب إجراءُ الاستلام'], Written::PROCEDURE);
        $h = $this->phone($u);
        $d = $this->assertMatchesSpec('mobile.ops.compliance', $h->getJson(self::B . 'compliance')->assertOk())->json('data');
        $this->assertContains('procedures', $d['sections']);
        $this->assertSame(2, $d['procedures_count']);
        $of = fn (array $x) => [$x['title'], $x['owner'], $x['owner_hidden'], $x['version'], $x['approved_on'], $x['waiting'], $x['review'], $x['review_late'], $x['claimed']];
        $this->assertSame([['أ إجراءُ الصرف', $u->name, false, 1, '2027-03-10', true, '2027-01-01', true, false], ['ب إجراءُ الاستلام', null, false, null, null, false, null, false, false]], array_map($of, $d['procedures']));

        $dark = $this->phone($this->masked(['policies' => ['title' => 'hide', 'ownerId' => 'hide', 'reviewDate' => 'hide']]))->getJson(self::B . 'compliance')->assertOk()->assertDontSee('إجراءُ الصرف')->json('data.procedures.0');
        $this->assertSame(['إجراءٌ عنوانُه محجوبٌ عنك', null, true, 1, '2027-03-10', true, null, false, false], $of($dark));
        $this->phone($this->person(['compliance' => ['v' => 1]]))->getJson(self::B . 'compliance')->assertOk()->assertJsonPath('data.procedures', [])->assertJsonPath('data.procedures_count', 0);
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->other->id, true, 'س');
        $this->phone($this->person(self::M, [$this->other->id]))->getJson(self::B . 'compliance')->assertOk()->assertJsonPath('data.procedures', []);
    }

    // ── الاستمرارية ──

    /** @return array{0: Policy, 1: string} خطّةٌ تعافيها أربعُ ساعاتٍ على اعتماديّةٍ تعافيها ثمان */
    private function tried(): array
    {
        $shop = Project::create(['name' => 'المتجر', 'company_id' => $this->co->id]);
        $dep = Dependency::create(['title' => 'بوّابةُ الدفع', 'dep_name' => 'بوّابة', 'project_id' => $shop->id, 'rto_hours' => 8]);
        $p = $this->plan(['title' => 'خطّةُ المتجر']);
        $this->approved($p, $this->person(self::M), ['deps' => [$dep->id]]);
        ContinuityExercise::create(['policy_id' => $p->id, 'company_id' => $this->co->id, 'version_number' => 1, 'day' => '2027-03-10', 'kind' => 'full', 'outcome' => 'partly', 'took_minutes' => 400, 'found' => 'تأخّر المورّد', 'recorded_by' => $this->owner->id]);

        return [$p, $dep->id];
    }

    public function test_زمنُ_التعافي_المحجوبُ_لا_يُقاس_به(): void
    {
        [$p, $dep] = $this->tried();
        $h = $this->phone($this->person(self::M));
        $h->getJson(self::B . 'continuity')->assertOk()->assertJsonPath('data.items.0.last.in_time', false)->assertJsonPath('data.items.0.deps.0.id', $dep)->assertJsonPath('data.items.0.deps.0.slower', true)->assertJsonPath('data.items.0.slower', 1);

        $dark = $this->masked(['policies' => ['body' => 'hide']]);
        $h = $this->phone($dark);
        foreach ([$h->getJson(self::B . 'continuity')->assertOk()->json('data.items.0'), $h->getJson(self::B . 'continuity/' . $p->id)->assertOk()->json('data.plan')] as $x) {
            $this->assertSame([null, null, null, null], [$x['rto_hours'], $x['last']['in_time'], $x['deps'][0]['slower'], $x['slower']]);
        }
        $this->assertNull((new RecoveryPlansTool())->run($dark, [])->rows[0]['slower_dependencies']);
        $this->web($dark)->get(route('compliance.board', ['tab' => 'plans']))->assertOk()->assertSee('خطّةُ المتجر')->assertDontSee('أبطأ من الخطّة');

        // وزمنُ الاعتماديّة وحدَه محجوباً: لا يُعرف أهي أبطأ
        $h = $this->phone($this->masked(['deps' => ['rtoHours' => 'hide']]));
        $h->getJson(self::B . 'continuity')->assertOk()->assertJsonPath('data.items.0.rto_hours', 4)->assertJsonPath('data.items.0.deps.0.slower', null)->assertJsonPath('data.items.0.slower', null)->assertJsonPath('data.items.0.last.in_time', false);
    }

    public function test_عنوانُ_الخطّة_والإجراء_المحجوبُ_لا_يُقرأ_من_القوائم(): void
    {
        [$p] = $this->tried();
        $p->update(['owner_id' => $this->owner->id]);
        ContinuityExercise::query()->update(['outcome' => 'failed']);
        // «سارية» كُتبت قبل التفعيل
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'س');
        $this->plan(['title' => 'إجراءُ الصرف', 'status' => 'سارية', 'owner_id' => $this->owner->id, 'review_date' => '2027-01-01'], Written::PROCEDURE);
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, true, 'س');
        $u = $this->masked(['policies' => ['title' => 'hide', 'ownerId' => 'hide', 'reviewDate' => 'hide']]);
        // ومن حُجبت عنه حالتُها لا يُفتح له القسم: وجودُها فيه يقولها
        $this->phone($this->masked(['policies' => ['status' => 'hide']]))->getJson(self::B . 'continuity')->assertForbidden();
        $h = $this->phone($u);
        $h->getJson(self::B . 'continuity')->assertOk()->assertJsonPath('data.items.0.title', 'خطّةٌ عنوانُها محجوبٌ عنك');
        $h->getJson(self::B . 'continuity/' . $p->id)->assertOk()->assertJsonPath('data.plan.title', 'خطّةٌ عنوانُها محجوبٌ عنك');
        $week = $h->getJson(self::B . 'compliance')->assertOk()->json('data.week');
        $this->assertSame([['plan', 'خطّةٌ عنوانُها محجوبٌ عنك', null]], array_map(fn (array $w) => [$w['kind'], $w['title'], $w['owner']], $week));
        $w = $this->web($u);
        $w->get(route('compliance.board', ['tab' => 'procedures']))->assertOk()->assertSee('إجراءٌ عنوانُه محجوبٌ عنك')->assertSee('لا يظهر لك')->assertDontSee('إجراءُ الصرف')->assertDontSee('2027-01-01');
        $w->get(route('compliance.board', ['tab' => 'plans']))->assertOk()->assertDontSee('خطّةُ المتجر');
        $this->web($this->person(self::M))->get(route('compliance.board', ['tab' => 'procedures']))->assertOk()->assertSee('إجراءُ الصرف')->assertSee('2027-01-01')->assertSee('مكتوبٌ «سارية»');
    }

    public function test_التمرينُ_لا_يُعرض_حيث_يُرفض_كلُّ_يوم(): void
    {
        $u = $this->person(self::M);
        $p = $this->plan();
        $h = $this->phone($u);
        $to = self::B . 'continuity/' . $p->id;
        $h->getJson($to)->assertOk()->assertJsonPath('data.can_record', false)->assertJsonPath('data.record_from', null)->assertJsonPath('data.can_open_task', false)->assertJsonPath('data.assignees', []);
        $body = ['day' => '2027-03-10', 'kind' => 'tabletop', 'outcome' => 'passed'];
        $h->postJson($to . '/exercises', $body)->assertStatus(422)->assertJsonPath('message', 'لم تكن للخطّة نسخةٌ معتمدةٌ في ذلك اليوم.');

        $this->approved($p, $u);
        $h = $this->phone($u);
        $h->getJson($to)->assertOk()->assertJsonPath('data.can_record', true)->assertJsonPath('data.record_from', '2027-03-10')->assertJsonPath('data.can_open_task', true);
        $h->postJson($to . '/exercises', ['day' => '2027-03-09'] + $body)->assertStatus(422);
        $h->postJson($to . '/exercises', $body)->assertCreated();
        $this->phone($this->person(['policies' => ['v' => 1]]))->getJson($to)->assertOk()->assertJsonPath('data.can_record', false)->assertJsonPath('data.record_from', '2027-03-10');
        $this->web($u)->get(route('m.show', ['policies', $p->id]))->assertOk()->assertSee('min="2027-03-10"', false);
    }

    // ── المواصفةُ والرسائل ──

    public function test_الردودُ_كما_تصفها_المواصفة(): void
    {
        $id = $this->three();
        $c = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري', 'date_end' => '2028-06-30']);
        $this->web($this->owner)->post(route('compliance.proof', ['compliance', $id['ok']]), ['do' => 'link', 'link' => route('m.show', ['contracts', $c->id])])->assertSessionHasNoErrors();
        $risk = $this->risk(['exposure' => '1200.500', 'exposure_cur' => 'د.ك']);
        $gone = $this->risk(['title' => 'أُغلق']);
        DB::table('issues')->where('id', $gone->id)->update(['status' => RiskClosure::CLOSED[0]]);
        [$p] = $this->tried();
        (new DutyWatch())->check($this->co->id);
        $dark = $this->masked(['compliance' => ['due' => 'hide', 'ownerId' => 'hide', 'status' => 'hide', 'kind' => 'hide', 'title' => 'hide'], 'issues' => ['assigneeId' => 'hide', 'exposure' => 'hide', 'likelihood' => 'hide', 'status' => 'hide'],
            'policies' => ['body' => 'hide'], 'deps' => ['rtoHours' => 'hide', 'title' => 'hide']]);
        $reads = $this->person(['compliance' => ['v' => 1], 'issues' => ['v' => 1], 'policies' => ['v' => 1]]);
        foreach ([$dark, $reads, $this->person(self::M)] as $u) {
            $h = $this->phone($u);
            $this->assertMatchesSpec('mobile.ops.compliance', $h->getJson(self::B . 'compliance')->assertOk());
            $this->assertMatchesSpec('mobile.ops.compliance.risks', $h->getJson(self::B . 'compliance/risks')->assertOk());
            foreach ([['compliance', $id['ok']], ['compliance', $id['late']], ['issues', $risk->id], ['issues', $gone->id]] as [$m, $x]) $this->assertMatchesSpec('mobile.ops.compliance.record', $h->getJson(self::B . "compliance/{$m}/{$x}")->assertOk());
            $this->assertMatchesSpec('mobile.ops.continuity', $h->getJson(self::B . 'continuity')->assertOk());
            $this->assertMatchesSpec('mobile.ops.continuity.show', $h->getJson(self::B . 'continuity/' . $p->id)->assertOk());
        }
        $one = self::B . 'compliance/compliance/' . $id['late'];
        $e = $this->assertMatchesSpec('mobile.ops.compliance.evidence', $h->post($one . '/evidence', ['file' => $this->paper(), 'issued_at' => '2027-03-01'], ['Accept' => 'application/json'])->assertCreated())->json('data.evidence.0.id');
        $this->assertMatchesSpec('mobile.ops.compliance.evidence_withdraw', $h->postJson("{$one}/evidence/{$e}/withdraw")->assertOk());
        $this->assertMatchesSpec('mobile.ops.compliance.evidence_link', $h->postJson($one . '/evidence/link', ['link' => 'm/contracts/' . $c->id])->assertCreated());
        $this->assertMatchesSpec('mobile.ops.continuity.exercise', $h->postJson(self::B . 'continuity/' . $p->id . '/exercises', ['day' => '2027-03-10', 'kind' => 'full', 'outcome' => 'failed', 'found' => 'لا كهرباء', 'open_task' => true])->assertCreated());
        $co = ['company' => $this->co->id];
        $this->assertMatchesSpec('mobile.ops.duties.followup', $h->postJson(self::B . 'compliance/followup', $co)->assertCreated());
        $this->assertMatchesSpec('mobile.ops.duties.followup', $h->postJson(self::B . 'compliance/followup', $co)->assertOk());
    }

    /** @return list<string> الرسالةُ وما تحتها */
    private function said(TestResponse $r): array
    {
        $r->assertStatus(422);

        return array_values(array_filter([$r->json('message'), ...collect($r->json('details'))->flatten()->all()], 'is_string'));
    }

    public function test_رسائلُ_الرفض_بالعربية_كلُّها(): void
    {
        $u = $this->person(self::M);
        $d = $this->duty();
        $p = $this->plan();
        $this->approved($p, $u);
        $h = $this->phone($u);
        $one = self::B . 'compliance/compliance/' . $d->id;
        $far = '2031-01-01';
        $says = [
            ...$this->said($h->postJson($one . '/evidence', ['issued_at' => $far, 'valid_until' => 'x', 'next_due' => '2020-01-01', 'note' => ['x']])),
            ...$this->said($h->postJson($one . '/evidence/link', ['seen_on' => $far, 'valid_until' => 'x'])),
            ...$this->said($h->postJson(self::B . 'continuity/' . $p->id . '/exercises', ['day' => 'x', 'took_minutes' => 'x', 'found' => ['x'], 'open_task' => 'x', 'assignee_id' => 'x', 'task_due' => '2020-01-01'])),
            ...$this->said($h->postJson(self::B . 'continuity/' . $p->id . '/exercises', ['day' => $far, 'kind' => 'x', 'outcome' => 'x'])),
            ...$this->said($h->postJson(self::B . 'compliance/followup', ['company' => $this->co->id, 'title' => ['x'], 'assignee_id' => 'x', 'due' => '2020-01-01'])),
            ...$this->said($h->postJson(self::B . 'compliance/followup/reject', ['company' => $this->co->id])),
        ];
        $this->assertSame([], array_values(preg_grep('/[A-Za-z]{2,}/', $says)), implode("\n", $says));
        $this->assertGreaterThan(20, count($says));
    }
}
