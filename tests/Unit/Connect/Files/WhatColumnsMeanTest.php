<?php

namespace Tests\Unit\Connect\Files;

use App\Support\Connect\Files\ImportRefused;
use App\Support\Connect\Files\Kinds\Kind;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Kinds\Labels;
use App\Support\Connect\Files\Kinds\Template;
use App\Support\Connect\Files\Shapes\Proposal;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Files\Shapes\ShapeForm;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ما يقوله شخصٌ عن أعمدة جدولٍ على الشاشة هو ما يُحفظ شكلاً، لا أكثرَ ولا أقلّ.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/lib/enterprise/fileShape.test.mjs
 */
class WhatColumnsMeanTest extends TestCase
{
    /** تقريرُ مزوّد دفعٍ مخترع: يحجز من كلِّ دفعةٍ مبلغاً لوقتٍ لاحق، ويكتبه بلا إشارته */
    private const GATEWAY = ['Payment ID' => 'pay-1', 'Order number' => '1001', 'Type' => 'sale', 'Product type' => '', 'Amount' => '200.00', 'Total fees' => '7.35', 'Net amount' => '173.38', 'Reserved amount' => '19.27', 'Currency' => 'SAR', 'Transaction date' => '2027-01-29'];

    #[Test]
    public function what_is_proposed_for_any_kind_of_table_goes_out_as_it_came_in(): void
    {
        $forms = 0;
        foreach (Kinds::all() as $kind) {
            foreach (Labels::BOTH as $language) {
                [$headings, $example] = Template::of($kind, $language);
                $row = array_combine($headings, $example);
                $shape = (new Proposal($headings, [$row]))->for($kind);
                $form = new ShapeForm($kind, $shape->body(), $headings);

                self::assertSameShape($shape, $form->shape($form->asItStands()), "{$kind->key} {$language}");
                self::assertSameShape($shape, $form->shape($form->heard(self::typed($form, $form->asItStands(), $row))), "{$kind->key} {$language} كما يرسله المتصفّح");
                self::assertSame([], $form->unseen($form->heard(self::typed($form, $form->asItStands(), $row))));
                $forms++;
            }
        }
        self::assertGreaterThan(70, $forms);
    }

    #[Test]
    public function two_columns_for_one_amount_go_out_as_they_came_in(): void
    {
        $body = ['dataset' => 'movements', 'headings' => ['Date', 'In', 'Out', 'State'], 'days' => 'dmy', 'amounts' => 'point', 'columns' => ['booked_on' => ['from' => ['Date']], 'amount' => ['in' => 'In', 'out' => 'Out'], 'state' => ['is' => 'booked'], 'kind' => ['is' => 'unknown']]];
        $form = self::form('bank', $body);
        $said = $form->asItStands();

        self::assertSame(['Date' => ['booked_on'], 'In' => ['amount:in'], 'Out' => ['amount:out']], $said['means']);
        self::assertSameShape(Shape::of($body), $form->shape($said));

        // عمودان لما دخل، أو عمودٌ للمبلغ ومعه عمودٌ لأحد جانبيه: لا يُختار واحدٌ منها بلا سؤال
        foreach ([['State' => ['amount:in']], ['State' => ['amount']]] as $more) {
            try {
                $form->shape([...$said, 'means' => [...$said['means'], ...$more]]);
                self::fail('قُبل مبلغٌ يقوله عمودان');
            } catch (ImportRefused $refused) {
                self::assertSame(['shape.amount_told_twice'], $refused->problems);
            }
        }
    }

