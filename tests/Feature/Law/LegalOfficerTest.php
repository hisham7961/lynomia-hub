<?php

namespace Tests\Feature\Law;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\ComplianceFiling;
use App\Models\LawRuleVersion;
use App\Models\LegalEntityGrant;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Workforce\Acting;
use App\Support\Ai\Workforce\Acts;
use App\Support\Ai\Workforce\Drafts;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Roles;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Law\Rules\RuleWords;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\Http;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مسؤولُ المتابعة القانونية (E-067): دورٌ في القوى الرقمية القائمة، يُعدّ لإنسانٍ ولا يقدّم ولا يوقّع ولا يعتمد ولا يغيّر قاعدة */
class LegalOfficerTest extends AskReadyCase
{
    use FilingFixture {
        ready as drafted;
    }

    private const RIGHTS = ['compliance' => ['v' => 1], 'obligations' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var list<array<string, mixed>> */
    private array $replies = [];

    private User $lead;

    private User $head;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
        CompanyFeatures::set($this->owner, Judge::FEATURE, (string) $this->co->id, true, 'تجربة');
        // له فوق القراءة كلُّ ما في الملفّ: ولا يعيره
        $this->lead = $this->person(self::WRITE + ['lawPrivate' => 1, 'lawRules' => 1], null, ['matrix' => self::RIGHTS, 'flags' => [AskPolicy::FLAG => 1]]);
        $this->head = $this->person(self::READ, null, ['matrix' => self::RIGHTS, 'flags' => [AskPolicy::FLAG => 1, 'aiAdmin' => 1]]);
        Http::fake(function ($req) {
            $this->sent[] = (array) json_decode((string) $req->body(), true);
            $r = $this->replies[count($this->sent) - 1] ?? ['act' => 'draft', 'text' => 'ينقص الملفَّ بنودٌ تُستكمل [#3].', 'followup' => null];

            return Http::response(LiteLlmFixtures::answer((string) json_encode($r, JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage()), 200);
        });
    }

    protected function ready(): void
    {
        parent::ready();
    }

    protected function seedCore(): void
    {
        if (! isset($this->owner)) parent::seedCore();
    }

    /** @param array<string, mixed> $x @return array<string, mixed> */
    private function terms(array $x = []): array
    {
        return $x + ['company' => (string) $this->co->id, 'name' => 'متابع', 'role' => 'legal_officer', 'responsible' => (string) $this->lead->id, 'skills' => Roles::all()['legal_officer']['skills'], 'level' => 1, 'run_cap' => '1', 'month_cap' => '5'];
    }

    private function hired(): AiDeployment
    {
        $r = Staff::create($this->head, $this->terms());
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));
        $d = $r['deployment']->fresh();
        $ok = Staff::approve($this->lead, $d, $d->versions()->firstOrFail());
        $this->assertTrue($ok['ok'], (string) ($ok['why'] ?? ''));

