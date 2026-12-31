<?php

namespace Tests\Feature\Review30;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Looks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/** الجولةُ الثانية، على إصلاحات الأولى. وما يُقبل هنا الصوابُ أو سؤالٌ قبل الإدخال. */
class WhatIsAskedAndTakenBackTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    private const PLAIN = "Date,Description,Amount\n";

    private const BALANCED = "Date,Description,Amount,Balance\n";

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-10 09:00:00');
        $this->source = $this->fileSource($this->ours);
    }

    /** جدولان يتتابعان ويلتقيان في يومٍ واحدٍ بلا رقمٍ ولا رصيد: قهوةُ المساء تضيع لأنها تشبه قهوةَ الصباح. ويُسأل عن ذلك في ملفّ اليوم الواحد وحدَه */
    #[Test]
    public function a_table_that_begins_on_the_day_the_other_ended_is_asked_about_what_looks_the_same(): void
    {
        $this->takeFile($this->explained($this->bring($this->source, 'first.csv', self::PLAIN . "2026-03-02,Rent,-500.250\n2026-03-03,Coffee,-20.500\n")));
        $this->travel(1)->hours();
        $next = $this->bring($this->source, 'next.csv', self::PLAIN . "2026-03-03,Coffee,-20.500\n2026-03-04,Sale,20.500\n");

        self::assertNotSame([], $this->asked($next), 'لم يُسأل عن شيء: ' . implode(' ', self::codes($next)));
    }

    /** الكشفُ انتهى برصيد 120.5 والسطرُ يقول إن رصيدَه 141: إيداعٌ آخر يضيع، لأنّ الجدول يُقرأ نزولاً وصعوداً فلا يُسأل عن أرصدته */
    #[Test]
    public function a_line_whose_balance_the_statement_never_reached_is_not_the_one_in_the_statement(): void
    {
        $this->takeFile($this->bring($this->source, 'noon.sta', self::mt940('2026-03-02', '100.000', '2026-03-02', '120.500', [['2026-03-02', '20.500', '']])));
        $this->travel(1)->hours();
        $evening = $this->explained($this->bring($this->source, 'evening.csv', self::BALANCED . "2026-03-02,Invented payment,20.500,141.000\n2026-03-02,Invented payment,-20.500,120.500\n"));

        if ($this->asked($evening) !== []) return;
        $this->takeFile($evening);
        self::assertCount(3, $this->standing($this->source, 'movements'), 'ضاع إيداعٌ بلا سؤال: ' . implode(' ', self::codes($evening)));
    }

    /** استُرجع الأوسطُ وما فيه كلُّه يقوله الباقيان: فذهبت معه حركةٌ ليست له وحدَه، لأنّ مثيلتَين عاد رصيدُهما إلى ما كان نُسبتا إلى رقمٍ واحد */
    #[Test]
    public function taking_a_file_back_leaves_every_movement_the_others_still_say(): void
    {
        $lines = ['-20.500,79.500', '20.500,100.000', '20.500,120.500', '-20.500,100.000', '-20.500,79.500'];
        $table = static fn (int $from, int $to): string => self::BALANCED . implode('', array_map(static fn (string $one): string => "2026-03-02,Invented payment,{$one}\n", array_slice($lines, $from, $to - $from + 1)));
        $taken = [];
        foreach ([[0, 2], [0, 4], [1, 4]] as $nth => [$from, $to]) {
            $import = $this->explained($this->bring($this->source, "part{$nth}.csv", $table($from, $to)));
            if ($this->asked($import) !== []) return;
            $taken[] = $this->takeFile($import);
            $this->travel(1)->hours();
        }
        self::assertCount(5, $this->standing($this->source, 'movements'));

        self::assertSame(ConnectImport::UNDONE, $this->undoFile($taken[1]->refresh())->state);
        self::assertCount(5, $this->standing($this->source, 'movements'), 'ذهب مع الملفّ ما يقوله غيرُه');
    }

    /** رسومٌ متشابهةٌ بالآلاف في يوم: لكلِّ مكانٍ سؤالٌ وحدَه، فملفٌّ من عشرة أسطرٍ يسأل القاعدةَ بعدد ما دخل قبله، ولا ساعةَ تُسأل بينها */
    #[Test]
    public function a_short_file_does_not_ask_once_for_each_movement_that_stands(): void
    {
        $lines = [];
        for ($nth = 1; $nth <= 1_200; $nth++) $lines[] = '2026-03-02,Fee,-0.250,' . number_format(1_000 - $nth * 0.25, 3, '.', '') . "\n";
        $this->takeFile($this->explained($this->bring($this->source, 'day.csv', self::BALANCED . implode('', $lines))));
        $this->travel(1)->hours();

        DB::enableQueryLog();
        $this->bring($this->source, 'end.csv', self::BALANCED . implode('', array_slice($lines, -10)));
        $asked = count(DB::getQueryLog());
        DB::disableQueryLog();

        self::assertLessThan(300, $asked, "عشرةُ أسطرٍ سألت القاعدةَ {$asked} مرّة");
    }

    /** تصديران يتتابعان من حيث انتهى الأوّل (94.75)، وفي اليوم الذي يجمعهما إيداعٌ رُدّ: الإيداعُ التالي بمبلغه يضيع بلا سؤال، ومجموعُ الحركات لا يبلغ الرصيد */
    #[Test]
    public function a_table_that_goes_on_from_a_day_that_came_to_nothing_loses_no_movement(): void
    {
        $this->takeFile($this->explained($this->bring($this->source, 'first.csv', self::BALANCED . "2026-03-02,Fee,-5.250,94.750\n2026-03-03,Payment,20.500,115.250\n2026-03-03,Payment,-20.500,94.750\n")));
        $this->travel(1)->hours();
        $next = $this->bring($this->source, 'next.csv', self::BALANCED . "2026-03-03,Payment,20.500,115.250\n2026-03-04,Sale,7.500,122.750\n");

        if ($this->asked($next) !== []) return;
        $this->takeFile($next);
        self::assertCount(5, $this->standing($this->source, 'movements'), 'ضاع إيداعٌ بلا سؤال: ' . implode(' ', self::codes($next)));
    }

    /** بينهما كشفٌ لم يُحضر، والخطوةُ نفسُها (+7 إلى 114) قامت من قبلُ بكلامٍ آخر: يضيع إيداعٌ بلا سؤال، لأنّ الخطوات تُقاس بلا كلامها */
    #[Test]
    public function the_same_step_with_other_words_does_not_prove_it_is_the_same_movement(): void
    {
        $statement = static fn (string $opening, array $its, string $number): string => str_replace('Invented payment ', '', self::mt940('2026-03-02', $opening, '2026-03-02', '114.000', array_map(static fn (string $one): array => ['2026-03-02', '7.000', ''], $its), number: $number));
        $words = static function (string $said, array $its): string {
            foreach ($its as $one) $said = (string) preg_replace('/^:86:(?!~).*$/m', ":86:~{$one}", $said, 1);

            return str_replace(':86:~', ':86:', $said);
        };
        $first = ['Rent', 'Rent', 'Gift'];
        $this->takeFile($this->bring($this->source, 'first.sta', $words($statement('93.000', $first, '1'), $first)));
        $this->travel(1)->hours();
        $third = $this->bring($this->source, 'third.sta', $words($statement('107.000', ['Rent'], '3'), ['Rent']));

        if ($this->asked($third) !== []) return;
        $this->takeFile($third);
        self::assertCount(4, $this->standing($this->source, 'movements'), 'ضاع إيداعٌ بلا سؤال: ' . implode(' ', self::codes($third)));
    }

    private function explained(ConnectImport $import): ConnectImport
    {
        return in_array('shape_needed', self::codes($import), true) ? $this->readAsProposed($import, ['amounts' => 'point']) : $import;
    }

    /** @return list<string> */
    private function asked(ConnectImport $import): array
    {
        self::assertSame(ConnectImport::LOOKED, $import->state);

        return Looks::asked($import->found['findings'] ?? []);
    }
}
