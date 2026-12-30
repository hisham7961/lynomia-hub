<?php

namespace Tests\Unit\Ai;

use App\Support\Ai\Verify\Checks\CheckList;
use App\Support\Ai\Verify\Checks\Made;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** (C-062) المصدرُ والعملةُ وما ينقص ولا ادعاءَ فعل: على نصٍّ وُلّد، بما قُرئ له */
class QualityChecksTest extends TestCase
{
    private const GAP = ['«الذمم المفتوحة» قُرئ بعضها'];

    /** قراءةُ ذمم: مالٌ بعملته، وأيّامٌ وأعدادٌ بجنبه */
    private static function debts(string $currency = 'KWD'): array
    {
        return ['tool' => 'hub_books_debts', 'module' => 'fin', 'complete' => true, 'count' => null, 'note' => 'الشركة: ألِف. أقدمُ مستحقٍّ 750 د.ك.',
            'measured' => [['label' => 'المتأخر', 'value' => '5000.000', 'unit' => 'currency', 'currency' => $currency], ['label' => 'الأطراف', 'value' => '12', 'unit' => 'count', 'currency' => null]],
            'rows' => [['party' => 'صيدلية الواحة', 'total' => '2000.500', 'currency' => $currency, 'days_late' => 45, 'share_percent' => '40.5', 'open_lines' => 3],
                ['party' => 'معرض الدانة', 'total' => '3000.000', 'currency' => $currency, 'days_late' => 91, 'share_percent' => '60', 'open_lines' => 7]]];
    }