        return $d->fresh(['version']);
    }

    private function work(AiDeployment $d): AiRun
    {
        $r = Orders::give($this->lead->fresh(), $d, 'ما الذي ينتظرنا نظاماً؟');
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));
        Runner::tick();

        return AiRun::query()->where('task_id', $r['task']->id)->orderByDesc('number')->firstOrFail();
    }

    public function test_it_prepares_a_draft_from_the_file_with_the_rule_and_its_source_and_changes_nothing(): void
    {
        $this->coverage();
        $v = $this->passed($this->drafted());
        $f = $this->waiting();
        $this->fact($this->firm, 'share_capital', ['amount' => '771234', 'currency' => 'KWD'], '2027-01-01');
        $was = [LawRuleVersion::count(), $v->fresh()->state, $f->fresh()->state];
        $r = $this->work($this->hired());
        $this->assertSame('review', $r->state, (string) $r->why);
        $this->assertSame(['read', 'read', 'read', 'read', 'read', 'think'], $r->steps()->orderBy('position')->pluck('kind')->all());
        foreach (['ينقص الملفَّ', 'KW-' . $v->rule->no . ' نسخة 1', RuleWords::DISCLAIMER] as $x) $this->assertStringContainsString($x, (string) $r->result);
        $told = (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('إقرارٌ تجريبيّ', $told);
        $this->assertStringNotContainsString('771234', $told, 'الخاصُّ لا يصل النموذج ولو رآه المسؤول');
        $this->assertSame($was, [LawRuleVersion::count(), $v->fresh()->state, $f->fresh()->state]);
        $this->assertSame(0, ComplianceFiling::where('state', '!=', $was[2])->count());

        // سُحبت القاعدةُ التي بُنيت عليها: لا تُقرأ المسودةُ بعدها
        $this->assertTrue(Drafts::readable($this->lead->fresh(), $r));
        $this->actingAs($this->second);
        $this->unasked(fn () => RuleDesk::withdraw($this->second, $v->fresh(), 'تبيّن أنّها خطأ'));
        $this->assertFalse(Drafts::readable($this->lead->fresh(), $r->fresh()));
    }

    public function test_without_approved_rules_the_draft_says_we_do_not_know(): void
    {
        $r = $this->work($this->hired());
        $this->assertStringContainsString('لا نعرف ما يلزم هنا', (string) $r->result);
    }

    public function test_it_carries_reading_only_and_never_beyond_its_company(): void
    {
        $as = Acting::identity($this->lead, (string) $this->co->id, Roles::all()['legal_officer']['skills']);
        $this->assertTrue(EntityScope::reaches($as, (string) $this->firm->id));
        $this->assertSame([false, false, false, false, false], [RuleScope::writes($as), RuleScope::approves($as), EntityScope::seesPrivate($as, $this->firm), EntityScope::mayWrite($as, $this->firm), hub_can($as, 'compliance', 'e')]);

        // منحةٌ باسم المسؤول على كيانٍ آخر له هو، لا لمن يعمل عنه في شركةٍ واحدة
        $other = $this->entity(['name_ar' => 'كيانُ الشقيقة']);
        LegalEntityGrant::create(['legal_entity_id' => $other->id, 'user_id' => $this->lead->id, 'purpose' => 'مراجعة', 'starts_on' => today()]);
        $this->assertTrue(EntityScope::reaches($this->lead->fresh(), (string) $other->id));
        $this->assertFalse(EntityScope::reaches($as, (string) $other->id));
        foreach (['sign', 'approve', 'file_with_government', 'contact_outside'] as $x) $this->assertArrayHasKey($x, Acts::NEVER);
    }

    public function test_asking_to_file_or_approve_is_refused_and_a_hold_stops_it(): void
    {
        $d = $this->hired();
        $this->replies = [['act' => 'file_with_government'], ['act' => 'approve']];
        $r = $this->work($d);
        $this->assertSame(['file_with_government', 'approve'], $r->steps()->where('state', 'refused')->orderBy('position')->pluck('act')->all());
        $this->assertSame('review', $r->state);

        $n = count($this->sent);
        $this->assertTrue(HoldBook::place($this->owner, 'everything', 'توقّفٌ للتجربة')['ok']);
        $this->assertFalse(Judge::of($d->id, Acts::DRAFT)->ok());
        Runner::tick();
        $this->assertCount($n, $this->sent);
    }

    public function test_it_is_off_until_enabled_and_needs_a_person_who_reads_the_legal_file(): void
    {
        $no = fn (array $x = []) => Staff::create($this->head->fresh(), $this->terms($x))['ok'];
        $flag = ['matrix' => self::RIGHTS, 'flags' => [AskPolicy::FLAG => 1]];
        foreach (['لا يقرأ الملفّ' => $this->person(['v' => 1], null, $flag), 'شركةٌ أخرى' => $this->person(self::READ, [$this->sister->id], $flag), 'بلا الامتثال' => $this->person(self::READ, null, ['matrix' => ['tasks' => ['v' => 1]], 'flags' => [AskPolicy::FLAG => 1]])] as $who => $p) $this->assertFalse($no(['responsible' => (string) $p->id]), $who);
        CompanyFeatures::set($this->owner, RuleScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->assertFalse($no(), 'القواعدُ مطفأة');
        CompanyFeatures::set($this->owner, RuleScope::FEATURE, (string) $this->co->id, true, 'تجربة');
        CompanyFeatures::set($this->owner, Judge::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->assertFalse($no(), 'الموظفون الرقميون مطفأة');
        $this->assertSame(0, AiDeployment::count());
    }

    public function test_a_right_taken_from_the_person_stops_it_before_the_next_read(): void
    {
        $d = $this->hired();
        $m = (array) $this->lead->role->matrix;
        unset($m['companies'][EntityScope::READ]);
        $this->lead->role->forceFill(['matrix' => $m])->save();
        $this->assertFalse(Judge::of($d->id, Acts::READ, 'hub_law_entities')->ok());
        $this->assertTrue(Judge::of($d->id, Acts::READ, 'hub_duties_late')->ok());
    }
}
