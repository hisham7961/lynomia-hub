<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Models\Fabric\FabricEntityLink;
use App\Models\User;
use App\Support\Fabric\Identity\Desk;
use App\Support\Fabric\Identity\Pair;
use App\Support\Fabric\Identity\Sentences;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * تحويلُ مزوّد الدفع وحركتُه في البنك.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Reconcile/WhatFollowsFromWhatTest.php (ما يخصّ `payout` و`movement`)
 */
class WhichTransferIsAtTheBankTest extends TestCase
{
    use FabricWorld;
    use ThingsOfTheWorld;

    private ConnectSource $gate;

    private ConnectSource $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
        $this->gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
    }

    private function bankOf(string $payout, ?ConnectSource $gate = null): ?int
    {
        return $this->thingOf($this->ours, 'transfer', $gate ?? $this->gate, "p:{$payout}");
    }

    private function isAt(string $payout, string $movement): bool
    {
        $thing = $this->bankOf($payout);

        return $thing !== null && $thing === $this->thingOf($this->ours, 'transfer', $this->bank, "m:{$movement}");
    }

    public function test_a_reference_in_the_words_of_the_bank_is_enough_and_the_words_go_nowhere(): void
    {
        $this->pays($this->gate, '2026051', '2026-05-10', '250');
        $this->pays($this->gate, '2026052', '2026-05-11', '90');
        $this->pays($this->gate, '2026053', '2026-05-12', '40');
        // في المرجع، وفي النصّ المختوم كلمةً كاملةً ومبلغُه ناقصٌ برسم البنك، وفي النصّ مفرَّقاً
        $this->moves($this->bank, 'a', '2026-05-12', '250', ['reference' => 'TRF/po-2026051 GATE']);
        $this->moves($this->bank, 'b', '2026-05-13', '89.500', ['about' => 'تحويل وارد PO-2026052 من نور المخترعة']);
        $this->moves($this->bank, 'c', '2026-05-13', '40', ['about' => 'REF PO 2026053X']);
        $done = $this->look($this->ours, 'transfer');
        $this->assertSame([6, 0], [$done->linked, $done->asked]);
        $this->assertTrue($this->isAt('2026051', 'a') && $this->isAt('2026052', 'b') && $this->isAt('2026053', 'c'));
        $rows = (string) json_encode(DB::table('fabric_entity_links')->get(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('نور', $rows);
        $this->assertStringContainsString('PO-2026052', $rows);
        // ومرّةً ثانيةً لا شيءَ جديد
        $again = $this->look($this->ours, 'transfer');
        $this->assertSame([0, 0, 0, 0], [$again->linked, $again->asked, $again->withdrawn, $again->let]);
    }

    /** مرجعٌ قصير، وعملةٌ أخرى، وأيّامٌ بعيدة، وبعضُ كلمةٍ بمبلغٍ آخر: لا يُربط بها شيء */
    public function test_what_could_be_somebody_elses_is_not_linked(): void
    {
        $this->pays($this->gate, 'k1', '2026-05-10', '250', ['reference' => '1234567']);
        $this->moves($this->bank, 'a', '2026-05-11', '999', ['reference' => '1234567']);
        $this->pays($this->gate, 'k2', '2026-02-01', '70', ['reference' => 'PO-FARAWAY']);
        $this->moves($this->bank, 'b', '2026-05-11', '70', ['reference' => 'PO-FARAWAY']);
        $this->pays($this->gate, 'k3', '2026-05-10', '80', ['reference' => 'POPART']);
        $this->moves($this->bank, 'c', '2026-05-11', '81', ['reference' => 'XPOPARTX']);
        $this->pays($this->gate, 'k4', '2026-05-10', '60', ['reference' => 'PO-DOLLAR']);
        $this->moves($this->bank, 'd', '2026-05-11', '60', ['reference' => 'PO-DOLLAR', 'currency' => 'USD']);
        $done = $this->look($this->ours, 'transfer');
        $this->assertSame([0, 1], [$done->linked, $done->asked]);
        $question = $this->questions($this->ours)->sole();
        $this->assertSame(['reference_in_the_bank', Pair::LIKELY, ['currency_differs']], [$question->rule, $question->sureness, self::codes($question->against)]);
    }

    /** مبلغٌ واحدٌ في أيّامٍ قليلة: يُسأل عنه ولا يُربط، ولا يُسأل حيث لأحدهما ثانٍ */
    public function test_an_equal_amount_is_asked_about_and_only_where_there_is_one_on_each_side(): void
    {
        $this->pays($this->gate, 'k1', '2026-05-10', '123.450', ['reference' => null]);
        $this->moves($this->bank, 'a', '2026-05-14', '123.450');
        $this->pays($this->gate, 'k2', '2026-05-10', '50', ['reference' => null]);
        $this->moves($this->bank, 'b', '2026-05-11', '50');
        $this->moves($this->bank, 'c', '2026-05-12', '50');
        $this->pays($this->gate, 'k3', '2026-05-10', '77', ['reference' => null]);
        $this->moves($this->bank, 'd', '2026-05-25', '77');
        $this->pays($this->gate, 'k4', '2026-05-10', '33', ['reference' => null]);
        $this->moves($this->bank, 'e', '2026-05-11', '33', ['kind' => 'card']);
        $this->pays($this->gate, 'k5', '2026-05-10', '44', ['reference' => null, 'state' => 'failed']);
        $this->moves($this->bank, 'f', '2026-05-11', '44');
        $this->look($this->ours, 'transfer');
        $question = $this->questions($this->ours)->sole();
        $this->assertSame(['same_amount_and_day', 'm:a', '123.450000', 'KWD'], [$question->rule, $question->key, $this->amount($question->worth), $question->currency]);
        $this->assertFalse($this->isAt('k1', 'a'));

        $desk = $this->app->make(Desk::class);
        $told = $desk->question($this->owner, (string) $this->ours->id, $question->id);
        $this->assertSame([['same_amount', 'same_days'], true], [self::codes($told['for']), $told['may_decide']]);
        $this->assertSame(['تحويل k1', 'حركة a'], [$told['ours'][0]['name'], $told['theirs'][0]['name']]);
        $this->actingAs($this->owner);
        $desk->answer($this->owner, (string) $this->ours->id, $question->id, true, 'قارنّا الكشف', $told['seen']);
        $this->assertTrue($this->isAt('k1', 'a'));
        // ما قاله شخصٌ يبقى، ولا يُسأل عنه ثانية
        $this->look($this->ours, 'transfer');
        $this->assertTrue($this->isAt('k1', 'a'));
        $this->assertCount(0, $this->questions($this->ours));
    }

    /** حركةٌ ثانيةٌ تذكر المرجعَ نفسَه، وحركةٌ تذكر تحويلين: يقرّر شخص */
    public function test_a_second_one_that_names_the_same_waits_for_somebody(): void
    {
        $this->pays($this->gate, '2026051', '2026-05-10', '250');
        $this->moves($this->bank, 'a', '2026-05-11', '100', ['reference' => 'PO-2026051']);
        $this->look($this->ours, 'transfer');
        $this->assertTrue($this->isAt('2026051', 'a'));
        $this->moves($this->bank, 'b', '2026-05-12', '150', ['reference' => 'PO-2026051']);
        $this->look($this->ours, 'transfer');
        $this->assertSame(['m:b', ['two_in_one_origin']], [($question = $this->questions($this->ours)->sole())->key, self::codes($question->against)]);

        $this->pays($this->gate, '2026061', '2026-05-20', '10');
        $this->pays($this->gate, '2026062', '2026-05-20', '20');
        $this->moves($this->bank, 'c', '2026-05-21', '30', ['about' => 'PO-2026061 PO-2026062']);
        $this->look($this->ours, 'transfer');
        $this->assertNull($this->thingOf($this->ours, 'transfer', $this->bank, 'm:c'));
        $this->assertSame([['stands_more_than_once'], ['stands_more_than_once']], $this->questions($this->ours)->where('key', 'm:c')->map(static fn (FabricEntityLink $one): array => self::codes($one->against))->values()->all());
    }

    /** ما عُكس، وما يعكس، وما ذهب: لا يُربط. ورابطٌ ذهب دليلُه يُفكّ */
    public function test_what_was_taken_back_is_not_there_and_a_link_without_its_words_is_let_go(): void
    {
        $this->pays($this->gate, '2026051', '2026-05-10', '250');
        $this->moves($this->bank, 'a', '2026-05-11', '250', ['reference' => 'PO-2026051', 'state' => 'reversed']);
        $this->moves($this->bank, 'b', '2026-05-12', '250', ['reference' => 'PO-2026051']);
        $this->moves($this->bank, 'b2', '2026-05-12', '-250', ['reference' => 'PO-2026051', 'reverses_key' => 'b']);
        $this->assertSame(0, $this->look($this->ours, 'transfer')->linked);
        $this->moves($this->bank, 'c', '2026-05-13', '250', ['reference' => 'PO-2026051']);
        $this->look($this->ours, 'transfer');
        $this->assertTrue($this->isAt('2026051', 'c'));

        // البنكُ صحّح المرجع
        $this->moves($this->bank, 'c', '2026-05-13', '250', ['reference' => 'SALARY MAY'], '2026-05-14T10:00:00Z');
        $this->assertSame(1, $this->look($this->ours, 'transfer')->let);
        $this->assertFalse($this->isAt('2026051', 'c'));
    }

    public function test_one_company_never_finds_its_money_in_the_bank_of_another(): void
    {
        $theirs = $this->sourceOf($this->theirs, 'bank', ['kind' => 'bank_account']);
        $this->pays($this->gate, '2026051', '2026-05-10', '250');
        $this->moves($theirs, 'a', '2026-05-11', '250', ['reference' => 'PO-2026051']);
        $this->look($this->ours, 'transfer');
        $this->look($this->theirs, 'transfer');
        $this->assertSame(0, DB::table('fabric_entity_links')->count());
        // ولا في حسابِ مزوّد الدفع نفسِه
        $this->moves($this->gate, 'out', '2026-05-10', '250', ['reference' => 'PO-2026051']);
        $this->look($this->ours, 'transfer');
        $this->assertSame(0, DB::table('fabric_entity_links')->count());
    }

    /** من لا يرى البنوك لا يعرف أنّ هناك سؤالاً. ومن يراها ولا يرى رقمَ الحساب لا يقرأ نصَّ البنك */
    public function test_the_money_is_for_who_sees_the_banks_and_its_words_for_who_sees_the_account(): void
    {
        $this->pays($this->gate, 'k1', '2026-05-10', '123.450', ['reference' => null]);
        $this->moves($this->bank, 'a', '2026-05-14', '123.450', ['about' => 'تحويل من نور المخترعة']);
        $this->look($this->ours, 'transfer');
        $company = (string) $this->ours->id;
        $id = $this->questions($this->ours)->sole()->id;
        $desk = $this->app->make(Desk::class);
        $matrix = static fn (array $modules): array => ['matrix' => array_fill_keys($modules, ['v' => 1, 'e' => 1, 'fieldsec' => 1])];

        $sales = $this->reader([], [$this->ours], $matrix(['fin']));
        $this->assertSame(['order', 'product', 'customer'], Desk::kinds($sales, $company));
        $this->assertSame([['order' => 0, 'product' => 0, 'customer' => 0], 0], [Desk::counts($sales, $company), $desk->questions($sales, $company)['all']]);
        $this->assertNull($desk->question($sales, $company, $id));
        $seen = $desk->question($this->owner, $company, $id)['seen'];
        $this->assertRefused('is_unknown', fn () => $desk->answer($sales, $company, $id, true, 'سبب', $seen));
        $noBalance = $this->reader([], [$this->ours], $matrix(['fin', 'banks']) + ['field_rules' => ['banks' => ['balance' => 'hide']]]);
        $this->assertNull($desk->question($noBalance, $company, $id));

        $said = static fn (?User $reader): string => (string) json_encode($desk->question($reader, $company, $id), JSON_UNESCAPED_UNICODE);
        $noIban = $this->reader([], [$this->ours], $matrix(['fin', 'banks']) + ['field_rules' => ['banks' => ['iban' => 'hide']]]);
        $this->assertStringNotContainsString('نور', $said($noIban));
        $this->assertStringContainsString('لا يظهر لدورك', $said($noIban));
        $this->assertStringContainsString('نور المخترعة', $said($this->reader([], [$this->ours], $matrix(['fin', 'banks']))));

        // والقرارُ عنه لا يُذكر لمن لا يراه
        $change = $desk->answer($this->owner, $company, $id, false, 'ليس هو', $seen);
        $this->assertSame([1, 0], [$desk->decided($this->owner, $company)['all'], $desk->decided($sales, $company)['all']]);
        $this->assertRefused('is_unknown', fn () => $desk->undo($sales, $company, $change->id, 'سبب', 1));
        $this->assertSame(0, $desk->linked($sales, $company, 'transfer')['all']);
    }

    /** كلَّ ساعةٍ يُنظر حيث دخل شيء، ولا يُعاد النظرُ حيث لم يدخل */
    public function test_the_hour_looks_only_where_something_came_in(): void
    {
        $this->pays($this->gate, '2026051', '2026-05-10', '250');
        $this->travelTo('2026-06-02 15:00:00');
        $this->assertSame(0, $this->look($this->ours, 'transfer', CarbonImmutable::now('UTC')->subHours(3))->linked);
        $this->moves($this->bank, 'a', '2026-05-11', '250', ['reference' => 'PO-2026051']);
        $this->artisan('hub:fabric-match', ['--new' => true])->expectsOutputToContain('رُبط 2')->assertExitCode(0);
        $this->assertTrue($this->isAt('2026051', 'a'));
        $this->assertSame('كشف البنك يذكر مرجع التحويل', Sentences::RULES['reference_in_the_bank']);
    }
}
