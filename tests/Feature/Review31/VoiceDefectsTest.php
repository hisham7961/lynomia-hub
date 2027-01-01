<?php

namespace Tests\Feature\Review31;

use App\Models\{AiDeployment, AiPlanStep, AiRun, AiVoice, Decision, KbArticle, Meeting, Project, Task};
use App\Support\Ai\Ask\Tools\DecisionMatterTool;
use App\Support\Ai\Workforce\{Acting, Acts, Board, Drafts, HoldBook, Judge, Mandates, OfficeKnowledge, Orders, Reviews, Runner, Staff, Voices};
use App\Support\Insights\Decisions\{DecisionCase, Evidence};
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\{Cache, DB, Event};
use Illuminate\Support\Str;
use Tests\Feature\Workforce\DigitalCase;

/** ما وجدته مراجعةُ ٦ج المستقلة: كلُّ اختبارٍ منها سقط قبل الإصلاح */
class VoiceDefectsTest extends DigitalCase
{
    private const SEES = ['decisions' => ['v' => 1, 'a' => 1, 'e' => 1], 'meetings' => ['v' => 1, 'a' => 1, 'e' => 1], 'projects' => ['v' => 1]];

    private const SAYS = ['act' => 'draft', 'text' => 'أرجح الفتح [#1].', 'followup' => null];

