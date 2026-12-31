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

    private function block(string $tool, array $args): array
    {
        return AskPipeline::ask('اعرض', $this->asker->fresh(), new ScriptedGenerator([['kind' => 'tool', 'tool' => $tool, 'args' => $args], ['kind' => 'answer', 'answer' => 'هذا.', 'sources' => [1]]]))['blocks'][0];
    }

    public function test_وافتح_القائمة_يفتح_ما_عُدّ_نفسَه_وإلا_قال_إنه_يفتح_الكل(): void
    {
        $client = \App\Models\Client::create(['name' => 'عميل', 'company_id' => $this->alpha->id]);
        foreach ([['أ', 'نشط', 40, '2026-03-01'], ['ب', 'نشط', 90, '2026-05-01'], ['ج', 'متوقف', 90, null]] as [$n, $s, $p, $d]) {
            Project::create(['name' => $n, 'company_id' => $this->alpha->id, 'status' => $s, 'progress' => $p, 'launch_exp' => $d, 'client_id' => $n === 'ج' ? $client->id : null]);
        }
        $this->actingAs($this->asker);
        $total = fn (string $url) => $this->get($url)->assertOk()->viewData('rows')->total();
        $f = fn (string $k, string $op, string $v) => ['module' => 'projects', 'filters' => [['field' => $k, 'op' => $op, 'value' => $v]]];
        $keys = array_column(config('hub.modules.projects.fields'), 'type', 'key');
        $ref = array_key_first(array_filter(array_column(config('hub.modules.projects.fields'), 'ref', 'key'), fn ($x) => $x === 'clients'));
        foreach ([[$f('status', 'eq', 'نشط'), '2'], [$f('name', 'contains', 'مشروع'), '1'], [$f('progress', 'gt', '50'), '2'], [$f('launchExp', 'lt', '2026-04-01'), '1'], [$f($ref, 'eq', (string) $client->id), '1'], [['module' => 'projects'], '4']] as [$args, $n]) {
            $this->assertTrue(! isset($args['filters']) || isset($keys[$args['filters'][0]['field']]));
            $b = $this->block('hub_count', $args);
            $this->assertSame([$n, (int) $n, 'افتح القائمة'], [$b['value'], $total($b['url']), $b['open']], $b['note']);
        }
        // عرضٌ محفوظٌ مفضَّلٌ لا يضيّق ما يفتحه الرابط، والمبدّلُ يتبعه العددُ والقائمةُ معاً
        \App\Models\SavedView::create(['user_id' => $this->asker->id, 'module' => 'projects', 'name' => 'لي', 'is_default' => true, 'query' => 'status=' . urlencode('متوقف')]);
        foreach ([['hub.company' => $this->alpha->id], ['hub.client' => $client->id], ['hub.company' => $this->alpha->id, 'hub.client' => $client->id]] as $picked) {
            $this->withSession(['hub.company' => '', 'hub.client' => ''])->withSession($picked);
            session($picked + ['hub.company' => '', 'hub.client' => '']);
            $b = $this->block('hub_count', ['module' => 'projects']);
            $this->assertSame((int) $b['value'], $total($b['url']), (string) json_encode($picked));
        }
        // ما لا تعبّر عنه القائمةُ لا يُدّعى
        $b = $this->block('hub_count', $f('id', 'ne', 'x'));
        $this->assertSame('افتح القائمة كلَّها بلا ترشيح', $b['open']);
        $this->assertStringNotContainsString('fl', $b['url']);
    }

    public function test_والمبلغُ_بعملته_ولو_كان_الصفُّ_عريضاً_وما_جُهلت_عملتُه_يُقال(): void
    {
        $row = fn (string $table, array $x) => \Illuminate\Support\Facades\DB::table($table)->insert($x + ['id' => (string) \Illuminate\Support\Str::uuid(), 'company_id' => $this->alpha->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['دولار', 'د.ك'] as $i => $cur) {
            $row('contracts', ['type' => 'خدمات', 'title' => 'عقد' . $i, 'value' => 500, 'currency' => $cur]);
            $row('subscriptions', ['service' => 'اشتراك' . $i, 'renew' => '2027-02-01', 'amount' => 20, 'currency' => $i === 0 ? null : $cur]);
        }
        $cells = function (string $module, string $key): array {
            $b = $this->block('hub_list', ['module' => $module]);
            $at = array_search($key, array_column($b['columns'], 'key'), true);
            $this->assertTrue($b['columns'][$at]['money'], $module);
            $out = array_map(fn (array $r) => preg_replace('/[\d.,]+ /u', '', (string) $r['cells'][$at]), $b['rows']);
            sort($out);

            return $out;
        };
        $this->assertSame(['د.ك', 'دولار'], $cells('contracts', 'value'));
        $this->assertSame([AskBlocks::NO_CURRENCY, 'د.ك'], $cells('subs', 'amount'));

        // ومن حُجبت عنه العملةُ لا يراها، ولا يُخمَّن له غيرُها
        $this->asker->role->forceFill(['field_rules' => ['contracts' => ['currency' => 'hide']]])->save();
        $this->assertSame([AskBlocks::NO_CURRENCY, AskBlocks::NO_CURRENCY], $cells('contracts', 'value'));
    }

    public function test_وعقدُ_الجوال_يعدّد_أسبابَ_الإخفاق_كلَّها(): void
    {
        $x = MobileOpenApi::spec();
        $found = [];
        array_walk_recursive($x['paths'], function ($v, $k) use (&$found) { if ($v === \App\Support\Ai\Ask\AskFailures::RIGHTS_CHANGED) $found[] = $v; });
        $this->assertCount(2, $found, 'السؤالُ وأدوارُ الخيط');
        $this->assertSame([...\App\Support\Ai\Ask\AskFailures::CODES, null], \App\Support\Mobile\MobileAskSpec::failure()['enum']);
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
