<?php

namespace Tests\Feature\Workforce;

use App\Models\AiKnowledge;
use App\Models\AiOffice;
use App\Models\AuditEntry;
use App\Models\KbArticle;
use App\Models\User;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\OfficeKnowledgeTool;
use App\Support\Ai\Workforce\Acting;
use App\Support\Ai\Workforce\OfficeKnowledge;
use App\Support\Ai\Workforce\SkillBook;
use App\Support\Ai\Workforce\Staff;

/** (E-009 وE-010) المهاراتُ وما يوقفها، ومعرفةُ المكتب: من يعتمدها وإلى متى ومن يقرؤها */
class LearningTest extends DigitalCase
{
    private User $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->person('كاتب', [$this->alpha->id]);
        foreach ([$this->lead, $this->boss, $this->writer] as $p) $this->setRole($p, ['matrix' => ['kb' => ['v' => 1, 'a' => 1, 'e' => 1]] + (array) $p->role->matrix]);
    }

    private function article(string $title = 'سياسة المخزون', string $body = 'نطلب من جديد حين يبقى ما يكفي أسبوعين.', array $with = []): KbArticle
    {
        return KbArticle::query()->forceCreate($with + ['title' => $title, 'body' => $body, 'cat' => 'سياسة', 'company_id' => $this->alpha->id, 'status' => 'منشور', 'archived' => false, 'created_by' => $this->writer->id, 'owner_id' => $this->writer->id]);
    }

    private function approve(KbArticle $a, ?AiOffice $o = null, ?User $by = null, string $until = '2027-06-30'): array
    {
        return OfficeKnowledge::approve($by ?? $this->boss, (string) $this->alpha->id, $o, (string) $a->id, OfficeKnowledge::digest($a), $until);
    }

    private function digital(?string $office = null): User
    {
        return Acting::identity($this->lead->fresh(), (string) $this->alpha->id, ['hub_stock_cover', OfficeKnowledge::SKILL], $office);
    }

    /** @return list<string> */
    private function told(?string $office = null, array $args = []): array
    {
        return array_column((new OfficeKnowledgeTool)->run($this->digital($office), $args)->rows, 'title');
    }

    public function test_يقرأ_ما_اعتُمد_وحدَه_وما_دام_سارياً(): void
    {
        $a = $this->article();
        $this->assertSame([], $this->told());
        $this->assertTrue($this->approve($a)['ok']);
        $this->assertSame(['سياسة المخزون'], $this->told());
        $this->assertSame([], $this->told(null, ['about' => 'الإجازات']));
        $this->assertSame(['سياسة المخزون'], $this->told(null, ['about' => 'مخزون']));

        // نصٌّ تغيّر بعد اعتماده لا يُقرأ حتى يُعتمد ثانيةً
        $a->forceFill(['body' => 'اطلب متى شئت.'])->saveQuietly();
        $this->assertSame([], $this->told());
        $this->assertSame('تغيّر نص المقال بعد اعتماده', OfficeKnowledge::of($this->boss, (string) $this->alpha->id)[0]['why']);
        $this->assertTrue($this->approve($a->fresh())['ok']);
        $this->assertSame(['سياسة المخزون'], $this->told());
        $this->assertSame(1, AiKnowledge::query()->whereNull('withdrawn_at')->count());

        $k = AiKnowledge::query()->whereNull('withdrawn_at')->sole();
        foreach ([['status' => 'مسودة'], ['archived' => true], ['company_id' => $this->beta->id]] as $x) {
            $was = array_intersect_key($a->fresh()->getAttributes(), $x);
            $a->fresh()->forceFill($x)->saveQuietly();
            $this->assertSame([], $this->told(), json_encode($x));
            $a->fresh()->forceFill($was)->saveQuietly();
        }
        $k->forceFill(['expires_on' => '2026-12-30'])->save();
        $this->assertSame([], $this->told());
        $k->forceFill(['expires_on' => '2026-12-31'])->save();
        $this->assertSame(['سياسة المخزون'], $this->told());
        $seen = ['knowledge' => [$k->id]];
        $this->assertTrue((new OfficeKnowledgeTool)->stillVisible($this->digital(), $seen));
        $this->assertFalse(OfficeKnowledge::withdraw($this->boss, $k, ' ')['ok']);
        $this->assertTrue(OfficeKnowledge::withdraw($this->boss, $k, 'استُبدلت')['ok']);
        $this->assertSame([], $this->told());
        // من قرأها قبل السحب لا يُكمل بها، والمسودةُ التي كُتبت عنها تبقى لقارئها
        $this->assertFalse((new OfficeKnowledgeTool)->stillVisible($this->digital(), $seen));
        $this->assertTrue((new OfficeKnowledgeTool)->stillVisible($this->lead->fresh(), $seen));
    }

    public function test_من_كتبه_لا_يعتمده_ولا_من_لا_يراه_ولا_ما_لم_يُقرأ(): void
    {
        $a = $this->article();
        $this->assertFalse($this->approve($a, null, $this->writer)['ok']);
        $mine = $this->article('كتبته أنا', 'نص', ['created_by' => $this->boss->id]);
        $this->assertStringContainsString('غيرك', $this->approve($mine)['why']);
        $edited = $this->article('عدّلته أنا', 'نص', ['updated_by' => $this->boss->id]);
        $this->assertFalse($this->approve($edited)['ok']);
        $this->assertFalse(OfficeKnowledge::approve($this->boss, (string) $this->alpha->id, null, (string) $a->id, str_repeat('0', 64), '2027-06-30')['ok']);
        foreach (['2026-12-31', '2028-06-01', 'قريباً', '2027-02-31'] as $day) $this->assertFalse($this->approve($a, null, null, $day)['ok'], $day);
        $far = $this->article('لشركة أخرى', 'نص', ['company_id' => $this->beta->id]);
        $this->assertFalse($this->approve($far)['ok']);
        $this->assertFalse($this->approve($this->article('مسودة', 'نص', ['status' => 'مسودة']))['ok']);
        $this->setRole($this->boss, ['field_rules' => ['kb' => ['body' => 'hide']]]);
        $this->assertFalse($this->approve($a, null, $this->boss->fresh())['ok']);
        $this->assertSame(0, AiKnowledge::query()->count());
    }

    public function test_معرفةُ_مكتبٍ_لمن_فيه_وحدَه_وحقُّ_المسؤول_يسري_على_ما_يقرؤه(): void
    {
        $o = AiOffice::query()->forceCreate(['company_id' => $this->alpha->id, 'name' => 'المخازن', 'responsible_user_id' => $this->lead->id, 'state' => 'open']);
        $this->assertTrue($this->approve($this->article(), $o, $this->lead)['ok']);
        $this->assertSame([[], [], ['سياسة المخزون']], [$this->told(), $this->told((string) \Illuminate\Support\Str::uuid()), $this->told((string) $o->id)]);
        // مسؤولُ المكتب لا يعتمد للشركة كلِّها
        $this->assertFalse($this->approve($this->article('أخرى'), null, $this->lead)['ok']);

        $this->setRole($this->lead, ['field_rules' => ['kb' => ['body' => 'hide']]]);
        $this->assertSame([], $this->told((string) $o->id));
        $this->assertSame([], OfficeKnowledge::of($this->lead->fresh(), (string) $this->alpha->id));
    }

    public function test_الأداةُ_للموظف_الرقميّ_وحدَه_ولا_تكفي_وحدَها_عملاً(): void
    {
        $this->assertTrue($this->approve($this->article())['ok']);
        $catalog = AskToolRegistry::current()->modules($this->lead);
        $tool = new OfficeKnowledgeTool;
        $this->assertNull($tool->schema($this->lead, $catalog));
        $this->assertSame([], $tool->run($this->lead, [])->rows);
        $this->assertNotNull($tool->schema($this->digital(), $catalog));

        $make = fn (array $skills) => Staff::create($this->boss, ['company' => (string) $this->alpha->id, 'name' => 'مراقب ' . count($skills), 'role' => 'stock_watcher', 'skills' => $skills] + $this->terms());
        $this->assertFalse($make([OfficeKnowledge::SKILL])['ok']);
        $this->assertTrue($make(['hub_stock_cover', OfficeKnowledge::SKILL])['ok']);
    }

    /** مسودةٌ قُرئت لها معرفةٌ يفتحها من يرى المقالَ وحدَه */
    public function test_مسودةٌ_بُنيت_على_معرفةٍ_يفتحها_من_يرى_المقال(): void
    {
        $this->assertTrue($this->approve($this->article())['ok']);
        $r = $this->reviewed($this->hired(['skills' => ['hub_stock_cover', OfficeKnowledge::SKILL]]));
        $this->assertContains(OfficeKnowledge::SKILL, $r->steps()->pluck('skill')->all());
        $this->assertStringContainsString('نطلب من جديد', (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE));
        $this->assertTrue(\App\Support\Ai\Workforce\Drafts::readable($this->lead->fresh(), $r));
        $far = $this->person('بلا قاعدة معرفة', [$this->alpha->id]);
        $this->assertFalse(\App\Support\Ai\Workforce\Drafts::readable($far, $r));
        $this->setRole($this->lead, ['field_rules' => ['kb' => ['body' => 'hide']]]);
        $this->assertFalse(\App\Support\Ai\Workforce\Drafts::readable($this->lead->fresh(), $r));
    }

    public function test_مهارةٌ_موقوفةٌ_لا_تُقرأ_وتعود_برفعها(): void
    {
        $d = $this->hired();
        $co = (string) $this->alpha->id;
        $this->assertFalse(SkillBook::stop($this->lead, $co, 'hub_stock_cover', 'سبب')['ok']);
        $this->assertFalse(SkillBook::stop($this->boss, (string) $this->beta->id, 'hub_stock_cover', 'سبب')['ok']);
        $this->assertTrue(SkillBook::stop($this->boss, $co, 'hub_stock_cover', 'أرقام المخزون تُراجع')['ok']);
        $this->assertFalse(\App\Support\Ai\Workforce\Judge::of($d->id, \App\Support\Ai\Workforce\Acts::READ, 'hub_stock_cover')->ok());
        $row = collect(SkillBook::of($this->boss, $co, Staff::visible($this->boss)))->firstWhere('key', 'hub_stock_cover');
        $this->assertSame('أرقام المخزون تُراجع', $row['stopped']['why']);
        $this->assertTrue(SkillBook::lift($this->boss, $co, 'hub_stock_cover', 'روجعت')['ok']);
        $this->assertTrue(\App\Support\Ai\Workforce\Judge::of($d->id, \App\Support\Ai\Workforce\Acts::READ, 'hub_stock_cover')->ok());
        $this->assertSame([1, 1], [AuditEntry::query()->where('action', SkillBook::AUDIT_STOP)->count(), AuditEntry::query()->where('action', SkillBook::AUDIT_LIFT)->count()]);
    }

    public function test_الشاشتان_والجوال_لمن_له_البابُ_وبعينه(): void
    {
        $this->hired();
        $a = $this->article();
        $this->assertTrue($this->approve($a)['ok']);
        $co = (string) $this->alpha->id;
        $this->actingAs($this->boss)->get('/ai/workforce/skills')->assertOk()->assertSee('أوقفها في')->assertSee('مهارات لم تأتِ بعد');
        $this->actingAs($this->lead)->get('/ai/workforce/skills')->assertOk()->assertDontSee('أوقفها في');
        $this->actingAs($this->boss)->get('/ai/workforce/knowledge')->assertOk()->assertSee('سياسة المخزون')->assertSee('اسحبها');
        $this->actingAs($this->boss)->get("/ai/workforce/knowledge?company={$co}&article={$a->id}")->assertOk()->assertSee('نطلب من جديد حين');
        // شركةٌ ليست له في الرابط لا تُفتح ولا تُذكر
        $this->actingAs($this->boss)->get('/ai/workforce/knowledge?company=' . $this->beta->id)->assertOk()->assertDontSee($this->beta->name);
        $far = $this->person('غريب', [$this->beta->id]);
        foreach (['skills', 'knowledge'] as $p) $this->actingAs($far)->get("/ai/workforce/{$p}")->assertForbidden();
        $this->actingAs($this->lead)->post("/ai/workforce/skills/{$co}/hub_stock_cover/stop", ['why' => 'x']);
        $this->assertSame([], SkillBook::stopped($co));
        // اعتمادٌ من الويب يطلب تأكيدَ الهوية قبل أن يكتب
        $b = $this->article('ثانية', 'نص ثان');
        $this->actingAs($this->boss)->post('/ai/workforce/knowledge', ['company' => $co, 'article' => $b->id, 'seal' => OfficeKnowledge::digest($b), 'until' => '2027-03-01', 'office' => '']);
        $this->assertSame(1, AiKnowledge::query()->count());
    }
}
