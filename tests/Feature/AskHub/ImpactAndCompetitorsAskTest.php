<?php

namespace Tests\Feature\AskHub;

use App\Models\Competitor;
use App\Models\Dependency;
use App\Models\Domain;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use App\Models\Website;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Specialists\AskSpecialists;
use Illuminate\Support\Facades\DB;

/** «ماذا يتأثر لو توقف هذا الخادم؟» بسجلّاتٍ يراها السائل وحدَه (C-037)، والمنافسون من سجلِّهم الواحد (C-036) */
class ImpactAndCompetitorsAskTest extends AskReadyCase
{
    private Server $server;

    private Project $mine;

    private Project $theirs;

    private Website $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mine = Project::query()->where('company_id', $this->alpha->id)->sole();
        $this->theirs = Project::query()->where('company_id', $this->beta->id)->sole();
        $this->server = Server::create(['name' => 'خادمُ الإنتاج 1', 'company_id' => $this->alpha->id]);
        $this->site = Website::create(['name' => 'متجرُ ألِف', 'url' => 'https://alpha.example', 'server_id' => $this->server->id, 'project_id' => $this->mine->id, 'company_id' => $this->alpha->id]);
        // موقعُ شركةٍ أخرى على الخادم نفسِه، ونطاقٌ يقوم عليه الموقعُ لا يقف بوقوف الخادم
        Website::create(['name' => 'متجرُ باء 5566', 'url' => 'https://beta.example', 'server_id' => $this->server->id, 'project_id' => $this->theirs->id, 'company_id' => $this->beta->id]);
        $this->site->forceFill(['domain_id' => Domain::create(['name' => 'alpha.example', 'expiry' => '2027-06-01', 'project_id' => $this->mine->id])->id])->save();
    }

    private function role(User $u, \Closure $f): User
    {
        $u->role->forceFill($f($u->role))->save();

        return $u->fresh();
    }

    private function impact(User $u, string $name = 'خادم الإنتاج 1', string $kind = 'servers'): array
    {
        $this->actingAs($u);

        return AskTools::run('hub_impact', ['kind' => $kind, 'name' => $name], $u);
    }

    private function depends(array $x = []): Dependency
    {
        return Dependency::create($x + ['title' => 'المتجر يعتمد على الخادم', 'src_type' => 'مشروع', 'project_id' => $this->mine->id, 'dep_type' => 'سيرفر', 'dep_name' => 'خادم الإنتاج 1', 'impact' => 'تتوقف الطلبات', 'status' => 'نشطة']);
    }

    public function test_what_stops_with_the_server_is_only_what_the_asker_sees_and_in_the_right_direction(): void
    {
        $id = (string) $this->server->id;
        $r = $this->impact($this->asker, $id);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $at = array_column($r['rows'], 'step', 'what');
        $this->assertSame(1, $at['متجرُ ألِف']);
        $this->assertSame(2, $at['مشروعُ ألِف 771234'], 'عبر الموقع');
        $this->assertCount(2, $r['rows'], 'لا الشركةُ المالكةُ ولا النطاقُ يقفان بوقوف الخادم');
        $this->assertSame(['1', '2'], array_column($r['measured'], 'value'));
        $all = (string) json_encode($r, JSON_UNESCAPED_UNICODE);
        foreach (['5566', '889977'] as $no) $this->assertStringNotContainsString($no, $all);
        $this->assertStringContainsString('لا يراه', $r['note']);

        // المالكُ يرى الأربعة
        $this->assertCount(4, $this->impact($this->owner, $id)['rows']);
        // وبلا وحدة المواقع: لا موقعَ ولا ما وراءه، ولا عدّ
        $u = $this->role($this->asker, fn ($role) => ['matrix' => ['websites' => ['v' => 0]] + $role->matrix]);
        $this->assertSame([], $this->impact($u, $id)['rows']);
    }

    public function test_a_hidden_link_is_not_followed_and_is_said(): void
    {
        $u = $this->role($this->asker, fn () => ['field_rules' => ['websites' => ['serverId' => 'hide']]]);
        $r = $this->impact($u, (string) $this->server->id);
        $this->assertSame([], $r['rows']);
        $this->assertStringContainsString('رابطٌ محجوبٌ', $r['note']);
        $this->assertStringNotContainsString('متجرُ ألِف', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_dependency_register_adds_who_leans_on_it_and_what_breaks(): void
    {
        $d = $this->depends();
        $this->depends(['title' => 'قديمة', 'status' => 'ملغاة']);
        $this->depends(['title' => 'خادمٌ آخر', 'dep_name' => 'خادم الإنتاج 12']);
        // الخادمُ نفسُه يعتمد على ترخيص: لا يقف الترخيصُ بوقوفه
        $this->depends(['title' => 'ترخيص', 'src_type' => 'سيرفر', 'server_id' => $this->server->id, 'dep_type' => 'ترخيص', 'dep_name' => 'cPanel']);
        // شركةُ الاعتمادية شركةُ مشروعها
        $rows = collect($this->impact($this->owner, (string) $this->server->id)['rows']);
        $this->assertSame([(string) $d->id], $rows->where('module', 'deps')->pluck('id')->values()->all());
        $this->assertSame('تتوقف الطلبات', $rows->firstWhere('module', 'deps')['stops']);
        $this->assertSame(1, $rows->firstWhere('id', (string) $this->mine->id)['step'], 'مكتوبٌ أنه يعتمد عليه رأساً');

        $this->assertStringContainsString('تتوقف الطلبات', (string) json_encode($this->impact($this->asker, (string) $this->server->id), JSON_UNESCAPED_UNICODE));
        $r = $this->impact($this->role($this->asker, fn () => ['field_rules' => ['deps' => ['impact' => 'hide']]]), (string) $this->server->id);
        $this->assertStringNotContainsString('تتوقف الطلبات', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    public function test_by_name_and_two_by_one_name_are_asked_about_and_a_hidden_name_is_not_searched(): void
    {
        $this->assertNotEmpty($this->impact($this->asker, 'خادمُ الإنتاج 1')['rows']);
        Server::create(['name' => 'خادمُ الإنتاج 2', 'company_id' => $this->alpha->id]);
        $r = $this->impact($this->asker, 'خادمُ الإنتاج');
        $this->assertSame([[], 2], [$r['measured'], count($r['rows'])]);
        $this->assertStringContainsString('اسأل أيَّها', $r['note']);
        $this->assertStringContainsString('لم يُعرف المقصود', $this->impact($this->asker, 'لا وجود له')['note']);
        $u = $this->role($this->asker, fn () => ['field_rules' => ['servers' => ['name' => 'hide']]]);
        $this->assertSame([], $this->impact($u, 'خادمُ الإنتاج')['rows']);
        $this->assertFalse(AskTools::run('hub_impact', ['kind' => 'servers', 'name' => 'x'], $this->owner)['ok'], 'لا يُقرأ بعين غير صاحب الجلسة');
    }

    public function test_a_kept_answer_goes_when_its_link_is_hidden(): void
    {
        $this->actingAs($this->asker);
        $gen = new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_impact', 'args' => ['kind' => 'servers', 'name' => (string) $this->server->id]], ['kind' => 'answer', 'answer' => 'يتأثر متجرُ ألِف ومشروعُه.', 'sources' => [1]]]);
        $res = AskPipeline::ask('ماذا يتأثر لو توقف خادم الإنتاج؟', $this->asker, $gen);
        $this->assertTrue($res['ok'], (string) $res['message']);
        $t = AskMemory::record($this->asker, null, 'ماذا يتأثر؟', $res);
        $this->assertFalse(AskMemory::turns($this->asker, $t)[0]['hidden']);
        $u = $this->role($this->asker, fn () => ['field_rules' => ['websites' => ['serverId' => 'hide']]]);
        $this->assertTrue(AskMemory::turns($u, $t)[0]['hidden']);
    }

    // ═══ المنافسون ═══

    public function test_a_question_about_competitors_reads_the_one_register(): void
    {
        Competitor::create(['name' => 'منافسٌ هادئ', 'threat' => 'منخفض', 'price_from' => 9]);
        Competitor::create(['name' => 'منافسٌ قويّ', 'threat' => 'مرتفع', 'their_edge' => 'توصيلٌ أسرع', 'price_from' => 12.5, 'price_to' => 30, 'currency' => 'KWD', 'next_review' => now()->subDay()->toDateString()]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $r = AskTools::run('hub_competitors', [], $this->asker);
        $from = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q) => preg_match('/from [`"]\w*compet\w*/i', $q) === 1 && ! preg_match('/from [`"]competitors[`"]/i', $q));
        DB::disableQueryLog();
        $this->assertSame([], array_values($from), 'لا جدولَ ثانياً');
        $this->assertSame(['منافسٌ قويّ', 'منافسٌ هادئ'], array_column($r['rows'], 'name'));
        $this->assertSame(['2', '1'], array_column($r['measured'], 'value'));
        $this->assertStringContainsString('KWD', $r['rows'][0]['prices']);
        $this->assertSame('أسعارٌ مسجّلةٌ بلا عملة معروفة', $r['rows'][1]['prices']);
        $this->assertSame(['منافسٌ قويّ'], array_column(AskTools::run('hub_competitors', ['threat' => 'مرتفع'], $this->asker)['rows'], 'name'));
        $this->assertStringContainsString('لا إنه لا منافس', AskTools::run('hub_competitors', ['name' => 'زعفران'], $this->asker)['note']);

        $u = $this->role($this->asker, fn () => ['field_rules' => ['competitors' => ['threat' => 'hide', 'theirEdge' => 'hide']]]);
        $this->assertFalse(AskTools::run('hub_competitors', ['threat' => 'مرتفع'], $u)['ok'], 'المحجوبُ لا يُرشَّح به');
        $shown = AskTools::run('hub_competitors', [], $u);
        $this->assertStringNotContainsString('أسرع', (string) json_encode($shown, JSON_UNESCAPED_UNICODE));
        $this->assertCount(2, $shown['rows']);

        $u = $this->role($u, fn ($role) => ['matrix' => ['competitors' => ['v' => 0]] + $role->matrix]);
        $this->assertFalse(AskTools::run('hub_competitors', [], $u)['ok']);
        $this->assertContains('plan', AskSpecialists::for('من أقوى المنافسين؟')['domains']);
    }
}
