<?php

namespace Tests\Unit\Ai;

use App\Support\Ai\Verify\Checks\CheckList;
use App\Support\Ai\Verify\Checks\FiguresFromTheData;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** رقمٌ في ملخّصٍ محفوظ لا يوجد في بياناته يُكتب تحته، وما جُمع أو قُسم منها لا يُنبَّه عليه (C-045) */
class SummaryFiguresTest extends TestCase
{
    /** بياناتٌ بشكل ما يُرسل فعلاً: تقاريرُ مشروع، وحقائقُ أداء، ومؤشّر، وعهدة */
    private static function data(string $kind): array
    {
        return match ($kind) {
            'digest' => ['previous_summary' => ['overview' => 'المشروع يسير، وأُنجز 140 صفحة.', 'blockers' => ['تأخر المورد']], 'reports' => [
                ['n' => 1, 'date' => '2026-09-20', 'member' => '[P1]', 'hours' => 6.5, 'progress' => 40.0, 'done' => 'رفعنا 120 منتجاً للمتجر', 'next' => 'رفع 80 منتجاً'],
                ['n' => 2, 'date' => '2026-09-21', 'member' => '[P1]', 'hours' => 7.5, 'progress' => 50.0, 'done' => 'رفعنا 80 منتجاً وعدلنا الأسعار', 'blockers' => 'فاتورة الاستضافة 45 د.ك لم تدفع'],
                ['n' => 3, 'date' => '2026-09-22', 'member' => '[P2]', 'hours' => 4, 'progress' => 55.0, 'done' => 'صممنا البنر وصرفنا 250 د.ك على الإعلان، ووصل 1,200 زائر'],
            ]],
            'performance' => ['employee' => '[E]', 'facts' => ['reports' => ['expected' => 22, 'filed' => 18, 'missing' => 4, 'late' => 3], 'attendance' => ['days' => 20, 'late_minutes' => 145, 'absent' => 2],
                'hours' => ['total' => 164.5, 'by_project' => [['project' => '[PR1]', 'hours' => 100.5], ['project' => '[PR2]', 'hours' => 64]]], 'tasks' => ['done' => 12, 'overdue' => 3, 'open' => 5]], 'report_samples' => []],
            'kpi' => ['name' => 'رضا العملاء', 'unit' => '%', 'value' => 72, 'target' => 90, 'variance_pct' => -20, 'weekly' => array_map(fn ($i, $v) => ['week' => '2026-W' . $i, 'v' => $v], range(30, 37), [84, 82, 80, 79, 77, 75, 74, 72])],
            default => ['total' => 240, 'by_status' => ['نشط' => 180, 'مخزن' => 36, 'إصلاح' => 24], 'holders' => [['holder' => 'حائز 1', 'n' => 48], ['holder' => 'حائز 2', 'n' => 12]], 'warranty' => ['expired' => 60, 'soon' => 15], 'age' => ['known' => 200, 'over_4y' => 110]],
        };
    }

