<?php

namespace Tests\Feature\Review27;

use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Verify\Checks\FiguresFromTheData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;

/** مراجعةٌ مستقلّةٌ لدفعة 5r: ما يعرضه الخادمُ مع الجواب (C-021)، وفحصُ أرقام الملخّص (C-045) */
class AskReviewTest extends AskReadyCase
{
    public function test_جدولُ_الفواتير_يعرض_دينارين_ودولارين_رقماً_واحداً_بلا_عملة(): void
    {
        foreach ([['F1', 'د.ك'], ['F2', 'دولار']] as [$no, $cur]) {
            DB::table('fin_documents')->insert(['id' => (string) Str::uuid(), 'doc_no' => $no, 'kind' => 'فاتورة', 'total' => 500, 'currency' => $cur, 'company_id' => $this->alpha->id, 'date' => '2026-01-01', 'created_at' => now(), 'updated_at' => now()]);
        }
        $gen = new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'fin']], ['kind' => 'answer', 'answer' => 'هذه الفواتير.', 'sources' => [1]]]);
        $r = AskPipeline::ask('اعرض الفواتير', $this->asker, $gen);
        $this->assertTrue($r['ok'], (string) $r['message']);
        $b = $r['blocks'][0];
        $this->assertSame('table', $b['kind']);
        $this->assertContains('total', array_column($b['columns'], 'key'));
        $this->assertStringContainsString('دولار', (string) json_encode($b, JSON_UNESCAPED_UNICODE));
    }

    public function test_مجموعُ_دينارٍ_ودولارٍ_يمرّ_في_فحص_الملخّص_كأنه_محسوب(): void
    {
        $data = ['reports' => [['n' => 1, 'done' => 'صرفنا 140 دينار'], ['n' => 2, 'done' => 'صرفنا 260 دولار']]];
        $this->assertNotNull(FiguresFromTheData::note('مجموع المصروف 400 دولار.', $data));
    }
}
