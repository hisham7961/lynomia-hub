<?php

namespace Tests\Feature\Fabric;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Fabric\Authority\Authorities;
use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Authority\WhatItWouldChange;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;

/** «كم طُلب في متاجرنا؟» و«ما الذي لا يتّفق؟»: رقمُ المساعد رقمُ الشاشة، ومجموعٌ لم يعتمده أحدٌ لا يُنشر، وما كتبه البنكُ لا يصل النموذج */
class AskedAboutTheStoresTest extends AskReadyCase
{
    use FabricWorld, MoneyOnItsWay, ReadsAPage, RefreshDatabase, ThingsOfTheWorld;

    private const MAY = ['period' => 'last_month'];

    private const TOOLS = ['hub_stores_ordered', 'hub_source_cases'];

    private OdooCompany $books;

    private bool $isSeeded = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-10 09:00:00');
        $this->openTheFabric();
        $this->asker = $this->scopedUser('ours@ask.local', [(string) $this->ours->id]);
        $this->asker->role->forceFill(['matrix' => array_map(static fn (array $may): array => $may + ['fieldsec' => 1], $this->asker->role->matrix)])->save();
        $this->shop->update(['name' => 'متجر الواحة', 'given_at' => '2026-01-01 08:00:00']);
        $this->other->update(['name' => 'سوق الخليج', 'kind' => 'marketplace', 'given_at' => '2026-01-01 08:00:00']);
        $gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
        $this->books = $this->booksOf($this->ours);
        $this->allWasRead();
        $this->ordered($this->shop, '1', '1200.500', '2026-05-04', ['number' => '#1', 'refs' => ['marketplace' => 'm1']]);
        $this->ordered($this->shop, '2', '7', '2026-05-20', ['number' => '#2']);
        $this->ordered($this->other, 'm1', '1200.500', '2026-05-04');
        $this->ordered($this->other, 'm9', '30', '2026-05-20');
        $this->booked($this->books, '2', '5', ['order_day' => '2026-05-20']);
        $this->paidOut($gate, 'po-1', '294', '2026-05-14', [], ['reference' => 'PAY2026', 'expected_on' => '2026-05-14']);
        $this->moves($bank, 'm-1', '2026-05-14', '290.500', ['reference' => 'PAY2026', 'about' => 'تحويل من نور المخترعة']);
        // حركةٌ قال البنكُ إنها تحويلُ بوّابةٍ ولا تحويلَ لها
        $this->moves($bank, 'm-2', '2026-05-15', '81', ['reference' => 'SECRETREF77', 'about' => 'إيداع من سالم المخترع', 'kind' => 'payout']);
        $this->reconciled('2026-05-14', '2026-05-16');
    }

    /** أساسُ الاختبارين يزرعان النواةَ نفسَها: مرّةً */
    protected function seedCore(): void
    {
        if (! $this->isSeeded) parent::seedCore();
        $this->isSeeded = true;
    }

    private function approved(): void
    {
        $ids = [(string) $this->shop->id, (string) $this->other->id];
        $its = $this->app->make(WhatItWouldChange::class)->of($this->owner, (string) $this->ours->id, Facts::ORDERED, '2026-05-01', null, $ids);
        $this->app->make(Authorities::class)->decide($this->owner, (string) $this->ours->id, Facts::ORDERED, '2026-05-01', null, $ids, 'المتجر أصل الطلب', $its['seen'], $its['compared']);
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function ask(string $tool, string $answer, array $args = []): array
    {
        $said = ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]];

        return AskPipeline::ask('ما الوضع؟', $this->asker, new ScriptedGenerator([['kind' => 'tool', 'tool' => $tool, 'args' => $args], $said, $said]));
    }

    /** @return list<string> */
    private function offered(User $u): array
    {
        return array_values(array_intersect(self::TOOLS, array_keys(AskToolRegistry::current()->offered($u, AskTools::catalog($u)))));
    }

    public function test_the_figure_is_the_screens(): void
    {
        // بلا متكلم: لكلِّ متجرٍ رقمُه باسمه، ولا مجموعَ يُقاس
        $r = AskTools::run('hub_stores_ordered', self::MAY, $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([['سوق الخليج', '1230.500', 2, 'وحده'], ['متجر الواحة', '1207.500', 2, 'وحده']], array_map(static fn (array $x): array => [$x['store'], $x['ordered'], $x['orders'], $x['place']], $r['rows']));
        $this->assertSame(['المطلوب في سوق الخليج وحدَه', 'المطلوب في سوق الخليج وحدَه — عددُ الطلبات', 'المطلوب في متجر الواحة وحدَه', 'المطلوب في متجر الواحة وحدَه — عددُ الطلبات'], array_column($r['measured'], 'label'));
        $this->assertStringContainsString('لا مجموعَ هنا: لم يُعتمد متكلم', (string) $r['note']);

        $this->approved();
        $r = AskTools::run('hub_stores_ordered', self::MAY, $this->asker);
        $this->assertSame(['1237.500', '3', '1'], array_column($r['measured'], 'value'), 'الطلبُ في متجرين يُعدّ مرّة');
        $this->assertSame(['2026-05-01', '2026-05-31'], [$r['measured'][0]['period']['from'], $r['measured'][0]['period']['to']]);
        $this->assertStringContainsString('المعتمَد: متجر الواحة، سوق الخليج.', (string) $r['note']);
        $this->assertStringContainsString('1,237.500 د.ك', self::words($this->actingAs($this->asker)->get($r['measured'][0]['source'])->assertOk()->getContent()), 'الشاشةُ خلف الرقم تقول الرقمَ نفسَه');

        // أيّامٌ قُرئت ولا طلبَ فيها: صفرُ طلباتٍ، ولا مبلغَ يُقال
        $r = AskTools::run('hub_stores_ordered', ['from' => '2026-06-01', 'to' => '2026-06-02'], $this->asker);
        $this->assertSame([[null, 0], [null, 0]], array_map(static fn (array $x): array => [$x['ordered'], $x['orders']], $r['rows']));
        $this->assertSame([['count', '0']], array_map(static fn (array $x): array => [$x['unit'], $x['value']], $r['measured']));
        foreach ([['from' => '2026-05-01'], ['from' => '2026-05-09', 'to' => '2026-05-01'], ['from' => 'أمس', 'to' => 'اليوم'], ['period' => 'month', 'from' => '2026-05-01', 'to' => '2026-05-02'], ['period' => 'custom']] as $bad) $this->assertFalse(AskTools::run('hub_stores_ordered', $bad, $this->asker)['ok'], (string) json_encode($bad));
    }

    /** النموذجُ يجمع متجرين ولم يُعتمد من يتكلم: المجموعُ لم يقسه أحد */
    public function test_a_sum_nobody_approved_is_not_published(): void
    {
        $ok = $this->ask('hub_stores_ordered', 'طُلب في متجر الواحة 1,207.500 د.ك وفي سوق الخليج 1,230.500 د.ك، ولا يُجمعان [#1].', self::MAY);
        $this->assertTrue($ok['ok'], (string) $ok['message']);
        $this->assertStringContainsString('1,207.500', (string) $ok['answer']);

        $bad = $this->ask('hub_stores_ordered', 'طُلب في متاجركم 2,438.000 د.ك [#1].', self::MAY);
        $this->assertStringNotContainsString('2,438', (string) $bad['answer']);

        $this->approved();
        $this->assertStringContainsString('1,237.500', (string) $this->ask('hub_stores_ordered', 'طُلب في متاجركم 1,237.500 د.ك في 3 طلبات [#1].', self::MAY)['answer']);
    }

    public function test_the_cases_are_the_screens_and_no_word_of_the_bank_is_told(): void
    {
        $r = AskTools::run('hub_source_cases', [], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([['تحويل PAY2026', 'بوابة الدفع', '294.000', '290.500', '3.500', 'KWD']], array_map(static fn (array $x): array => [$x['about'], $x['source'], $x['expected'], $x['observed'], $x['difference'], $x['currency']], $r['rows']));
        $this->assertSame(['1', '1', '0', '1'], array_column($r['measured'], 'value'), 'تنتظر، ولا يُحكم فيها، ومفسَّرة، وأسئلة');
        $words = self::words($this->actingAs($this->asker)->get($r['measured'][0]['source'])->assertOk()->getContent());
        foreach (['تحويل PAY2026', 'ما قيّده البنك أقل بـ3.500 د.ك'] as $said) $this->assertStringContainsString($said, $words, $said);
        // حركةُ البنك بيومها لا بمرجعها، ومرجعُها على الشاشة لمن يراه
        $unsure = AskTools::run('hub_source_cases', ['show' => 'unsure'], $this->asker);
        $this->assertSame([['حركةُ بنكٍ يوم 2026-05-15', null, '81.000']], array_map(static fn (array $x): array => [$x['about'], $x['expected'], $x['observed']], $unsure['rows']));
        $this->assertStringContainsString('SECRETREF77', self::words($this->get($unsure['measured'][1]['source'])->assertOk()->getContent()));
        $all = (string) json_encode([$r, $unsure, AskTools::run('hub_source_cases', ['kind' => 'payout_bank'], $this->asker)], JSON_UNESCAPED_UNICODE);
        foreach (['نور المخترعة', 'سالم المخترع', 'SECRETREF77', 'm-1'] as $never) $this->assertStringNotContainsString($never, $all, $never);

        // ومن لا يرى البنكَ لا يعرف أنّ فيه حالة، ويُقال له ما لا يراه
        $u = $this->scopedUser('fin@ask.local', [(string) $this->ours->id], ['fin']);
        $r = AskTools::run('hub_source_cases', [], $u);
        $this->assertSame([[], '0'], [$r['rows'], $r['measured'][0]['value']]);
        $this->assertStringContainsString('لا يرى هذا القارئُ طرفي: الطلب ودفعته، التحويل وما فيه، التحويل والبنك.', (string) $r['note']);
        $this->assertFalse(AskTools::run('hub_source_cases', ['kind' => 'payout_bank'], $u)['ok']);
    }

    /** والمحفوظُ يُفحص بحقِّ اليوم: سُحب الحقُّ فذهب الجوابُ وأرقامُه */
    public function test_a_kept_answer_is_looked_at_again(): void
    {
        $its = [
            'hub_stores_ordered' => ['طُلب في متجر الواحة 1,207.500 د.ك [#1].', self::MAY, 'store_sales', '1207.500', ['fin' => ['v' => 0]]],
            // يبقى له المالُ ويُسحب البنكُ وحدَه: العددُ كان منه
            'hub_source_cases' => ['تحويل PAY2026 نقص منه 3.500 د.ك [#1].', [], 'source_review', '1', ['banks' => ['v' => 0]]],
        ];
        foreach ($its as $tool => [$answer, $args, $screen, $value, $lost]) {
            $r = $this->ask($tool, $answer, $args);
            $this->assertTrue($r['ok'], $tool . ': ' . $r['message']);
            $kept = AskMemory::record($this->asker, null, 'ما الوضع؟', $r);
            $turn = AskMemory::turns($this->asker, $kept)[0];
            $this->assertSame($screen, $turn['figures'][0]['screen']['name']);
            $this->assertNotNull($turn['answer']);
            $role = $this->asker->role;
            [$had, $matrix] = [$role->matrix, $role->matrix];
            $role->forceFill(['matrix' => $lost + $matrix])->save();
            $after = AskMemory::turns($this->asker->fresh(), $kept)[0];
            $this->assertSame([null, []], [$after['answer'], $after['figures']], $tool);
            foreach (['الواحة', 'PAY2026', "\"{$value}\""] as $never) $this->assertStringNotContainsString($never, (string) json_encode($after, JSON_UNESCAPED_UNICODE), $tool);
            $role->forceFill(['matrix' => $had])->save();
            $this->asker = $this->asker->fresh();
        }
        // وأُطفئت مرآةُ أودو وحدَها: ذهب نوعُها، وأسئلةُ الربط كلُّها ما زالت له
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $still = fn (string $kind): bool => AskToolRegistry::current()->stillVisible($this->asker, 'hub_source_cases', [], ['companies' => [(string) $this->ours->id], 'kinds' => [$kind], 'asked' => ['order']]);
        $this->assertSame([true, false], [$still('payout_bank'), $still('order_books')]);
    }

    public function test_the_door_is_the_screens(): void
    {
        $this->assertSame(self::TOOLS, $this->offered($this->asker));

        // شركةٌ أخرى
        $this->ordered($this->strange, 's1', '88', '2026-05-04');
        $b = $this->scopedUser('theirs@ask.local', [(string) $this->theirs->id]);
        foreach (self::TOOLS as $tool) {
            $r = AskTools::run($tool, ['company' => 'شركتنا المخترعة'], $b);
            foreach (['شركتنا', 'الواحة', 'PAY2026', '1207'] as $never) $this->assertStringNotContainsString($never, (string) json_encode([$r['rows'], $r['measured'], $r['note']], JSON_UNESCAPED_UNICODE));
            $this->assertFalse(AskToolRegistry::current()->stillVisible($b, $tool, [], ['companies' => [(string) $this->ours->id], 'kinds' => [], 'asked' => []]));
        }
        $this->assertSame(['88.000'], array_column(AskTools::run('hub_stores_ordered', self::MAY, $b)['rows'], 'ordered'));

        // بلا الوحدة، ثم بإجماليٍّ محجوب، ثم بقدرةٍ مطفأة
        $this->assertSame([], $this->offered($this->scopedUser('tasks@ask.local', [(string) $this->ours->id], ['tasks'])));
        $hidden = $this->scopedUser('hidden@ask.local', [(string) $this->ours->id]);
        $hidden->role->forceFill(['field_rules' => ['fin' => ['total' => 'hide']]])->save();
        $this->assertSame([], $this->offered($hidden->fresh()));
        foreach (self::TOOLS as $tool) $this->assertFalse(AskTools::run($tool, [], $hidden->fresh())['ok']);
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->assertSame([], $this->offered($this->asker->fresh()));
        foreach (self::TOOLS as $tool) $this->assertFalse(AskTools::run($tool, [], $this->asker->fresh())['ok']);
    }
}