    private string $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setRole($this->lead, ['matrix' => self::RIGHTS + self::SEES]);
        $this->project = (string) Project::create(['name' => 'تشغيل', 'company_id' => $this->alpha->id, 'status' => 'نشط'])->id;
    }

    private function voice(string $n = 'سعد', array $x = []): AiDeployment { return $this->hired($x + ['name' => $n, 'skills' => ['hub_stock_cover', 'hub_decision_case', 'hub_meeting']]); }

    private function decision(array $x = []): Decision
    {
        $d = Decision::create($x + ['title' => 'فتح فرع', 'reason' => 'الطلب يزيد', 'date' => '2026-12-30', 'status' => 'لم يبدأ', 'company_id' => $this->alpha->id, 'owner_id' => $this->lead->id]);
        $this->actingAs($this->lead->fresh())->post(route('decisions.case', $d->id), ['do' => 'option', 'name' => 'مارس', 'gain' => '12000', 'worst' => '-3000', 'cash_need' => '8000', 'law' => 'clear']);

        return $d;
    }

    private function meeting(): Meeting { return Meeting::create(['title' => 'اجتماع', 'dt' => '2027-01-02 10:00', 'agenda' => 'نقص', 'status' => 'مجدول', 'company_id' => $this->alpha->id]); }

    private function asks(Decision|Meeting $row, array $who, array $x = []): array { return Voices::ask($this->lead->fresh(), $row->getTable(), $row, $x + ['employees' => $who, 'cap' => '1', 'project' => $this->project]); }

    private function officer(array $x = []): AiDeployment
    {
        $d = $this->hired($x + ['name' => 'فهد']);
        $d->forceFill(['role_key' => 'strategist'])->save();

        return $d->fresh(['version']);
    }

    private function mandate(AiDeployment $d, string $rounds = '2'): void
    {
        $r = Mandates::write($this->owner->fresh(), $d, ['goal' => 'راقب الخطة', 'until' => '2027-01-30', 'rounds' => $rounds, 'version' => (string) $d->version_id]);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));
    }

    private function first(Task $t, AiDeployment $d): Task
    {
        AiPlanStep::create(['plan_id' => (string) Str::uuid(), 'position' => 1, 'title' => 'م', 'skill' => 'hub_stock_cover', 'deployment_id' => $d->id, 'task_id' => $t->id]);

        return $t;
    }

    private function queries(\Closure $do): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_no_second_call_after_withdrawal_or_hold(): void
    {
        foreach ([500, 503, 429, 408] as $code) {
            $d = $this->officer(['name' => "ف$code"]);
            $this->mandate($d);
            $n = count($this->sent);
            $this->replies = array_fill(0, $n + 9, self::DRAFT);
            $this->replies[$n] = function () use ($d, $code) { Mandates::withdraw($this->owner->fresh(), $d, 'توقفنا'); return $code; };
            $t = $this->first($this->given($d), $d);
            Runner::tick();
            Runner::tick();
            $this->assertSame(1, count($this->sent) - $n, (string) $code);
            $this->assertSame(['blocked', 'سُحب تفويضه'], [$this->run1($t)->state, $this->run1($t)->why]);
            Cache::flush();
        }
        $d = $this->hired(['name' => 'موقوف']);
        $n = count($this->sent);
        $this->replies[$n] = function () use ($d) { HoldBook::place($this->lead->fresh(), 'deployment', 'أراجع', null, $d); return 503; };
        $t = $this->given($d);
        Runner::tick();
        $this->assertSame([1, 'held'], [count($this->sent) - $n, $this->run1($t)->state]);
    }

    public function test_used_up_mandate_stops_before_work_is_made(): void
    {
        $d = $this->officer(['cadence' => 'daily', 'level' => 3]);
        $this->mandate($d, '1');
        $t = $this->first($this->given($d), $d);
        Runner::tick();
        $r = $this->run1($t)->load('deployment');
        $this->assertSame('review', $r->state);
        $this->assertStringContainsString('حدّ الجولات', (string) Orders::cannotReturn($r));
        $this->assertTrue(Judge::of($d->id, Acts::DRAFT, null, $r)->ok(), 'جولتُه نفسُها');
        $this->assertTrue(Orders::accept($this->lead->fresh(), $r)['ok']);
        $this->assertFalse(Orders::give($this->lead->fresh(), $d, 'x')['ok']);
        $this->assertStringContainsString('حدّ الجولات', (string) Mandates::show($this->owner->fresh(), $d->fresh())['why_not']);
        $this->assertStringContainsString('حدّ الجولات', (string) Board::card($this->lead->fresh(), $d->fresh())['stopped_why']);
        [$n, $runs] = [Task::query()->count(), AiRun::query()->count()];
        for ($i = 0; $i < 3; $i++) { Runner::tick(); $this->travel(1)->days(); }
        $this->assertSame([$n, $runs], [Task::query()->count(), AiRun::query()->count()]);
    }

    public function test_a_line_keeps_its_number_and_says_it_has_no_source(): void
    {
        $this->replies = array_fill(0, 4, ['act' => 'draft', 'text' => 'مقترح أول [#1].', 'followup' => null]);
        $a = $this->voice();
        $m = $this->meeting();
        $this->asks($m, [$a->id]);
        Runner::tick();
        AiRun::query()->firstOrFail()->forceFill(['result' => "12.500 د.ك سقف الإعلان الشهري [#1].\n-3000 د.ك أثر الإغلاق المتوقع. [بلا مصدر]\n1. نؤجل الفرع الثاني [#1].\n- نراجع المورد شهرياً [#1].\n" . str_repeat('طويل ', 80)])->save();
        $v = Voices::of($this->lead->fresh(), 'meetings', $m)[0];
        $this->assertSame(['12.500 د.ك سقف الإعلان الشهري.', '-3000 د.ك أثر الإغلاق المتوقع.', 'نؤجل الفرع الثاني.', 'نراجع المورد شهرياً.'], array_column($v['lines'], 'text'));
        $this->assertSame([[false, true, false, false], 1], [array_column($v['lines'], 'bare'), $v['long']]);
        $one = AiVoice::query()->firstOrFail();
        $this->actingAs($this->lead->fresh())->post(route('ai.workforce.voices.adopt', $one->id), ['key' => ['x']])->assertRedirect();
        $this->assertTrue(Voices::adopt($this->lead->fresh(), $one, $v['lines'][1]['key'])['ok']);
        $made = Decision::query()->where('meeting_id', $m->id)->firstOrFail();
        $this->assertSame('-3000 د.ك أثر الإغلاق المتوقع.', $made->title);
        $this->assertStringContainsString('بلا مصدر', (string) $made->notes);
        $m->forceFill(['status' => 'مُلغى'])->save();
        $this->assertFalse(Voices::adopt($this->lead->fresh(), $one, $v['lines'][0]['key'])['ok']);
        $this->assertSame([], Voices::of($this->lead->fresh(), 'meetings', $m->fresh())[0]['lines']);
    }

    public function test_changed_evidence_does_not_bury_an_opinion(): void
    {
        $this->replies = array_fill(0, 9, self::SAYS);
        $a = $this->voice();
        $d = $this->decision();
        $c = $this->meeting();
        $e = Evidence::attach($this->lead->fresh(), 'decisions', $d, ['role' => 'supports', 'kind' => 'statement', 'statement' => 'قول']);
        Evidence::attach($this->lead->fresh(), 'decisions', $d, ['role' => 'supports', 'kind' => 'record', 'link' => '/m/meetings/' . $c->id]);
        $this->assertTrue($this->asks($d, [$a->id])['ok']);
        Runner::tick();
        $r = AiRun::query()->with('deployment')->firstOrFail();
        $this->assertSame('review', $r->state, (string) $r->why);
        $this->assertFalse(Voices::of($this->lead->fresh(), 'decisions', $d)[0]['changed']);
        $c->update(['title' => 'عنوان آخر']);
        Evidence::withdraw($this->lead->fresh(), 'decisions', $d->id, $e->id);
        $shown = Voices::of($this->lead->fresh(), 'decisions', $d)[0];
        $this->assertSame([true, false], [$shown['changed'], $shown['run']['hidden']]);
        $this->assertTrue(Drafts::readable($this->owner->fresh(), $r));

        // ومن لا يرى أصلَ الدليل لا يقرأ ما بُني عليه، سُحب أو لم يُسحب
        $far = $this->person('بلا اجتماعات', [$this->alpha->id], self::RIGHTS + array_diff_key(self::SEES, ['meetings' => 1]));
        $this->assertFalse(Drafts::readable($far, $r));
        $masked = $this->person('اسمُهم محجوب', [$this->alpha->id], self::RIGHTS + self::SEES);
        $this->assertTrue(Drafts::readable($masked, $r));
        $this->setRole($masked, ['field_rules' => ['meetings' => ['title' => 'hide']]]);
        $this->assertFalse(Drafts::readable($masked->fresh(), $r));
        $this->assertTrue(Orders::accept($this->lead->fresh(), $r)['ok']);
    }

    public function test_evidence_changed_mid_round_is_not_built_on(): void
    {
        $a = $this->voice();
        $d = $this->decision();
        $e = Evidence::attach($this->lead->fresh(), 'decisions', $d, ['role' => 'supports', 'kind' => 'statement', 'statement' => 'قول']);
        $this->replies = [function () use ($d, $e) { Evidence::withdraw($this->lead->fresh(), 'decisions', $d->id, $e->id); return self::SAYS; }];
        $this->asks($d, [$a->id]);
        Runner::tick();
        $this->assertSame('blocked', AiRun::query()->firstOrFail()->state);
    }

    public function test_the_question_stays_with_the_decision(): void
    {
        $this->replies = array_fill(0, 4, self::SAYS);
        $a = $this->voice();
        $d = $this->decision(['title' => 'الاستحواذ على الدانة']);
        $this->asks($d, [$a->id], ['question' => 'هل نشتري شركة الدانة بمليون؟']);
        $t = Task::query()->whereNotNull('assignee_deployment_id')->firstOrFail();
        $this->assertStringNotContainsString('الدانة', $t->title . $t->description);
        $this->actingAs($this->person('بلا قرارات', [$this->alpha->id]))->get(route('m.show', ['tasks', $t->id]))->assertOk()->assertDontSee('هل نشتري شركة الدانة');
        $this->actingAs($this->lead->fresh())->get(route('m.show', ['tasks', $t->id]))->assertOk()->assertSee('هل نشتري شركة الدانة');
        Runner::tick();
        $this->assertStringContainsString('هل نشتري شركة الدانة', json_encode($this->sent, JSON_UNESCAPED_UNICODE));
        $this->setRole($this->lead, ['field_rules' => ['decisions' => ['reason' => 'hide']]]);
        $this->assertNull(Voices::about($this->lead->fresh(), (string) $t->id)['question']);
    }

    public function test_reads_do_not_grow_with_rows(): void
    {
        $this->replies = array_fill(0, 60, self::SAYS);
        $a = $this->voice();
        $d = $this->decision();
        $other = $this->person('زميل', [$this->alpha->id], self::RIGHTS + self::SEES);
        $at = [];
        foreach ([1, 6] as $k) {
            for ($i = AiVoice::query()->count(); $i < $k; $i++) {
                $this->assertTrue($this->asks($d, [$a->id])['ok']);
                Runner::tick();
                Orders::accept($this->lead->fresh(), AiRun::query()->with('deployment')->where('state', 'review')->firstOrFail());
            }
            foreach ([$this->lead, $other] as $u) {
                $u = $u->fresh();
                Voices::page($u, 'decisions', $d);
                $at[$k][] = $this->queries(fn () => Voices::page($u, 'decisions', $d));
            }
        }
        foreach ([0, 1] as $i) $this->assertLessThanOrEqual($at[1][$i] + 3, $at[6][$i], json_encode($at));

        $cards = function (): int { $u = $this->boss->fresh(); $s = Staff::visible($u); return $this->queries(fn () => Board::cards($u, $s)); };
        $this->officer();
        $cards();
        $few = $cards();
        for ($i = 0; $i < 6; $i++) $this->officer(['name' => "ف$i"]);
        $this->assertLessThanOrEqual($few + 2, $cards());

        $r = $this->reviewed($this->hired(['name' => 'خالد']));
        $me = $this->person('مدير حسابات', [$this->alpha->id]);
        $ask = fn (): int => $this->queries(fn () => Reviews::mayNotReview($me->fresh(), $r));
        $ask();
        for ($i = 0; $i < 2; $i++) $this->person("م$i", [$this->alpha->id])->forceFill(['password_set_by' => $me->id])->save();
        $few = $ask();
        for ($i = 0; $i < 12; $i++) $this->person("ن$i", [$this->alpha->id])->forceFill(['password_set_by' => $me->id])->save();
        $this->assertLessThanOrEqual($few + 2, $ask());
    }

    public function test_publishing_is_not_writing(): void
    {
        $this->setRole($this->boss, ['matrix' => ['kb' => ['v' => 1, 'a' => 1, 'e' => 1]] + (array) $this->boss->role->matrix]);
        $w = $this->person('كاتب', [$this->alpha->id]);
        $a = KbArticle::query()->forceCreate(['title' => 'سياسة', 'body' => str_repeat('نص ', 200), 'cat' => 'سياسة', 'company_id' => $this->alpha->id, 'status' => 'مسودة', 'archived' => false, 'created_by' => $w->id, 'owner_id' => $w->id]);
        $this->actingAs($this->boss->fresh());
        $a->fresh()->update(['status' => 'منشور']);
        $ok = fn () => OfficeKnowledge::approve($this->boss->fresh(), (string) $this->alpha->id, null, $a->id, OfficeKnowledge::digest($a->fresh()), '2027-05-01');
        $a->fresh()->update(['body' => 'نص كتبه الناشر']);
        $this->assertFalse($ok()['ok']);
        DB::table('record_versions')->where('module', 'kb')->where('record_id', $a->id)->where('version', '>', 2)->delete();
        $this->assertTrue($ok()['ok'], (string) ($ok()['why'] ?? ''));
    }

    public function test_a_decision_agreed_meanwhile_is_not_asked_about(): void
    {
        $a = $this->voice();
        $d = $this->decision();
        // يُعتمد بين الفحص والقفل
        Event::listen(TransactionBeginning::class, function () use ($d) { DB::table('decision_rounds')->where('decision_id', $d->id)->update(['state' => 'agreed']); });
        $this->assertFalse($this->asks($d, [$a->id])['ok']);
        $this->assertSame(0, AiVoice::query()->count());
    }

    public function test_reopened_decision_reads_its_evidence_once(): void
    {
        $d = $this->decision();
        $o = DecisionCase::current($d->id)->options->firstWhere('is_nothing', false);
        Evidence::attach($this->lead->fresh(), 'decisions', $d, ['role' => 'supports', 'kind' => 'statement', 'statement' => 'قولٌ عن الخيار', 'option_id' => $o->id]);
        DB::table('decision_rounds')->update(['state' => 'agreed']);
        DecisionCase::reopen($this->lead->fresh(), $d->fresh(), 'تغير');
        $him = Acting::identity($this->lead->fresh(), $this->alpha->id, ['hub_decision_case']);
        $rows = (new DecisionMatterTool)->run($him, ['id' => $d->id])->toArray('hub_decision_case', null)['rows'];
        $said = array_values(array_filter($rows, fn (array $r) => ($r['says'] ?? '') === 'قولٌ عن الخيار'));
        $this->assertSame([1, 'مارس'], [count($said), $said[0]['about_option'] ?? null]);
    }
}
