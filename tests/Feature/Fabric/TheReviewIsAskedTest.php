<?php

namespace Tests\Feature\Fabric;

use App\Models\Fabric\FabricEntityLink;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Desk;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * الأسئلةُ وطرفاها وأجوبتُها، ومن يُقال له ماذا.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Identity/TheReviewIsAskedTest.php (على الخدمة لا على بابها)
 */
final class TheReviewIsAskedTest extends TestCase
{
    use FabricWorld, RefreshDatabase, ThingsOfTheWorld;

    private Desk $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
        $this->openTheFabric();
        $this->desk = $this->app->make(Desk::class);
        $this->actingAs($this->owner);
    }

    public function test_a_question_shows_both_sides_and_what_speaks_for_it_and_a_yes_ends_it(): void
    {
        $this->alike('Rose night cream');
        $told = $this->desk->questions($this->owner, (string) $this->ours->id, 'product');
        $question = $told['rows'][0];
        $this->assertSame([1, ['order' => 0, 'product' => 1, 'customer' => 0, 'transfer' => 0]], [$told['all'], Desk::counts($this->owner, (string) $this->ours->id)]);
        $this->assertSame([['like_name'], []], [self::codes($question['for']), $question['against']]);
        $this->assertSame([$question['ours'][0]['name'], $question['theirs'][0]['name']], [$question['for'][0]['ours'], $question['for'][0]['theirs']], 'ما يقوله الشيءُ في جهته');
        $this->assertTrue($question['may_decide']);

        $answer = fn (string $why = 'نظرنا إليهما', ?string $seen = null) => $this->desk->answer($this->owner, (string) $this->ours->id, $question['id'], true, $why, $seen ?? $question['seen']);
        $this->assertRefused('without_a_reason', fn () => $answer(' '));
        $this->assertRefused('changed_meanwhile', fn () => $answer(seen: str_repeat('0', 32)));
        $answer();
        $this->assertRefused('answered_already', fn () => $answer());
        $this->assertSame(0, $this->desk->questions($this->owner, (string) $this->ours->id)['all']);

        $linked = $this->desk->linked($this->owner, (string) $this->ours->id, 'product', 'rose')['rows'];
        $this->assertCount(2, $linked[0]['parts']);
        $this->assertSame(0, $this->desk->linked($this->owner, (string) $this->ours->id, 'product', 'لا شيء بهذا الاسم')['all']);
        $decided = $this->desk->decided($this->owner, (string) $this->ours->id)['rows'];
        $this->assertSame([true, 'نظرنا إليهما', $this->owner->name, 1, 1], [$decided[0]['may_undo'], $decided[0]['why'], $decided[0]['by'], count($decided[0]['parts']), count($decided[0]['with'])]);
        $this->desk->undo($this->owner, (string) $this->ours->id, $decided[0]['id'], 'أخطأنا', $decided[0]['lock']);
        $this->assertSame(1, $this->desk->questions($this->owner, (string) $this->ours->id)['all']);
    }

    /** يعتمد الشخصُ ما رآه: سعرٌ أو اسمٌ تغيّر بين العرض والجواب يردّ الجواب، ولو لم يتحرّك الشيء */
    public function test_what_changed_between_the_page_and_the_answer_refuses_the_answer(): void
    {
        $this->alike('Rose night cream');
        $question = $this->desk->questions($this->owner, (string) $this->ours->id)['rows'][0];
        $this->offers($this->other, 'p2', ['name' => 'Rose night cream', 'price' => '95'], '2026-03-04T10:00:00Z');
        $this->assertRefused('changed_meanwhile', fn () => $this->desk->answer($this->owner, (string) $this->ours->id, $question['id'], true, 'نظرنا', $question['seen']));
        $this->assertSame(FabricEntityLink::PROPOSED, FabricEntityLink::query()->findOrFail($question['id'])->state);
    }

    public function test_what_is_of_another_company_is_not_there_whatever_is_said_with_it(): void
    {
        $second = $this->sourceOf($this->theirs, 'second');
        $this->offers($this->strange, 'x1', ['name' => 'Rose night cream']);
        $this->offers($second, 'y1', ['name' => 'Rose night cream']);
        $this->look($this->theirs, 'product');
        $foreign = $this->questions($this->theirs)->sole();
        $change = $this->things()->reject($foreign, $this->decides($foreign->fabric_entity_id));
        $this->things()->undo($change, $this->decides($foreign->fabric_entity_id));
        $foreign = $this->questions($this->theirs)->sole();
        $reader = $this->decider([$this->ours]);
        [$ours, $theirs] = [(string) $this->ours->id, (string) $this->theirs->id];
        $seen = $this->desk->question($this->owner, $theirs, $foreign->id)['seen'];

        foreach ([$ours, $theirs] as $company) {
            $this->assertNull($this->desk->question($reader, $company, $foreign->id));
            $this->assertNull($this->desk->thing($reader, $company, $foreign->fabric_entity_id));
            $this->assertRefused('is_unknown', fn () => $this->desk->answer($reader, $company, $foreign->id, true, 'سبب', $seen));
            $this->assertRefused('is_unknown', fn () => $this->desk->answerSeveral($reader, $company, [$foreign->id => $seen], false, 'سبب'));
            $this->assertRefused('is_unknown', fn () => $this->desk->split($reader, $company, $foreign->fabric_entity_id, [1], 'سبب', $seen));
        }
        $this->assertRefused('hidden_side', fn () => $this->desk->undo($reader, $theirs, $change->id, 'سبب', 1));
        $this->assertRefused('is_unknown', fn () => $this->desk->undo($reader, $ours, $change->id, 'سبب', 1));
        foreach (['questions', 'decided'] as $list) $this->assertSame([], $this->desk->{$list}($reader, $theirs)['rows'], $list);
        $this->assertSame([], $this->desk->linked($reader, $theirs, 'product')['rows']);
        $this->assertSame(FabricEntityLink::PROPOSED, $foreign->fresh()->state);
    }

    public function test_who_may_not_see_a_side_sees_that_there_is_one_and_decides_nothing(): void
    {
        $books = $this->booksOf($this->ours);
        $this->article($books, 'كريم في أودو', 'ABC', '9501101530010');
        $this->offers($this->shop, 'p1', ['sku' => 'ABC', 'barcode' => self::BAR_CODE, 'name' => 'Rose cream']);
        $this->look($this->ours, 'product');
        $question = $this->questions($this->ours)->sole();
        // المرآةُ أُطفئت بعدها: طرفُ أودو لا يظهر لأحد
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->ours->id, false, 'تجربة');
        $reader = $this->decider([$this->ours]);
        $told = $this->desk->question($reader, (string) $this->ours->id, $question->id);
        $this->assertSame([false, false], [$told['may_decide'], $told['is_whole']]);
        $all = (string) json_encode($told, JSON_UNESCAPED_UNICODE);
        foreach (['كريم في أودو', '9501101530010', '09501101530010'] as $never) $this->assertStringNotContainsString($never, $all);
        $this->assertRefused('hidden_side', fn () => $this->desk->answer($reader, (string) $this->ours->id, $question->id, true, 'سبب', $told['seen']));
        $this->assertRefused('hidden_side', fn () => $this->desk->answerSeveral($reader, (string) $this->ours->id, [$question->id => $told['seen']], false, 'سبب'));

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->ours->id, true, 'تجربة');
        $told = $this->desk->question($reader, (string) $this->ours->id, $question->id);
        $this->assertStringContainsString('كريم في أودو', (string) json_encode($told, JSON_UNESCAPED_UNICODE));
        $this->desk->answer($reader, (string) $this->ours->id, $question->id, false, 'سبب', $told['seen']);
        $this->assertCount(0, $this->questions($this->ours));
    }

    /** اسمُ العميل في أودو لمن يرى أسماءَ العملاء وحدَه، ومن لا يراه لا يفصله */
    public function test_a_customers_name_in_odoo_is_for_who_sees_customers(): void
    {
        $books = $this->booksOf($this->ours);
        [$noor, $sami] = [$this->partner($books, 'نور المخترعة'), $this->partner($books, 'سامي المخترع')];
        foreach ([['1', 'noor@customer.example', $noor], ['2', 'noor@customer.example', $noor], ['3', 'sami@customer.example', $sami]] as [$key, $who, $partner]) {
            $this->sells($this->shop, "10{$key}", ['customer' => $this->customer($who)]);
            $this->booked($books, "10{$key}", '12.5', ['partner_odoo_id' => $partner]);
        }
        $this->look($this->ours, 'order');
        $this->look($this->ours, 'customer');
        $thing = $this->thingOf($this->ours, 'customer', $books, (string) $noor);
        [$sees, $not] = [$this->decider([$this->ours], ['clients']), $this->decider([$this->ours])];
        $hidden = $this->decider([$this->ours], ['clients'], ['field_rules' => ['fin' => ['partner' => 'hide']]]);

        $this->assertStringContainsString('نور المخترعة', (string) json_encode($its = $this->desk->thing($sees, (string) $this->ours->id, $thing), JSON_UNESCAPED_UNICODE));
        $this->assertTrue($its['may_decide']);
        foreach ([$not, $hidden] as $reader) {
            $its = $this->desk->thing($reader, (string) $this->ours->id, $thing);
            $this->assertStringNotContainsString('نور', (string) json_encode($its, JSON_UNESCAPED_UNICODE));
            $this->assertFalse($its['may_decide']);
            $this->assertRefused('hidden_side', fn () => $this->desk->split($reader, (string) $this->ours->id, $thing, [$its['parts'][0]['link']], 'سبب', $its['seen']));
        }
        // ولا بصمةَ تُعرض على أحد
        $this->assertStringNotContainsString($this->customer('noor@customer.example'), (string) json_encode(array_map(static fn (array $part): array => array_diff_key($part, ['ref' => 1]), $its['parts'])));
    }

    public function test_reading_is_for_who_sees_the_companys_numbers_and_deciding_for_who_edits_them_without_an_approval(): void
    {
        $this->alike('Rose night cream');
        $company = (string) $this->ours->id;
        $question = $this->desk->questions($this->owner, $company)['rows'][0];
        $reads = $this->reader(['fin'], [$this->ours]);
        $this->assertSame([1, false], [$this->desk->questions($reads, $company)['all'], $this->desk->questions($reads, $company)['rows'][0]['may_decide']]);
        $this->assertRefused('hidden_side', fn () => $this->desk->answer($reads, $company, $question['id'], true, 'سبب', $this->desk->question($reads, $company, $question['id'])['seen']));

        // ومن يقرأ لا يرجع عن قرار غيره ولا يفصل
        $change = $this->desk->answer($this->owner, $company, $question['id'], true, 'سبب', $question['seen']);
        $thing = $this->desk->thing($reads, $company, $change->fabric_entity_id);
        $this->assertFalse($this->desk->decided($reads, $company)['rows'][0]['may_undo']);
        $this->assertRefused('hidden_side', fn () => $this->desk->undo($reads, $company, $change->id, 'سبب', $thing['lock']));
        $this->assertRefused('hidden_side', fn () => $this->desk->split($reads, $company, $thing['id'], [$thing['parts'][1]['link']], 'سبب', $thing['seen']));
        $this->desk->undo($this->owner, $company, $change->id, 'سبب', $thing['lock']);
        $question = $this->desk->questions($this->owner, $company)['rows'][0];

        // بلا الوحدة، أو بمبالغَ محجوبة: لا شيءَ هناك
        foreach ([$this->reader(['tasks'], [$this->ours]), $this->decider([$this->ours], [], ['field_rules' => ['fin' => ['total' => 'hide']]])] as $nobody) {
            $this->assertSame(0, $this->desk->questions($nobody, $company)['all']);
            $this->assertNull($this->desk->question($nobody, $company, $question['id']));
            $this->assertRefused('is_unknown', fn () => $this->desk->answer($nobody, $company, $question['id'], true, 'سبب', $question['seen']));
        }

        // ومن يلزم تعديلَه للماليّة موافقةٌ لا يقرّر وحدَه
        $decider = $this->decider([$this->ours]);
        $this->assertTrue(Desk::mayDecide($decider, $company));
        \App\Models\Setting::updateOrCreate(['key' => 'approval.rules'], ['value' => 'fin:e']);
        \Illuminate\Support\Facades\Cache::forget('settings:all');
        $this->assertFalse(Desk::mayDecide($decider->fresh(), $company));

        CompanyFeatures::set($this->owner, FactScope::FEATURE, $company, false, 'تجربة');
        $this->assertSame(0, $this->desk->questions($this->owner, $company)['all']);
        $this->assertFalse(Desk::mayDecide($this->owner, $company));
    }

    /** @param list<\App\Models\Company> $companies @param list<string> $also وحداتٌ يراها @param array<string, mixed> $role */
    private function decider(array $companies, array $also = [], array $role = []): User
    {
        return $this->reader([], $companies, $role + ['matrix' => ['fin' => ['v' => 1, 'e' => 1]] + array_fill_keys($also, ['v' => 1])]);
    }

    /** عرضان باسمٍ واحدٍ في متجرين */
    private function alike(string $name): void
    {
        $this->offers($this->shop, 'p1', ['name' => $name]);
        $this->offers($this->other, 'p2', ['name' => mb_strtoupper($name)]);
        $this->look($this->ours, 'product');
    }
}
