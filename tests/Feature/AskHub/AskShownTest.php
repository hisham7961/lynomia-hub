<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\Competitor;
use App\Models\Project;
use App\Support\Ai\Ask\AskBlocks;
use App\Support\Ai\Ask\AskContext;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Mobile\MobileOpenApi;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** ما قُصّ يُقال بعدده بلا كشف محجوب (C-015)، والعددُ والصفوفُ يعرضها الخادمُ من قراءته (C-021) */
class AskShownTest extends AskReadyCase
{
    use InteractsWithMobileAuth;

    /** سجلٌّ مُلئت حقولُه النصّيّةُ كلُّها @return array{0: string, 1: int} */
    private function wide(): array
    {
        $fill = [];
        foreach (config('hub.modules.competitors.fields') as $f) {
            if (in_array($f['type'], ['text', 'ta'], true)) $fill[$f['col'] ?? $f['key']] = 'قيمة';
        }
        $c = new Competitor();
        $c->forceFill($fill)->save();

        return [(string) $c->id, count(AskTools::run('hub_record', ['module' => 'competitors', 'id' => (string) $c->id], $this->asker)['rows'][0])];
    }

    private function sourceOf(string $id): array
    {
        $ctx = AskContext::open();
        $ctx->addResult(AskTools::run('hub_record', ['module' => 'competitors', 'id' => $id], $this->asker->fresh()));

        return $ctx->sources()[0];
    }

    public function test_سجلٌّ_عريضٌ_موسومٌ_ناقصاً_بعدد_ما_لم_يُسلَّم(): void
    {
        [$id, $all] = $this->wide();
        $this->assertGreaterThan(AskContext::MAX_FIELDS_PER_ROW + 3, $all);

        $s = $this->sourceOf($id);
        $this->assertTrue($s['partial']);
        $this->assertSame($all - AskContext::MAX_FIELDS_PER_ROW, $s['fields_left']);
    }

    public function test_ومن_حُجب_عنه_حقلٌ_لا_يقوله_العدد(): void
    {
        [$id, $all] = $this->wide();
        $last = array_key_last(AskTools::run('hub_record', ['module' => 'competitors', 'id' => $id], $this->asker)['rows'][0]);
        $this->asker->role->forceFill(['field_rules' => ['competitors' => [$last => 'hide']]])->save();

        $s = $this->sourceOf($id);
        $this->assertSame($all - 1 - AskContext::MAX_FIELDS_PER_ROW, $s['fields_left']);
        $this->assertNotContains($last, $s['fields_omitted']);
        $this->assertStringNotContainsString('محجوب', (string) json_encode($s, JSON_UNESCAPED_UNICODE));
    }

    public function test_وسجلٌّ_قصيرٌ_لا_يُوسم(): void
    {
        $ctx = AskContext::open();
        $ctx->addResult(['ok' => true, 'tool' => 'hub_record', 'module' => 'projects', 'rows' => [['id' => 'x', 'name' => 'ص']], 'truncated' => false]);
        $this->assertArrayNotHasKey('fields_left', $ctx->sources()[0]);
        $this->assertArrayNotHasKey('partial', $ctx->sources()[0]);
    }

    private function counting(string $status = 'نشط'): ScriptedGenerator
    {
        return new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_count', 'args' => ['module' => 'projects', 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => $status]]]],
            ['kind' => 'answer', 'answer' => 'لديك مشروعان نشطان.', 'sources' => [1]],
        ]);
    }

    public function test_جوابُ_عدٍّ_معه_بطاقةٌ_من_عدّ_الخادم_والجوابُ_كما_كان(): void
    {
        Project::query()->update(['status' => 'نشط']);
        Project::create(['name' => 'ثانٍ', 'company_id' => $this->alpha->id, 'status' => 'نشط']);

        $r = AskPipeline::ask('كم مشروعاً نشطاً؟', $this->asker, $this->counting());

        $this->assertTrue($r['ok'], (string) $r['message']);
        $this->assertSame('لديك مشروعان نشطان.', $r['answer']);
        $this->assertSame(['figure', 1, 'projects', '2'], [$r['blocks'][0]['kind'], $r['blocks'][0]['source'], $r['blocks'][0]['module'], $r['blocks'][0]['value']]);
        $this->assertStringContainsString('حالة المشروع = «نشط»', $r['blocks'][0]['note']);
    }

    public function test_وقائمةٌ_يبني_الخادمُ_جدولَها_بلا_محجوبٍ_ولا_شركةٍ_أخرى(): void
    {
        for ($i = 0; $i < 12; $i++) Project::create(['name' => 'م' . $i, 'company_id' => $this->alpha->id, 'status' => 'نشط', 'priority' => 'عالية']);
        $this->asker->role->forceFill(['field_rules' => ['projects' => ['priority' => 'hide']]])->save();
        $list = fn () => new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'projects']],
            ['kind' => 'answer', 'answer' => 'هذه مشاريعك.', 'sources' => [1]],
        ]);

        $b = AskPipeline::ask('اعرض مشاريعي', $this->asker->fresh(), $list())['blocks'][0];

        $this->assertSame('table', $b['kind']);
        $this->assertCount(AskBlocks::MAX_ROWS, $b['rows']);
        $this->assertStringContainsString('وليست كلَّ السجلّات', $b['note']);
        $this->assertNotContains('priority', array_column($b['columns'], 'key'));
        $all = (string) json_encode($b, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('عالية', $all);
        $this->assertStringNotContainsString('889977', $all);
        $this->assertStringNotContainsString((string) $this->alpha->id, $all, 'معرّفُ سجلٍّ آخر لا يُعرض خليّة');
    }

    public function test_والويبُ_يعرضها_والجوالُ_يحملها_بجانب_مفاتيحه_القديمة(): void
    {
        Project::query()->update(['status' => 'نشط']);
        $this->app->bind(AskGenerator::class, fn () => $this->counting());
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'كم مشروعاً نشطاً؟'])->assertOk()
            ->assertSee('عدد السجلّات في', false)->assertSee('aq-one', false);

        $d = $this->withHeaders($this->bearer($this->mobileLogin($this->asker)['access_token']))->postJson('/api/mobile/v1/ask', ['q' => 'كم مشروعاً نشطاً؟'])->assertOk()->json('data');
        $this->assertSame('1', $d['blocks'][0]['value']);
        $this->assertArrayNotHasKey('url', $d['blocks'][0]);
        $this->assertSame([true, false, 0], [$d['sources'][0]['complete'], $d['sources'][0]['partial'], $d['sources'][0]['fields_left']]);
        $this->assertSame([], array_diff(['question', 'ok', 'answer', 'partial', 'failure', 'message', 'sources', 'figures', 'thread', 'request'], array_keys($d)));
        $this->assertSame(AskBlocks::KINDS, MobileOpenApi::spec()['components']['schemas']['AskBlock']['properties']['kind']['enum']);
    }
}