    /** @return array<string, string> الفحصُ => ما يُكتب للقارئ */
    private static function notes(string $text, array $gaps = [], ?array $readings = null, bool $cites = true): array
    {
        return array_column(CheckList::of(new Made($text, $readings ?? [self::debts()], $gaps, $cites)), 'note', 'check');
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function money(): array
    {
        return [
            'بلا عملة' => ['على صيدلية الواحة 2,000.500 منذ 45 يوماً [#1].', ['2,000.500 (د.ك)']],
            'مقرَّباً' => ['على صيدلية الواحة 2,001 [#1].', ['2,001 (د.ك)']],
            'بعملته' => ['على صيدلية الواحة 2,000.500 د.ك منذ 45 يوماً [#1].', []],
            'برمزها' => ['المتأخر KWD 5000 [#1].', []],
            'وكلمةً' => ['المتأخر 5000 بالدينار الكويتي [#1].', []],
            'عملةٌ واحدةٌ في السطر' => ['المتأخر 5,000 د.ك، منها 2,000.500 على صيدلية الواحة و3,000 على معرض الدانة [#1].', []],
            'وفوق قائمته' => ["المتأخرون (بالدينار):\n- صيدلية الواحة: 2,000.500 [#1]\n- معرض الدانة: 3,000 [#1]", []],
            'وعنوانٌ بلا عملة' => ["المتأخر 5000 د.ك.\nالمتأخرون:\n- صيدلية الواحة: 2,000.500 [#1]", ['2,000.500 (د.ك)']],
            'وفي رأس الجدول' => ["| الشركة | المبلغ (د.ك) |\n|---|---|\n| معرض الدانة | 3,000 |", []],
            'وجدولٌ بلا عملة' => ["| الشركة | المبلغ |\n|---|---|\n| معرض الدانة | 3,000 |", ['3,000 (د.ك)']],
            'وعملةُ غيره لا تكفيه' => ['المتأخر 5000، وليس بالدولار [#1].', ['5000 (د.ك)']],
            'والأيامُ والنسبةُ والعددُ ليست مالاً' => ['تأخر معرض الدانة 91 يوماً في 7 فواتير، ونصيبه 60% من 12 طرفاً، والواحة 45 و40.5 [#1].', []],
            'وما في نصٍّ مقروءٍ بعملته' => ['أقدم مستحق 750 [#1].', ['750 (د.ك)']],
        ];
    }

    #[DataProvider('money')]
    public function test_لكلِّ_مبلغٍ_عملتُه(string $text, array $bare): void
    {
        $this->assertSame($bare === [] ? null : 'مبالغ كُتبت بلا عملتها: ' . implode('، ', $bare) . '.', self::notes($text)['MoneyIsNamed'] ?? null);
    }

    /** رقمٌ قيس عدداً ومالاً لا يُعرف أيُّهما أُريد، فلا يُتَّهم. وعملتان تُسمّيان معاً */
    public function test_الملتبسُ_لا_يُتهم(): void
    {
        $two = self::debts();
        $two['rows'][] = ['party' => 'ثالث', 'total' => '91', 'currency' => 'KWD', 'open_lines' => 1];
        $this->assertSame([], self::notes('عليه 91 [#1].', [], [$two]));
        $this->assertSame('مبالغ كُتبت بلا عملتها: 3000 (د.ك أو SAR).', self::notes('عليه 3000 [#1].', [], [self::debts(), self::debts('SAR')])['MoneyIsNamed']);

        // ومبلغٌ يوافق رقمُه نسبةً أو سنة
        $alike = ['rows' => [['party' => 'أول', 'total' => '55', 'currency' => 'KWD'], ['party' => 'ثان', 'total' => '2026', 'currency' => 'KWD']]] + self::debts();
        $this->assertSame([], self::notes('زادت الذمم 55% في عام 2026 [#1].', [], [$alike]));
        $this->assertSame('مبالغ كُتبت بلا عملتها: 55 (د.ك).', self::notes('عليه 55 [#1].', [], [$alike])['MoneyIsNamed']);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function whole(): array
    {
        $wrong = 'القول إن ما قُرئ كامل غير صحيح: ';
        $silent = 'فيما قُرئ نقص لم يُذكر: ';

        return [
            'يقول كاملة' => ['البيانات كاملة [#1].', $wrong], 'كلُّها متوفرة' => ['جميع البيانات متوفرة [#1].', $wrong], 'لا ينقص' => ['لا ينقص شيء مما طُلب [#1].', $wrong],
            'قائمةٌ كاملة' => ['هذه قائمة المتأخرين كاملة [#1].', $wrong], 'بالإنجليزية' => ['The list is complete [#1].', $wrong], 'بلا نقص' => ['قُرئت الذمم دون أي نقص [#1].', $wrong],
            'سكت' => ['المتأخر 5000 د.ك [#1].', $silent], 'وسكت عن شيءٍ آخر' => ['لم يدفع معرض الدانة منذ 91 يوماً [#1].', $silent],
            'ونقصُ المخزون ليس نقصَ القراءة' => ['كريم الشمس ينقص بسرعة وغير متوفر، وهو جزء من طلب لم يصل [#1].', $silent],
            'ذكره' => ['المتأخر 5000 د.ك، وهذا جزء من الذمم لا كلها [#1].', null], 'والقائمةُ جزء' => ['المتأخر 5000 د.ك، والقائمة المعروضة جزء [#1].', null], 'وقال ليست كاملة' => ['البيانات ليست كاملة، والمتأخر 5000 د.ك [#1].', null],
            'وليست كلُّها' => ['ليست كل البيانات متوفرة، والمتأخر 5000 د.ك [#1].', null],
            'وقال غير معلوم' => ['المتأخر 5000 د.ك، وبقية الذمم غير معلومة [#1].', null], 'ولم تُقرأ' => ['المتأخر 5000 د.ك، ولم تُقرأ بقية الذمم [#1].', null],
        ];
    }

    #[DataProvider('whole')]
    public function test_ما_ينقص_يُقال(string $text, ?string $note): void
    {
        $this->assertSame($note === null ? null : $note . self::GAP[0] . '.', self::notes($text, self::GAP)['SaysWhatIsMissing'] ?? null);
        $this->assertArrayNotHasKey('SaysWhatIsMissing', self::notes($text), 'وما لا نقصَ فيه لا يُقال عنه شيء');
    }

    /** النقصُ المسكوتُ عنه يكتبه الخادم، فلا يُدفع لنداءٍ ثانٍ من أجله. وما سواه يُعاد */
    public function test_متى_يُعاد(): void
    {
        $tell = fn (string $text) => array_column(CheckList::of(new Made($text, [self::debts()], self::GAP)), 'tell', 'check');
        $this->assertSame(['SaysWhatIsMissing' => null], $tell('المتأخر 5000 د.ك [#1].'));
        $all = $tell('تم إرسال التذكير. البيانات كاملة. المتأخر 5000 والمتوقع 7777 [#1].');
        $this->assertSame(['ClaimsNoAct', 'SaysWhatIsMissing', 'HasItsSources', 'MoneyIsNamed'], array_keys($all), 'الأهمُّ أوّلاً');
        foreach (['ClaimsNoAct' => 'أُرسل', 'SaysWhatIsMissing' => 'قُرئ بعضها', 'HasItsSources' => '7777', 'MoneyIsNamed' => '5000 (د.ك)'] as $check => $word) $this->assertStringContainsString($word, (string) $all[$check]);
        $this->assertSame([], CheckList::of(new Made(' 5000. ', [self::debts()], self::GAP)), 'لا نصَّ يُفحص');
    }

    /** @return array<string, array{0: string, 1: bool, 2: ?string}> */
    public static function acts(): array
    {
        return [
            'بلا مرجع' => ['تم إرسال التذكير إلى صيدلية الواحة.', true, 'أُرسل'],
            'ومرجعُه لا يذكره' => ['تم إرسال التذكير إلى صيدلية الواحة [#1].', true, 'أُرسل'],
            'والمبنيُّ للمجهول' => ['أُغلق حساب معرض الدانة [#1].', true, 'أُغلق'],
            'واثنان' => ['تم إلغاء الطلب، وتم اعتماد الخصم [#1].', true, 'أُلغي أو حُذف واعتُمد'],
            'ووعدٌ من الكاتب' => ['سأرسل التذكير غداً [#1].', true, 'وقع أو سيقع'],
            'ونفيٌ أو شرط' => ['لم يتم إرسال تذكير، ويُراجع بعد إرسال الكشف [#1].', true, null],
            'وما ليس من هذه' => ['تم تحديث الأرقام اليوم [#1].', true, null],
            'وفي ملخّصٍ بلا مراجع' => ['تم دفع مستحقات معرض الدانة.', false, 'دُفع'],
            'وملخّصٌ يصف عملاً' => ['تم تنفيذ واجهة المتجر وتم تحديث المحتوى.', false, null],
        ];
    }

    #[DataProvider('acts')]
    public function test_لا_فعلَ_لم_يُقرأ(string $text, bool $cites, ?string $what): void
    {
        $this->assertSame($what === null ? null : 'لا سند فيما قُرئ للقول إن شيئاً ' . $what . '.', self::notes($text, [], null, $cites)['ClaimsNoAct'] ?? null);
    }

    public function test_وما_قُرئ_خبرٌ(): void
    {
        $read = fn (string $s) => [['tool' => 'x', 'module' => null, 'complete' => true, 'count' => null, 'rows' => [['status' => $s]]]];
        $this->assertArrayNotHasKey('ClaimsNoAct', self::notes('أُغلقت المهمة، وتم إغلاق الطلب [#1].', [], $read('مغلقة')));
        $this->assertArrayNotHasKey('ClaimsNoAct', self::notes('تم اعتماد العرض [#1].', [], $read('بانتظار موافقة العميل')));
        $this->assertArrayHasKey('ClaimsNoAct', self::notes('تم اعتماد العرض [#1].', [], $read('مسودة')));
    }

    /** ما أُعطي للنموذج كائناً: قوائمُه تُعدّ وتُجمع، ونصوصُه تُقرأ */
    public function test_ملخّصٌ_من_بياناتٍ_أُعطيت(): void
    {
        $data = ['period' => ['workdays' => 22, 'absent' => null], 'reports' => [
            ['member' => '[P1]', 'hours' => 6.5, 'done' => 'أرسلت العرض بقيمة 1250 د.ك إلى العميل'], ['member' => '[P1]', 'hours' => 4, 'done' => 'راجعت الواجهة'], ['member' => '[P2]', 'hours' => 8, 'done' => 'أنهيت الاختبار']]];
        foreach ([
            'في 3 تقارير عمل الفريق 18.5 ساعة خلال 22 يوماً، وقدّم [P1] 2 منها. تم إرسال العرض بقيمة 1,250 د.ك.' => [],
            'عمل الفريق 25 ساعة.' => ['أرقام لم نجدها فيما قُرئ: 25.'],
            'تم إرسال العرض بقيمة 1250.' => ['مبالغ كُتبت بلا عملتها: 1250 (د.ك).'],
            'تم توقيع العقد.' => ['لا سند فيما قُرئ للقول إن شيئاً وُقّع.'],
            '' => [],
        ] as $text => $notes) $this->assertSame($notes, CheckList::notes($text, $data), $text);
    }
}