    #[Test]
    public function what_a_column_says_is_worth_more_than_what_was_said_for_every_line(): void
    {
        $form = self::form('bank', ['dataset' => 'movements', 'headings' => ['Date', 'State'], 'columns' => ['state' => ['is' => 'booked'], 'kind' => ['is' => 'unknown']]]);
        $said = $form->asItStands();
        self::assertSame(['state' => 'booked', 'kind' => 'unknown'], $said['always']);

        $said['means']['State'] = ['state'];
        self::assertSame(['state'], $form->unseen($said), 'كلماتُه لم تُعرض بعد');
        $said = [...$said, 'words' => ['state' => ['Done' => 'booked', 'Void' => '']], 'others' => ['state' => 'pending']];
        self::assertSame([], $form->unseen($said));
        self::assertEquals(['from' => ['State'], 'words' => ['Done' => 'booked'], 'else' => 'pending'], $form->shape($said)->columns['state']);

        // ومتى أُلغي معنى العمود فما كان واحداً في كلِّ سطرٍ يُقال من جديد، ويقف ما يقوله النوعُ عادةً مختاراً ليراه
        $read = self::form('bank', $form->shape($said)->body());
        $said = [...$read->asItStands(), 'means' => []];
        self::assertArrayNotHasKey('state', $read->shape($said)->columns);
        self::assertContains('field_missing:state', $read->shape($said)->problems());
        self::assertSame('booked', $read->constants($said)['state']['is']);
        self::assertArrayHasKey('pending', $read->constants($said)['state']['words']);
    }

    #[Test]
    public function a_part_keeps_what_is_the_same_for_its_kind_and_one_column_may_number_two_parts(): void
    {
        $child = static fn (string $kind, string $amount): array => ['dataset' => 'payout_items', 'columns' => ['kind' => ['is' => $kind], 'for_kind' => ['is' => 'order'], 'for_key' => ['from' => ['Order']], 'amount' => ['from' => [$amount]]]];
        $body = ['dataset' => 'payouts', 'headings' => ['Order', 'Sales', 'Commission'], 'columns' => ['made_on' => ['asked' => true], 'state' => ['is' => 'paid'], 'amount' => ['sum' => 'payout_items.amount']], 'children' => [$child('charge', 'Sales'), $child('commission', 'Commission')], 'key' => ['asked' => true], 'amounts' => 'point'];
        $form = self::form('marketplace_settlement', $body);
        $said = $form->asItStands();

        self::assertSame(['part:0:for_key', 'part:2:for_key'], $said['means']['Order']);
        self::assertSameShape(Shape::of($body), $form->shape($said));

        // جزءٌ أُلغي عمودُ مبلغه لم يعد في الجدول، ولو بقي عمودُ رقمه لغيره
        unset($said['means']['Sales']);
        $shape = $form->shape($said);
        self::assertSameShape(Shape::of([...$body, 'children' => [$child('commission', 'Commission')]]), $shape);
        self::assertSame([], $shape->problems());

        // وجزءٌ جديدٌ ينقصه ما يلزم يُقال، ولا يُترك في صمت
        $said['means']['Sales'] = ['part:8:on_day'];
        self::assertContains('field_missing:payout_items.amount', $form->shape($said)->problems());
    }

    #[Test]
    public function what_the_kind_knows_of_an_amount_stays_with_it_and_is_told(): void
    {
        $form = self::form('gateway_settlement', (new Proposal(array_keys(self::GATEWAY), [self::GATEWAY]))->for(Kinds::find('gateway_settlement'))->body());
        $said = $form->asItStands();
        self::assertSame(['part:0:for_key', 'part:1:for_key'], $said['means']['Payment ID']);
        self::assertSame(['part:1:amount', 'part:1:net'], $said['means']['Reserved amount']);
        self::assertSame([['label' => Labels::field('payout_items.net'), 'plus' => 'Reserved amount', 'isTurned' => false]], $form->notes($said)['Net amount']);
        self::assertSame([true, true], array_column($form->notes($said)['Reserved amount'], 'isTurned'));

        $shape = $form->shape($form->heard(self::typed($form, $said, self::GATEWAY)));
        [$paid, $held] = $shape->children;
        self::assertEquals(['from' => ['Net amount'], 'plus' => 'Reserved amount'], $paid['columns']['net']);
        self::assertSame(['charge', 'charge'], [$paid['columns']['for_kind']['is'], $held['columns']['for_kind']['is']], 'رقمُ الدفعة لا رقمُ الطلب');
        self::assertTrue($held['columns']['amount']['minus']);
        self::assertEquals(['sum' => 'payout_items.amount', 'of' => 'reserve', 'minus' => true], $shape->columns['held_back']);

        // من اختار للصافي عموداً آخر يأخذ معه ما يعرفه النوع: المحجوزُ سطرٌ وحدَه، فلا يُخصم مرّتين
        $other = [...$said, 'means' => [...array_diff_key($said['means'], ['Net amount' => true]), 'Order number' => ['part:0:net']]];
        self::assertEquals(['from' => ['Order number'], 'plus' => 'Reserved amount'], $form->shape($other)->children[0]['columns']['net']);

        // ومن قال إنّ عمود المحجوز غيرُ مستعملٍ لا يُقرأ منه شيء، لا سطراً ولا إضافة
        unset($said['means']['Reserved amount']);
        $shape = $form->shape($said);
        self::assertSame([['Net amount'], false, 1, false], [$shape->children[0]['columns']['net']['from'], isset($shape->children[0]['columns']['net']['plus']), count($shape->children), isset($shape->columns['held_back'])]);
        self::assertNotContains('Reserved amount', $shape->used());

        // والرقمُ متى صار رقمَ طلبٍ قيل إنه له
        $said['means']['Payment ID'] = [];
        $said['means']['Order number'] = ['part:0:for_key'];
        self::assertSame('order', $form->shape($said)->children[0]['columns']['for_kind']['is']);
    }

