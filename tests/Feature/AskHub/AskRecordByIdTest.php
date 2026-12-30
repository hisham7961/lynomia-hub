<?php

namespace Tests\Feature\AskHub;

use App\Models\Project;
use App\Support\Ai\Ask\AskPipeline;

/** **قراءةُ سجلٍّ بمعرّفه عبر المنسّق**: معرّفاتُ Hub نصّيّة (UUID)، فلا يُرَدّ المعرّفُ لأنّه ليس عدداً */
class AskRecordByIdTest extends AskReadyCase
{
    public function test_سجلٌّ_في_نطاقه_يُقرأ_بمعرّفه(): void
    {
        $id = (string) Project::query()->where('company_id', $this->alpha->id)->orderBy('id')->value('id');
        $gen = new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_record', 'args' => ['module' => 'projects', 'id' => $id]],
            ['kind' => 'answer', 'answer' => 'المشروعُ قائم [#1].', 'sources' => [1]],
        ]);
        $r = AskPipeline::ask('ما حالُ هذا المشروع؟', $this->asker, $gen);

        $this->assertTrue($r['ok'], (string) $r['failure']);
        $this->assertSame([$id], $r['sources'][0]['ids']);
        $this->assertStringContainsString('771234', $gen->everythingSeen(), 'السجلُّ لم يُقرأ: رُدّ معرّفُه لأنّه ليس عدداً');
    }

    public function test_ومعرّفٌ_مشوّهٌ_يُردّ_قبل_الاستعلام(): void
    {
        foreach ([['id' => ['x']], ['id' => str_repeat('a', 65)], ['id' => "1' or 1=1"], ['id' => '']] as $bad) {
            $this->assertSame('معرّفٌ غيرُ صالح', AskPipeline::authorize('hub_record', ['module' => 'projects'] + $bad, $this->asker), json_encode($bad));
        }
        $this->assertNull(AskPipeline::authorize('hub_record', ['module' => 'projects', 'id' => (string) \Illuminate\Support\Str::uuid()], $this->asker));
        $this->assertNull(AskPipeline::authorize('hub_record', ['module' => 'projects', 'id' => 12], $this->asker));
    }
}