    /** @return array<string, array{0: string, 1: string}> سليمٌ: منقولٌ أو محسوبٌ حساباً صحيحاً */
    public static function sound(): array
    {
        $all = [
            'digest' => ['رُفع 200 منتج في يومين.', 'صُرف 250 د.ك على الإعلان، وفاتورة الاستضافة 45 د.ك معلقة.', 'مجموع ما ذُكر من مصروف 295 د.ك.', 'التقدم من 40% إلى 55% في ثلاثة أيام.', 'ارتفع التقدم 15%.', 'وصل 1200 زائر بعد الإعلان.',
                'أُنجز 140 صفحة سابقاً ثم رُفع 120 منتجاً.', 'عمل الفريق 18 ساعة.', '[P1] رفع 200 منتج وعدل الأسعار.', 'بقي 80 منتجاً.', 'متوسط التقدم 48.3%.'],
            'performance' => ['سلّم 18 تقريراً من 22، أي 82%.', 'نسبة التسليم 81.8%.', 'مجموع ساعاته 164.5 ساعة، منها 100.5 على [PR1].', '61% من ساعاته على [PR1] و39% على [PR2].', 'تأخر 145 دقيقة خلال الشهر.', 'أنجز 12 مهمة من 20، أي 60%.', 'غاب يومين من 20، أي 10%.', 'لم يسلّم 18% من تقاريره.'],
            'kpi' => ['القيمة 72% والهدف 90%.', 'انخفض من 84% إلى 72%، أي 12 نقطة.', 'تراجع 14.3% منذ أول أسبوع.', 'متوسط الأسابيع الثمانية 77.9%.', 'أقل من الهدف بنسبة 20%.', 'الفرق عن الهدف 18%.'],
            'custody' => ['من 240 عهدة 180 نشطة، أي 75%.', '15% في المخزن و10% في الإصلاح.', 'انتهى ضمان 60 جهازاً، أي ربع العهدة 25%.', 'حائز واحد عنده 20% من العهدة.', '110 أجهزة تجاوزت أربع سنوات من 200 معروفة العمر، أي 55%.', '216 عهدة ليست في الإصلاح.'],
        ];
        // كُتبت بعد ضبط القاعدة، ولم تُضبط عليها
        $all['digest'] = [...$all['digest'], 'عمل [P1] 14 ساعة.', 'آخر تقدم 55% بعد أن كان 50%.', 'صُرف 250 د.ك، والمستحق للاستضافة 45 د.ك فقط.', 'رُفع 120 منتجاً ثم 80، والمجموع 200.'];
        $all['performance'] = [...$all['performance'], 'نقص 4 تقارير من 22، أي 18.2%.', 'ثلاثة تقارير متأخرة من 18، أي 16.7%.', 'ساعات [PR2] أقل بـ 36.5 ساعة.'];
        $all['kpi'] = [...$all['kpi'], 'أعلى قيمة 84% وأدناها 72%.', 'بلغ 80% من الهدف.', 'خسر المؤشر نقطتين في آخر أسبوع، من 74% إلى 72%.'];
        $all['custody'] = [...$all['custody'], '204 عهدة خارج المخزن.', 'ضمان 6.3% يوشك أن ينتهي.', 'عند الحائزين الأولين 60 جهازاً، أي 25%.', '40 جهازاً مجهولة العمر، أي 16.7%.'];
        $out = [];
        foreach ($all as $kind => $texts) foreach ($texts as $i => $t) $out[$kind . ' ' . ($i + 1)] = [$kind, $t];

        return $out;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> مختلقٌ، ومعه ما يُسمّى */
    public static function invented(): array
    {
        $all = [
            'digest' => ['رُفع 350 منتجاً.' => '350', 'صُرف 700 د.ك على الإعلان.' => '700', 'التقدم وصل 85%.' => '85', 'وصل 5000 زائر.' => '5000', 'فاتورة الاستضافة 65 د.ك.' => '65', 'بلغت الميزانية 12 ألف د.ك.' => '12', 'أُنجز 900 صفحة.' => '900', 'زادت المبيعات 33%.' => '33'],
            'performance' => ['نسبة التسليم 95%.' => '95', 'عمل 210 ساعات.' => '210', 'تأخر 400 دقيقة.' => '400', 'يستحق مكافأة 150 د.ك.' => '150', '73% من ساعاته على [PR1].' => '73'],
            'kpi' => ['القيمة 61%.' => '61', 'المتوسط في القطاع 96%.' => '96', 'خسرنا 130 عميلاً.' => '130', 'تراجع 41% منذ أول أسبوع.' => '41', 'كلفنا ذلك 900 د.ك.' => '900', 'كانت القيمة 99% في الربيع.' => '99'],
            'custody' => ['من 310 عهدة.' => '310', 'قيمة العهدة 48000 د.ك.' => '48000', 'انتهى ضمان 145 جهازاً.' => '145', '37% بلا ضمان.' => '37', 'حائز واحد عنده 42% من العهدة.' => '42', 'يوفر الاستبدال 500 د.ك سنوياً.' => '500'],
        ];
        $all['digest'] += ['انتهى 92% من المشروع.' => '92', 'رفعنا 1,750 منتجاً.' => '1,750'];
        $all['performance'] += ['عمل 178 ساعة.' => '178', 'حضر 97% من الأيام.' => '97', 'راتبه 800 د.ك.' => '800'];
        $all['kpi'] += ['هبط إلى 58%.' => '58', 'شارك 640 عميلاً.' => '640'];
        $all['custody'] += ['68% من الأجهزة نشطة.' => '68', 'بقي 275 جهازاً.' => '275', 'كلفة الإصلاح 75 د.ك للجهاز.' => '75', 'نصف العهدة تجاوز 52% من عمره.' => '52'];
        $out = [];
        foreach ($all as $kind => $texts) foreach ($texts as $t => $n) $out[$kind . ' ' . $n . ' ' . mb_substr($t, 0, 12)] = [$kind, (string) $t, (string) $n];

        return $out;
    }

    #[DataProvider('sound')]
    public function test_what_the_data_says_or_adds_up_to_is_left_alone(string $kind, string $text): void
    {
        $this->assertNull(FiguresFromTheData::note($text, self::data($kind)));
    }

    #[DataProvider('invented')]
    public function test_a_figure_the_data_does_not_hold_is_named(string $kind, string $text, string $figure): void
    {
        $this->assertStringContainsString($figure, (string) FiguresFromTheData::note($text, self::data($kind)));
    }

    /** حدُّ الفحص: رقمٌ مختلقٌ يصادف حساباً صحيحاً على أرقامٍ أخرى (200 من 240 = 83%) لا يُكشف. ستّةٌ من اثنين وأربعين هنا */
    public function test_an_invented_figure_that_happens_to_compute_is_missed(): void
    {
        foreach ([['digest', 'كلف التصميم 90 دينار.'], ['digest', 'زاد الزوار 64%.'], ['performance', 'أنجز 47% من مهامه.'], ['performance', 'أداؤه أعلى من زملائه بنسبة 37%.'], ['kpi', 'الهدف 88%.'], ['custody', '83% نشطة.']] as [$kind, $text]) {
            $this->assertNull(FiguresFromTheData::note($text, self::data($kind)), $text);
        }
    }

    public function test_a_figure_not_found_once_does_not_become_known_by_being_in_the_last_summary(): void
    {
        $data = ['previous_summary' => ['overview' => 'وصل 5000 زائر.'], 'reports' => self::data('digest')['reports']];
        $told = CheckList::notes('وصل 5000 زائر.', ['reports' => $data['reports']]);
        $this->assertStringContainsString('5000', $told[0]);
        $this->assertStringContainsString('5000', implode(CheckList::notes('وصل 5000 زائر.', $data, [], $told)));
        // قاله تقريرٌ بعدها ⇒ صار معلوماً
        $data['reports'][] = ['n' => 4, 'done' => 'وصل 5000 زائر'];
        $this->assertSame([], CheckList::notes('وصل 5000 زائر.', $data, [], $told));
    }

    public function test_a_proposed_number_is_not_a_claim(): void
    {
        $line = 'ارفع الرضا إلى 95% خلال 120 يوماً.';
        $this->assertNull(FiguresFromTheData::note($line, self::data('kpi'), [], [$line]));
        $this->assertNotNull(FiguresFromTheData::note($line, self::data('kpi')), 'والسطرُ نفسُه روايةً يُنبَّه عليه');
        $this->assertNotNull(FiguresFromTheData::note($x = 'خسرنا 900 د.ك فارفع الرضا.', self::data('kpi'), [], [$x]));
    }

    public function test_two_currencies_are_never_added_or_compared_and_each_still_adds_up_alone(): void
    {
        $said = ['reports' => [['done' => 'صرفنا 140 دينار'], ['done' => 'صرفنا 260 دولار'], ['done' => 'صرفنا 110 دولار'], ['done' => 'ودفعنا 65 د.ك للمورد']]];
        $rows = ['rows' => [['amount' => 140, 'hours' => 120, 'currency' => 'KWD'], ['amount' => 260, 'hours' => 90, 'currency' => 'USD'], ['amount' => 110, 'hours' => 30, 'currency' => 'USD']], 'total' => 510];
        $facts = ['by_currency' => ['KWD' => 140, 'USD' => 260]];
        foreach ([[$said, 'المجموع 400 دولار.'], [$said, 'المجموع 250 دينار.'], [$rows, 'المجموع 400 دولار.'], [$rows, 'الأوّل 53.8% من الثاني.'], [$facts, 'الفرق 120 دولار.'], [$facts, 'حصّة الدينار 35%.'],
            // ومجموعُ عملةٍ لا يُقال بغيرها، ولا ما يجمعه السطرُ نفسُه
            [$said, 'المجموع 370 دينار.'], [$said, 'صرفنا 140 دينار و260 دولار، والمجموع 400 دولار.'], [$said, 'صرفنا 140 دينار و$260، أي $400.']] as [$data, $line]) {
            $this->assertNotNull(FiguresFromTheData::note($line, $data), $line);
        }
        foreach ([[$said, 'المجموع 370 دولار.'], [$said, 'المجموع 205 دينار.'], [$said, 'صرفنا 260 دولار و110 دولار، أي 370 دولار.'], [$rows, 'المجموع 370 دولار.'], [$rows, 'عملوا 240 ساعة.']] as [$data, $line]) {
            $this->assertNull(FiguresFromTheData::note($line, $data), $line);
        }
    }

    /** عددٌ دون المئة بلا وحدة: يُسأل عنه إن جاوز ما يستطيع القارئُ عدَّه في البيانات، وما دونه قد يكون عدَّه هو */
    public function test_a_small_number_without_a_unit_is_asked_about_when_nothing_in_the_data_could_be_counted_to_it(): void
    {
        foreach ([['digest', 'بقي 41 بنداً.', '41'], ['digest', 'حضر 17 شخصاً.', '17'], ['performance', 'أنجز 35 مهمة.', '35'], ['kpi', 'خسرنا 27 عميلاً.', '27'], ['custody', 'عند 31 حائزاً.', '31'], ['digest', 'التقييم 4.7.', '4.7']] as [$kind, $text, $n]) {
            $this->assertStringContainsString($n, (string) FiguresFromTheData::note($text, self::data($kind)), $text);
        }
        foreach ([['digest', 'ذُكر 3 عوائق.'], ['digest', 'شارك 2 من الفريق.'], ['digest', 'كان التقدم 40 ثم 55.'], ['performance', 'فاته 4 تقارير وتأخر في 3.'], ['performance', 'بقيت 8 مهام.'], ['kpi', 'انخفض 12 نقطة في 8 أسابيع.'], ['kpi', 'المتوسط نحو 78.'],
            ['custody', 'أكبر حائز عنده 48 جهازاً.'], ['digest', 'اجتماع 15 سبتمبر الساعة 9:30.'], ['performance', 'معدّله نحو 8.2 ساعة في اليوم.']] as [$kind, $text]) {
            $this->assertNull(FiguresFromTheData::note($text, self::data($kind)), $text);
        }
        $rows = array_map(fn (int $i) => ['done' => 'طلبٌ ' . ($i % 2 ? 'قُبل' : 'رُدّ')], range(1, 12));
        $this->assertNull(FiguresFromTheData::note('بقي 9 طلبات.', ['reports' => $rows]), 'تسعةٌ من اثني عشر قد يعدّها القارئ');
        $this->assertNotNull(FiguresFromTheData::note('بقي 19 طلباً.', ['reports' => $rows]));
        // ومتوسّطٌ من حقائقَ كثيرة يخرج منها أيُّ رقم
        $facts = fn (int $n) => ['a' => array_combine(array_map(fn ($i) => "k{$i}", range(1, $n)), array_map(fn ($i) => $i * 7 + 3, range(1, $n)))];
        $this->assertNull(FiguresFromTheData::note('المعدل 4.5.', $facts(20)));
        $this->assertNotNull(FiguresFromTheData::note('المعدل 4.5.', $facts(40)));
        // تعدادٌ في جملةٍ واحدة يُعدّ، ولو كانت القائمةُ أقصر
        $this->assertNull(FiguresFromTheData::note('ذُكر 5 أعطال.', ['reports' => [['done' => 'تعطّل الدفع، والبحث، والشحن، والدخول، والطباعة']]]));
        $this->assertNotNull(FiguresFromTheData::note('ذُكر 9 أعطال.', ['reports' => [['done' => 'تعطّل الدفع، والبحث، والشحن، والدخول، والطباعة']]]));
    }
}
