<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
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

    /** من صفحة المحادثة نفسِها: معرّفُ سجلٍّ صحيحٌ، ومن ليس له لا يصله منه شيء ولا يُميَّز عن معرّفٍ لا وجودَ له */
    public function test_ومن_لا_يراه_لا_يصله_من_السجلِّ_شيءٌ_ولو_طُلب_بمعرّفه(): void
    {
        $theirs = (string) Project::query()->where('company_id', $this->beta->id)->orderBy('id')->value('id');
        $seen = [];
        foreach (['صاحبُه' => $this->scopedUser('beta@ask.local', [$this->beta->id]), 'غيرُه' => $this->asker] as $who => $u) {
            foreach ([$theirs, '00000000-0000-4000-8000-000000000000'] as $id) {
                $gen = new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_record', 'args' => ['module' => 'projects', 'id' => $id]], ['kind' => 'answer', 'answer' => 'انتهيت.', 'sources' => []]]);
                $this->app->instance(AskGenerator::class, $gen);
                $this->actingAs($u)->post(route('ask.run'), ['q' => 'ما حالُ هذا المشروع؟'])->assertOk();
                $seen[$who][] = $gen;
            }
        }
        $this->assertStringContainsString('889977', $seen['صاحبُه'][0]->everythingSeen(), 'صاحبُه يقرؤه: فالمعرّفُ صحيحٌ والقراءةُ تعمل');
        $this->assertStringNotContainsString('889977', $seen['غيرُه'][0]->everythingSeen());
        $said = fn (ScriptedGenerator $g) => json_encode($g->seenEnvelopes[1]['history'], JSON_UNESCAPED_UNICODE);
        $this->assertSame($said($seen['غيرُه'][1]), $said($seen['غيرُه'][0]), 'ما ليس له وما لا وجودَ له سواء');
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
