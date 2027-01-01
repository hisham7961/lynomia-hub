<?php

namespace Tests\Feature\Law;

use App\Models\Document;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Support\Law\EntityPage;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Gaps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** E-068: تعاقبُ المناصب ودورةُ حياة الكيان حقائقُ بيومها ووثيقتها. ولا نصابَ ولا مدّةَ نظامية: هذه تنتظر محامياً */
class LifeCourseTest extends TestCase
{
    use LawFixture;
    use RefreshDatabase;

    private LegalEntity $e;

    private string $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
        $this->actingAs($this->owner);
        $this->e = $this->entity();
        $this->linked($this->e, $this->co);
        $this->doc = 'files:' . Document::create(['name' => 'شهادةُ السجل', 'company_id' => $this->co->id])->id;
    }

    private function say(string $key, array $value, string $from, ?string $source = ''): LegalEntityFact
    {
        return FactBook::record($this->owner, $this->e, $key, $value, ['from' => $from, 'source' => $source === '' ? $this->doc : $source]);
    }

    /** @return array<string, list<string>> */
    private function course(?\App\Models\User $u = null, string $day = '2027-03-10'): array
    {
        $u ??= $this->owner;
        $out = [];
        foreach (EntityPage::file($u, $this->e, $day)['course'] as $c) $out[$c['title']] = array_map(fn (array $s) => $s['text'] . '|' . $s['from'] . '|' . $s['to'], $c['steps']);

        return $out;
    }

    public function test_a_new_holder_ends_the_one_before_him_and_the_succession_is_read_in_order(): void
    {
        $this->say('office', ['role' => 'general_manager', 'name' => 'سالم'], '2020-01-01');
        $this->say('office', ['role' => 'chair', 'name' => 'نورة'], '2020-01-01');
        $this->say('office', ['role' => 'general_manager', 'name' => 'هدى'], '2024-06-01');
        $this->assertSame(['سالم|2020-01-01|2024-05-31', 'هدى|2024-06-01|'], $this->course()['المدير العام']);
        $this->assertArrayNotHasKey('رئيس مجلس الإدارة', $this->course(), 'من لم يسبقه أحدٌ يُقرأ في بنده');
        $this->assertSame([], $this->course(day: '2022-01-01'), 'يومٌ مضى لا يعرف ما بعده');
        $now = FactBook::on($this->e, '2027-03-10', true)->where('fact_key', 'office');
        $this->assertEqualsCanonicalizing(['هدى', 'نورة'], $now->map(fn (LegalEntityFact $f) => $f->said()['name'])->values()->all());
    }

    public function test_two_seats_of_one_role_stand_together(): void
    {
        $this->say('office', ['role' => 'signatory', 'name' => 'سالم', 'seat' => 'عقود'], '2020-01-01');
        $this->say('office', ['role' => 'signatory', 'name' => 'هدى', 'seat' => 'بنوك'], '2021-01-01');
        $this->assertCount(2, FactBook::on($this->e, '2027-03-10', true)->where('fact_key', 'office'));
    }

    public function test_neither_a_stage_nor_an_office_nor_a_successor_is_written_without_its_paper(): void
    {
        foreach (['life_stage' => ['stage' => 'formed'], 'office' => ['role' => 'chair', 'name' => 'نورة'], 'successor' => ['side' => 'to', 'how' => 'merger', 'name' => 'شركةٌ أخرى']] as $key => $value) {
            $this->assertArrayHasKey('source', $this->refusal(fn () => $this->say($key, $value, '2020-01-01', null)), $key);
            $talk = 'decisions:' . \App\Models\Decision::create(['title' => 'قيل في اجتماع', 'company_id' => $this->co->id])->id;
            $this->assertArrayHasKey('source', $this->refusal(fn () => $this->say($key, $value, '2020-01-01', $talk)), 'والقرارُ كلامٌ لا وثيقة: ' . $key);
            $this->assertSame($key, $this->say($key, $value, '2020-01-01')->fact_key);
        }
        $this->actingAs($this->owner)->get(route('law.fact', ['of' => 'entity', 'id' => $this->e->id, 'key' => 'life_stage']))->assertOk()->assertSee('لا تُحفظ بلا وثيقتها');
    }

    public function test_the_stages_are_read_in_order_and_formed_is_the_first_of_them(): void
    {
        $this->say('life_stage', ['stage' => 'suspended', 'number' => '77'], '2022-01-01');
        $this->assertArrayHasKey('value.stage', $this->refusal(fn () => $this->say('life_stage', ['stage' => 'formed'], '2023-01-01')));
        $this->say('life_stage', ['stage' => 'formed'], '2019-05-01');
        $this->say('life_stage', ['stage' => 'liquidating'], '2025-01-01');
        $this->assertSame(['تأسَّس|2019-05-01|2021-12-31', 'أُوقف|2022-01-01|2024-12-31', 'دخل التصفية|2025-01-01|'], $this->course()['دورة حياته']);
        $this->assertArrayHasKey('value.stage', $this->refusal(fn () => $this->say('life_stage', ['stage' => 'suspended'], '2019-01-01')), 'ولا شيءَ قبل تأسيسه');
    }

    public function test_the_file_says_when_its_state_and_its_papers_disagree_and_moves_neither(): void
    {
        $gap = fn () => collect(EntityPage::file($this->owner, $this->e->refresh(), '2027-03-10')['gaps'])->firstWhere('key', 'life_stage');
        $this->assertNull($gap(), 'كيانٌ قائمٌ لا يُسأل عن مرحلته');
        $this->e->forceFill(['status' => 'suspended'])->save();
        $this->assertSame('unknown', $gap()['state'] ?? null);
        $this->say('life_stage', ['stage' => 'liquidating'], '2025-01-01');
        $this->assertSame('short', $gap()['state'] ?? null);
        $this->assertSame('suspended', $this->e->refresh()->status, 'المرحلةُ لا تغيّر حالَ الملفّ');
        $this->e->forceFill(['status' => 'liquidating'])->save();
        $this->assertNotContains($gap()['state'] ?? null, ['short', 'unknown']);
        $this->assertArrayHasKey('short', Gaps::STATES);
    }

    public function test_who_does_not_read_the_private_sees_the_stages_and_no_names(): void
    {
        $this->say('office', ['role' => 'general_manager', 'name' => 'سالم'], '2020-01-01');
        $this->say('office', ['role' => 'general_manager', 'name' => 'هدى'], '2024-06-01');
        $this->say('successor', ['side' => 'to', 'how' => 'merger', 'name' => 'المجموعةُ الأخرى'], '2026-01-01');
        $this->say('life_stage', ['stage' => 'formed'], '2019-05-01');
        $this->say('life_stage', ['stage' => 'suspended'], '2024-01-01');
        $u = $this->person();
        $this->assertSame(['دورة حياته'], array_keys($this->course($u)));
        $html = $this->actingAs($u)->get(route('law.entity', $this->e->id))->assertOk()->assertSee('أُوقف')->getContent();
        foreach (['سالم', 'هدى', 'المجموعةُ الأخرى'] as $x) $this->assertMaskedValueAbsent($x, (string) $html);
        $this->actingAs($this->person(only: [$this->sister->id]))->get(route('law.entity', $this->e->id))->assertNotFound();
        $this->phone($u);
        $words = $this->words($this->getJson('/api/mobile/v1/ops/law/entities/' . $this->e->id)->assertOk());
        $this->assertStringContainsString('أُوقف', $words);
        foreach (['سالم', 'هدى'] as $x) $this->assertStringNotContainsString($x, $words);
    }
}