    #[Test]
    public function what_numbers_a_line_together_follows_its_columns(): void
    {
        $row = ['Day' => '2027-01-31', 'Campaign' => 'Invented', 'Country' => 'KW', 'Cost' => '1.50', 'Orders' => '2', 'Where' => 'KW'];
        $kind = Kinds::find('ad_report');
        $form = self::form('ad_report', (new Proposal(array_keys($row), [$row]))->for($kind)->body());
        $said = $form->asItStands();
        self::assertSame(Kind::TOGETHER, $kind->number);
        self::assertFalse($form->meanings->has('key'));
        self::assertSame(['Day', 'Campaign', 'Country'], $form->shape($said)->key['from']);

        $said['means'] = [...array_diff_key($said['means'], ['Country' => true]), 'Where' => ['country']];
        self::assertSame(['Day', 'Campaign', 'Where'], $form->shape($said)->key['from']);
        unset($said['means']['Where']);
        self::assertSame(['Day', 'Campaign'], $form->shape($said)->key['from'], 'ما لا يُقرأ لا يرقّم سطراً');
    }

    #[Test]
    public function a_column_can_mean_a_field_a_side_of_an_amount_or_a_part_and_never_what_its_kind_says_already(): void
    {
        $bank = self::form('bank', ['dataset' => 'movements']);
        self::assertTrue($bank->meanings->has('amount:in') && $bank->meanings->has('key'));
        $carrier = self::form('cod_statement', ['dataset' => 'payouts']);
        self::assertFalse($carrier->meanings->has('part:0:kind') || $carrier->meanings->has('amount:in'));
        self::assertSame('net', $carrier->meanings->get('part:0:net')['name']);
        self::assertSame([null, Labels::dataset('payout_items') . ': ' . Labels::word('payout_items', 'kind', 'cod')], array_column($carrier->meanings->choices(), 'label'));

        // ما ليس من معانيه لا يُسمع، ولا عمودٌ ليس في الجدول أو لا يُقرأ منه شيءٌ أبداً
        $form = new ShapeForm(Kinds::find('bank'), ['dataset' => 'movements'], ['Date', 'Card number'], ['Card number']);
        $said = $form->heard(['means' => [0 => ['booked_on', 'nothing', ['about']], 1 => ['about'], 7 => ['amount'], 'x' => ['amount']], 'others' => ['booked_on' => 'x', 'nothing' => 'x'], 'always' => ['about' => 'x'], 'days' => 'backwards', 'amounts' => 'point', 'currency' => ' kwd ']);
        self::assertSame([['Date' => ['booked_on']], [], [], null, 'point', 'KWD'], [$said['means'], $said['others'], $said['always'], $said['days'], $said['amounts'], $said['currency']]);
    }

