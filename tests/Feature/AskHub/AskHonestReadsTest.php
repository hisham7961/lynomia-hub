<?php

namespace Tests\Feature\AskHub;

use App\Models\Employee;
use App\Support\Ai\Ask\AskContext;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **القراءةُ تقول ما جرى فيها** (عيوبُ الجرد D-03 وD-10 وD-11 وD-12 وD-14 وD-15).
 *
 * رقمٌ لا يُقبل إلّا بعد قراءةٍ نجحت، ومرشِّحٌ فاسدٌ يُرَدّ لا يُسقَط، وكلُّ قصٍّ مُعلَن،
 * وسببُ فشلِ الأداةِ يصل النموذجَ كما هو.
 */
class AskHonestReadsTest extends AskReadyCase
{
    // ── D-03 ──

    public function test_رقمٌ_بعد_قراءةٍ_فشلت_كرقمٍ_بلا_قراءة(): void
    {
        $r = AskPipeline::ask('كم مشروعاً لديّ؟', $this->asker, new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_record', 'args' => ['module' => 'projects', 'id' => '999999']],
            ['kind' => 'answer', 'answer' => 'لديك 7 مشاريع.', 'sources' => []],
        ]));

        $this->assertFalse($r['ok']);
        $this->assertSame(AskFailures::UNSOURCED_NUMBER, $r['failure']);
    }

    public function test_وجوابٌ_نصّيٌّ_بعد_قراءةٍ_فشلت_يمرّ(): void
    {
        $r = AskPipeline::ask('كم مشروعاً لديّ؟', $this->asker, new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_record', 'args' => ['module' => 'projects', 'id' => '999999']],
            ['kind' => 'answer', 'answer' => 'تعذّرت القراءة: لا سجلَّ بهذا المعرّف.', 'sources' => []],
        ]));

        $this->assertTrue($r['ok'], (string) $r['failure']);
    }

    // ── D-12 ──

    public function test_مرشِّحٌ_فاسدٌ_يُرَدّ_ولا_يعيد_عدَّ_الكلّ(): void
    {
        $bad = [
            'عاملٌ مجهول' => [['field' => 'name', 'op' => 'raw', 'value' => 'x']],
            'بلا حقل'     => [['op' => 'eq', 'value' => 'x']],
            'بلا قيمة'    => [['field' => 'name', 'op' => 'eq']],
            'ليس كائناً'  => ['name=x'],
            'قيمةٌ مركّبة' => [['field' => 'name', 'op' => 'eq', 'value' => ['x']]],
            'ستّةُ مرشّحات' => array_fill(0, 6, ['field' => 'name', 'op' => 'contains', 'value' => 'م']),
        ];
        foreach ($bad as $what => $filters) {
            foreach (['hub_count', 'hub_list'] as $tool) {
                $r = AskTools::run($tool, ['module' => 'projects', 'filters' => $filters], $this->asker);
                $this->assertFalse($r['ok'], "{$tool}: {$what} — أُسقط المرشِّحُ وعاد عدُّ غيرِ المقصود");
                $this->assertNull($r['count']);
                $this->assertNotSame('', (string) $r['error']);
            }
        }
        $this->assertSame(1, AskTools::run('hub_count', ['module' => 'projects',
            'filters' => [['field' => 'name', 'op' => 'contains', 'value' => 'ألِف']]], $this->asker)['count']);
    }

    // ── D-15 ──

    public function test_سببُ_فشلِ_الأداةِ_يصل_النموذجَ(): void
    {
        $gen = new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_count', 'args' => ['module' => 'projects', 'filters' => [['field' => 'name', 'op' => 'raw', 'value' => 'x']]]],
            ['kind' => 'answer', 'answer' => 'لم أستطع الترشيح.', 'sources' => []],
        ]);
        AskPipeline::ask('كم مشروعاً لديّ؟', $this->asker, $gen);

        $second = $gen->seenEnvelopes[1];
        $this->assertStringContainsString('عاملُ ترشيحٍ', (string) ($second['history'][0]['why'] ?? ''));
        $this->assertStringContainsString('عاملُ ترشيحٍ', $second['envelope']);
    }

    // ── D-11 ──

    public function test_الحقولُ_المقصوصةُ_من_الصفِّ_تُعلَن_بأسمائها(): void
    {
        $row = ['id' => 'x1'];
        for ($i = 1; $i <= 14; $i++) $row['f' . $i] = 'قيمة';
        $ctx = AskContext::open();
        $ctx->addResult(['ok' => true, 'tool' => 'hub_list', 'module' => 'projects', 'rows' => [$row], 'truncated' => false]);

        $this->assertSame(['f12', 'f13', 'f14'], $ctx->sources()[0]['fields_omitted']);
        $this->assertStringContainsString('"fields_omitted":["f12","f13","f14"]', $ctx->render());
    }

    // ── D-14 ──

    public function test_امتثالُ_أكثرَ_من_السقفِ_يُعلَن_ناقصاً(): void
    {
        $rows = [];
        for ($i = 0; $i < AskTools::MAX_STAFF + 1; $i++) {
            $rows[] = ['id' => (string) Str::uuid(), 'name' => 'موظّف ' . $i, 'status' => 'نشط', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 100) as $c) DB::table((new Employee())->getTable())->insert($c);

        $r = AskTools::run('hub_report_compliance', ['date' => 'yesterday'], $this->owner);

        $this->assertTrue($r['truncated']);
        $this->assertSame([AskTools::MAX_STAFF, AskTools::MAX_STAFF + 1], [$r['rows'][0]['employees'], $r['rows'][0]['employees_total']]);
    }

    // ── D-10 ──

    public function test_تقديرُ_المدخلِ_يعدّ_كلَّ_ما_أُرسل(): void
    {
        $sent = null;
        \Illuminate\Support\Facades\Http::fake(function ($req) use (&$sent) {
            $sent ??= (string) $req->body();

            return \Illuminate\Support\Facades\Http::response(LiteLlmFixtures::toolCall([['name' => 'hub_count', 'args' => ['module' => 'projects']]]));
        });
        AskPipeline::ask('كم مشروعاً لديّ؟', $this->asker, new \App\Support\Ai\Ask\LiteLlmAskGenerator());

        $first = \App\Models\AiUsageEvent::query()->orderBy('started_at')->orderBy('id')->where('attempt', 1)->firstOrFail();
        $body  = json_decode((string) $sent, true);
        // النصُّ المُرسَل فعلاً بلا تهريبِ العربيّة — وهو ما يعدّه المزوّد
        $chars = mb_strlen((string) json_encode([$body['messages'], $body['tools']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $price = 0.001 / 1000 * 1_000_000;   // ميكرو لكلِّ رمز
        $this->assertGreaterThanOrEqual((int) floor(($chars / AskContext::CHARS_PER_TOKEN + $body['max_tokens']) * $price), (int) $first->estimate_micro);
    }
}
