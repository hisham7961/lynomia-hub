<?php

namespace Tests\Feature\Law;

use App\Support\Law\Rules\Held;
use App\Support\Law\Rules\RuleForm;
use App\Support\Law\Rules\RuleGrammar;
use App\Support\Law\Rules\RuleInputs;
use App\Support\Law\Rules\RuleValue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** لغةُ الشرط: ما تردّه، وما تجيب به، وأن ما لا يُعرف لا يصير «لا» */
class RuleGrammarTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function t(string $input, string $of, string $op, array $values, ?string $unit = null): array
    {
        return ['test' => ['input' => $input, 'of' => $of, 'op' => $op, 'values' => $values] + ($unit === null ? [] : ['unit' => $unit])];
    }

    public static function refused(): array
    {
        $ok = self::t('employees', 'one', '>', ['5']);

        return [
            'نصٌّ لا شجرة' => ['employees > 5'], 'فراغ' => [[]], 'مفتاحان في عقدة' => [['all' => [$ok], 'any' => [$ok]]], 'مجموعةٌ فارغة' => [['all' => []]], 'عمليةٌ لا نعرفها' => [['sql' => 'select 1']],
            'أبداً' => [['always' => false]], 'سؤالٌ لا يُعرف' => [self::t('revenue', 'one', '>', ['5'])], 'مفتاحٌ زائد' => [['test' => $ok['test'] + ['x' => 1]]],
            'أكبرُ من دولة' => [self::t('address.country', 'one', '>', ['KW'])], 'قائمةٌ كواحدة' => [self::t('branches.country', 'one', '=', ['KW'])], 'واحدةٌ كقائمة' => [self::t('employees', 'any', '=', ['5'])],
            'مبلغٌ بلا عملة' => [self::t('capital.issued', 'one', '>', ['5'])], 'عددٌ لا رقم' => [self::t('employees', 'one', '>', [5])], 'رقمٌ لا يُقرأ' => [self::t('employees', 'one', '>', ['خمسة'])],
            'قيمتان لمقارنة' => [self::t('employees', 'one', '=', ['5', '6'])], 'قيمةٌ مع «مكتوب»' => [self::t('employees', 'one', 'known', ['5'])], 'بلا قيمة' => [self::t('employees', 'one', '=', [])],
        ];
    }

    #[DataProvider('refused')]
    public function test_what_is_not_a_condition_is_refused(mixed $node): void
    {
        $this->assertNotSame([], RuleGrammar::wrong($node, RuleInputs::all()));
    }

    public function test_depth_and_size_are_capped(): void
    {
        $leaf = self::t('employees', 'one', '>', ['5']);
        $deep = $leaf;
        for ($i = 0; $i < 20; $i++) $deep = ['not' => $deep];
        $this->assertNotSame([], RuleGrammar::wrong($deep, RuleInputs::all()));
        $this->assertNotSame([], RuleGrammar::wrong(['any' => array_fill(0, 250, $leaf)], RuleInputs::all()));
        $this->assertSame([], RuleGrammar::wrong(['any' => [$leaf, ['all' => [$leaf, ['not' => $leaf]]]]], RuleInputs::all()));
    }

    public function test_unknown_never_becomes_no(): void
    {
        $in = RuleInputs::all();
        $big = self::t('employees', 'one', '>', ['5']);
        $kw = self::t('address.country', 'one', '=', ['KW']);
        $held = ['employees' => Held::missing('لا'), 'address.country' => Held::one('KW')];
        $this->assertSame('unknown', RuleGrammar::judge($big, $in, $held));
        $this->assertSame('unknown', RuleGrammar::judge(['not' => $big], $in, $held));
        $this->assertSame('unknown', RuleGrammar::judge(['all' => [$kw, $big]], $in, $held));
        $this->assertSame('yes', RuleGrammar::judge(['any' => [$kw, $big]], $in, $held));
        $this->assertSame('no', RuleGrammar::judge(['all' => [['not' => $kw], $big]], $in, $held));
        $this->assertSame('no', RuleGrammar::judge(self::t('employees', 'one', 'known', []), $in, $held));
        $this->assertSame('yes', RuleGrammar::judge(self::t('employees', 'one', 'missing', []), $in, $held));
    }

    public function test_an_open_list_proves_presence_but_never_absence(): void
    {
        $in = RuleInputs::all();
        $any = self::t('branches.country', 'any', '=', ['SA']);
        $all = self::t('branches.country', 'all', '=', ['KW']);
        $say = fn (array $node, Held $h) => RuleGrammar::judge($node, $in, ['branches.country' => $h]);
        $this->assertSame('yes', $say($any, Held::set(['KW', 'SA'], false)));
        $this->assertSame('unknown', $say($any, Held::set(['KW'], false)));
        $this->assertSame('no', $say($any, Held::set(['KW'], true)));
        $this->assertSame('unknown', $say($all, Held::set(['KW'], false)));
        $this->assertSame('no', $say($all, Held::set(['KW', 'SA'], false)));
        $this->assertSame('yes', $say($all, Held::set(['KW'], true)));
        $this->assertSame('no', $say($any, Held::set([], true)));
        $this->assertSame('unknown', $say($all, Held::set([], true)));
        // عضوٌ لم تُكتب قيمتُه في قائمةٍ مغلقة
        $this->assertSame('unknown', $say($any, Held::set(['KW', null], true)));
    }

    public function test_decimals_are_exact_and_another_currency_is_unknown(): void
    {
        $in = RuleInputs::all();
        $node = self::t('capital.issued', 'one', '>=', ['10000.1'], 'KWD');
        $this->assertSame('yes', RuleGrammar::judge($node, $in, ['capital.issued' => Held::one('10000.100', 'KWD')]));
        $this->assertSame('no', RuleGrammar::judge($node, $in, ['capital.issued' => Held::one('10000.0999999', 'KWD')]));
        $this->assertSame('unknown', RuleGrammar::judge($node, $in, ['capital.issued' => Held::one('99999999', 'USD')]));
        $this->assertSame('10000.1', RuleValue::read('amount', '١٠٠٠٠٫١٠'));
        $this->assertNull(RuleValue::read('amount', '1,000'));
    }

    public function test_the_digest_ignores_key_order_and_sees_a_changed_value(): void
    {
        $this->assertSame(RuleGrammar::digest(['a' => 1, 'b' => ['c' => 2, 'd' => 3]]), RuleGrammar::digest(['b' => ['d' => 3, 'c' => 2], 'a' => 1]));
        $this->assertNotSame(RuleGrammar::digest(['a' => ['1', '2']]), RuleGrammar::digest(['a' => ['2', '1']]));
    }

    public function test_the_form_builds_ways_and_reads_them_back(): void
    {
        $c = RuleForm::content(['when' => [
            ['group' => '1', 'input' => 'employees', 'op' => '>=', 'value' => '٧'], ['group' => '1', 'input' => 'branches.country', 'of' => 'any', 'op' => 'in', 'value' => 'الكويت؛ SA'],
            ['group' => '2', 'input' => 'asked.1', 'op' => '>', 'value' => '50', 'unit' => ''], ['input' => '']], 'asked' => [1 => ['label' => 'مبيعاتٌ تجريبية', 'type' => 'amount', 'unit' => 'KWD']]]);
        $this->assertSame([], RuleGrammar::wrong($c['expression'], RuleInputs::all($c['inputs'])));
        $this->assertCount(2, $c['expression']['any']);
        $this->assertSame(['KW', 'SA'], $c['expression']['any'][0]['all'][1]['test']['values']);
        $v = new \App\Models\LawRuleVersion(['expression' => $c['expression'], 'inputs' => $c['inputs']]);
        $again = RuleForm::content(['when' => RuleForm::rows($v), 'asked' => [1 => ['label' => 'مبيعاتٌ تجريبية', 'type' => 'amount', 'unit' => 'KWD']]]);
        $this->assertSame(RuleGrammar::digest($c['expression']), RuleGrammar::digest($again['expression']));
        $this->assertNull(RuleForm::rows(new \App\Models\LawRuleVersion(['expression' => ['not' => ['always' => true]]])));
    }
}