    #[Test]
    public function the_words_of_a_column_are_those_that_stand_there_and_those_that_were_explained_before(): void
    {
        $form = self::form('bank', ['dataset' => 'movements', 'headings' => ['Date', 'State'], 'columns' => ['state' => ['from' => ['State'], 'words' => ['paid' => 'booked', 'On hold' => 'pending']]]]);
        $there = ['State' => ['PAID', 'Open', 'pending']];
        [$its] = $form->explaining($form->asItStands(), $there);
        self::assertSame([['PAID', 'booked'], ['Open', ''], ['pending', 'pending']], array_map(static fn (array $one): array => [$one['said'], $one['is']], $its['here']));
        self::assertTrue($its['here'][2]['isOurs'], 'كلمتُنا نفسُها تُفهم بلا شرح');
        self::assertSame([['On hold', 'pending']], array_map(static fn (array $one): array => [$one['said'], $one['is']], $its['known']));

        // ما كُتب بأحرفٍ أخرى هو الكلمةُ نفسُها: لا تُحفظ مرّتين، ومن غيّر معناها غيّره. ورقمُ بطاقةٍ لا يُحفظ أبداً
        $post = ['means' => [1 => ['state']], 'others' => ['state' => ''], 'words' => ['state' => [['said' => 'PAID', 'is' => 'booked'], ['said' => 'on hold', 'is' => ''], ['said' => 'Open', 'is' => 'pending'], ['said' => '4111 1111 1111 1111', 'is' => 'booked'], ['said' => '7', 'is' => 'booked'], 'x']]];
        $state = $form->shape($form->heard($post))->columns['state'];
        self::assertSame(['paid' => 'booked', 'Open' => 'pending', 7 => 'booked'], $state['words']);
        self::assertArrayNotHasKey('else', $state);

        // وعمودٌ اختير الآن تقف كلماتُه بما يُظنّ أنها تعنيه، وما لا يُعرف يبقى مفتوحاً
        $new = self::form('bank', ['dataset' => 'movements', 'headings' => ['Date', 'State']]);
        $said = $new->heard(['means' => [1 => ['state']]]);
        self::assertSame(['state'], $new->unseen($said));
        [$its] = $new->explaining($said, ['State' => ['Pending', 'Whatever']]);
        self::assertSame([['Pending', 'pending'], ['Whatever', '']], array_map(static fn (array $one): array => [$one['said'], $one['is']], $its['here']));
    }

    #[Test]
    public function an_answer_about_another_form_is_known_by_its_mark(): void
    {
        $body = ['dataset' => 'movements', 'headings' => ['Date', 'State'], 'columns' => ['booked_on' => ['from' => ['Date']]]];
        $mark = self::form('bank', $body)->mark(null);
        self::assertSame($mark, self::form('bank', array_reverse($body, true))->mark(null), 'ترتيبُ المفاتيح بعد قاعدة البيانات لا يغيّرها');
        self::assertNotSame($mark, self::form('bank', $body)->mark(7));
        self::assertNotSame($mark, self::form('bank', [...$body, 'columns' => ['value_on' => ['from' => ['Date']]]])->mark(null));
        self::assertNotSame($mark, (new ShapeForm(Kinds::find('bank'), $body, ['Date', 'Other']))->mark(null));
    }

    /** @param  array<string, mixed>  $body */
    private static function form(string $kind, array $body): ShapeForm
    {
        return new ShapeForm(Kinds::find($kind), $body, $body['headings'] ?? []);
    }

    /**
     * ما يرسله المتصفّح حين لا يغيّر أحدٌ شيئاً: كلُّ ما في الاستمارة، نصّاً.
     *
     * @param  array<string, mixed>  $said
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    private static function typed(ShapeForm $form, array $said, array $row): array
    {
        $in = ['days' => $said['days'], 'amounts' => $said['amounts'], 'currency' => $said['currency']];
        foreach ($form->headings as $at => $heading) $in['means'][$at] = [...$said['means'][$heading] ?? [], null];
        foreach ($form->explaining($said, array_map(static fn (string $one): array => $one === '' ? [] : [$one], $row)) as $one) {
            $in['others'][$one['token']] = $one['else'];
            foreach ([...$one['here'], ...$one['known']] as $word) $in['words'][$one['token']][] = ['said' => $word['said'], 'is' => $word['is']];
        }
        foreach ($form->constants($said) as $token => $one) $in['always'][$token] = $one['is'];

        return $in;
    }

    private static function assertSameShape(Shape $wanted, Shape $is, string $which = ''): void
    {
        self::assertTrue($wanted->isTheSameAs($is), $which . "\n" . json_encode($wanted->body(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n" . json_encode($is->body(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}
