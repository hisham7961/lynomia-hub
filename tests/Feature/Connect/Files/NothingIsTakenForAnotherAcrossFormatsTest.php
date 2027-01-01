<?php

namespace Tests\Feature\Connect\Files;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Ceiling;
use App\Support\Connect\Files\FileRefused;
use App\Support\Connect\Files\ImportRefused;
use App\Support\Connect\Files\LookAlikes;
use App\Support\Connect\Files\Looks;
use App\Support\Connect\Files\Stands;
use App\Support\Connect\Files\Takes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\FilesWorld;
use Tests\Concerns\MakesAWorkbook;
use Tests\TestCase;

/**
 * أشقّاءُ ما أثبتته المراجعة حيث يلتقي كشفٌ وجدول، أو يعيد البنكُ أرقامَه، أو يقول عمودٌ واحدٌ شيئين. تكملةُ
 * {@see WhatCanBeReadTwoWaysIsAskedTest}.
 */
class NothingIsTakenForAnotherAcrossFormatsTest extends TestCase
{
    use FilesWorld;
    use MakesAWorkbook;
    use RefreshDatabase;

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-10 09:00:00');
        $this->source = $this->fileSource($this->ours);
    }

    /** كشفٌ ينتهي بثمانين، وجدولٌ برصيده يبدأ منها: الخصمُ الثاني غيرُ الأوّل، أيُّهما جاء أوّلاً. وإعادةُ أيٍّ منهما لا تزيده */
    #[Test]
    public function a_statement_and_a_table_that_follow_each_other_in_one_day_hold_two_movements(): void
    {
        $sta = self::mt940('2026-03-02', '100.000', '2026-03-02', '80.000', [['2026-03-02', '-20.000', '']]);
        $csv = "Date,Description,Amount,Balance\n2026-03-02,Invented payment,-20.000,60.000\n2026-03-03,Sale,5.000,65.000\n";
        foreach ([[['a.sta', $sta], ['b.csv', $csv]], [['b.csv', $csv], ['a.sta', $sta]]] as $at => $order) {
            $source = $this->fileSource($this->ours, name: "Invented account {$at}");
            foreach ($order as $nth => [$name, $said]) {
                $import = $this->read($source, $name, $said);
                self::assertSame($nth === 0 ? null : ['rows' => 1], self::with($import, 'alike_but_apart'), "{$at}: {$name} " . implode(' ', self::codes($import)));
                $this->takeFile($import);
                $this->travel(1)->hours();
            }
            $stood = ['2026-03-02 -20.000000', '2026-03-02 -20.000000', '2026-03-03 5.000000'];
            self::assertSame($stood, $this->told($source));
            foreach ($order as [$name, $said]) {
                $again = $this->read($source, $name, $said . "\n");
                self::assertNull(self::with($again, 'alike_but_apart'), "{$at}: {$name} ثانيةً");
                $this->takeFile($again);
                self::assertSame($stood, $this->told($source));
            }
        }
    }

    /** والكشفُ وجدولُه للأيّام نفسِها يوافق رصيدُهما: لا سؤال */
    #[Test]
    public function a_table_of_the_days_of_a_statement_that_agrees_with_it_asks_nothing(): void
    {
        $this->takeFile($this->bring($this->source, 'a.sta', self::mt940('2026-03-01', '100.000', '2026-03-03', '65.000', [['2026-03-02', '-20.000', ''], ['2026-03-02', '-20.000', ''], ['2026-03-03', '5.000', '']])));
        $again = $this->read($this->source, 'b.csv', "Date,Description,Amount,Balance\n2026-03-02,Invented payment,-20.000,80.000\n2026-03-02,Invented payment,-20.000,60.000\n2026-03-03,Invented payment,5.000,65.000\n");
        self::assertSame([], array_intersect(['alike_but_apart', 'may_be_another', 'stand_under_another_number'], self::codes($again)));
        $this->takeFile($again);
        self::assertCount(3, $this->told());
    }

    /** وجدولٌ رصيدُه لا يلتقي رصيدَ الكشف في يومهما: يُسأل */
    #[Test]
    public function a_table_whose_balances_do_not_meet_the_statement_is_asked_about(): void
    {
        $this->takeFile($this->bring($this->source, 'a.sta', self::mt940('2026-03-02', '100.000', '2026-03-02', '80.000', [['2026-03-02', '-20.000', '']])));
        $later = $this->read($this->source, 'b.csv', "Date,Description,Amount,Balance\n2026-03-02,Invented payment,-20.000,40.000\n2026-03-03,Sale,5.000,45.000\n");
        self::assertSameByKey(['rows' => 1, 'day' => '2026-03-02'], self::with($later, 'may_be_another'));
    }

    /** بنكٌ يعدّ حركاتِه من جديدٍ في كلِّ كشف: الرقمُ والمبلغُ واليومُ أنفسُها، والكشفُ الثاني يبدأ حيث انتهى الأوّل */
    #[Test]
    public function a_number_that_begins_again_in_the_statement_that_follows_is_another_movement(): void
    {
        $first = self::mt940('2026-03-02', '100.000', '2026-03-02', '80.000', [['2026-03-02', '-20.000', '1']]);
        $second = self::mt940('2026-03-02', '80.000', '2026-03-03', '65.000', [['2026-03-02', '-20.000', '1'], ['2026-03-03', '5.000', '2']], number: '2');
        foreach ([[$first, $second], [$second, $first]] as $at => $order) {
            $source = $this->fileSource($this->ours, name: "Invented account {$at}");
            $this->takeFile($this->bring($source, 'a.sta', $order[0]));
            $this->travel(1)->hours();
            $next = $this->bring($source, 'b.sta', $order[1]);
            self::assertSame(['rows' => 1], self::with($next, 'alike_but_apart'), (string) $at);
            $this->takeFile($next);
            self::assertCount(3, $this->told($source));
            foreach ($order as $one) {
                $again = $this->bring($source, 'c.sta', $one . "\r\n");
                self::assertSame([], array_intersect(['alike_but_apart', 'number_used_again'], self::codes($again)));
                $this->takeFile($again);
                self::assertCount(3, $this->told($source));
            }
        }
    }

    /** وفي الجدول: الرقمُ والمبلغُ واليومُ أنفسُها، والرصيدُ بجانبها غيرُه */
    #[Test]
    public function a_number_with_another_balance_beside_it_is_asked_about(): void
    {
        $table = static fn (string $balance): string => "Reference,Transaction ID,Date,Description,Amount,Balance\n,1,2026-03-02,Coffee,-20.500,{$balance}\n";
        $this->takeFile($this->read($this->source, 'morning.csv', $table('80.500')));
        self::assertNull(self::with($this->read($this->source, 'same.csv', $table('80.500') . "\n"), 'number_with_another_balance'));
        self::assertSameByKey(['rows' => 1, 'at' => 2], self::with($this->read($this->source, 'evening.csv', $table('60.000')), 'number_with_another_balance'));
    }

    /** قهوةٌ ثم ردُّها ثم قهوة: الرصيدُ بعد الثالثة هو الرصيدُ بعد الأولى. وملفٌّ فيه الردُّ والثالثةُ وحدَهما قد يعني أيَّ الاثنتين */
    #[Test]
    public function a_balance_that_came_back_to_where_it_was_does_not_say_which_it_is(): void
    {
        $this->takeFile($this->read($this->source, 'morning.csv', "Date,Description,Amount,Balance\n2026-03-01,Sale,1.000,100.000\n2026-03-02,Coffee,-20.000,80.000\n"));
        $evening = $this->read($this->source, 'evening.csv', "Date,Description,Amount,Balance\n2026-03-02,Back,20.000,100.000\n2026-03-02,Coffee,-20.000,80.000\n2026-03-03,Sale,5.000,85.000\n");
        self::assertSameByKey(['rows' => 1, 'day' => '2026-03-02'], self::with($evening, 'may_be_another'));
        // واليومُ كلُّه: ما جاء بعد الصباح يقف بعده، نزولاً وصعوداً، فلا سؤال
        $rows = ['2026-03-02,Coffee,-20.000,80.000', '2026-03-02,Tea,-3.000,77.000', '2026-03-03,Sale,5.000,82.000'];
        foreach ([$rows, array_reverse($rows)] as $order) self::assertNull(self::with($this->read($this->source, 'day.csv', "Date,Description,Amount,Balance\n" . implode("\n", $order) . "\n"), 'may_be_another'));
    }

    /** بلا رقمٍ ولا رصيدٍ ولا شيءَ جديدٍ فيه: إمّا الملفُّ نفسُه وإمّا أخرى مثلُها، فلا يُسكت */
    #[Test]
    public function a_table_that_brings_nothing_new_and_proves_nothing_is_asked_about(): void
    {
        $this->takeFile($this->read($this->source, 'morning.csv', "Date,Description,Amount\n2026-03-02,Coffee,-20.500\n"));
        self::assertSameByKey(['rows' => 1, 'day' => '2026-03-02'], self::with($this->read($this->source, 'evening.csv', "Date,Description,Amount\n2026-03-02,Coffee,-20.500\n\n"), 'may_be_another'));
        // ويومٌ جديدٌ بعده لا يقول إنّ قهوةَ هذا هي قهوةُ ذاك
        self::assertSameByKey(['rows' => 1, 'day' => '2026-03-02'], self::with($this->read($this->source, 'both.csv', "Date,Description,Amount\n2026-03-02,Coffee,-20.500\n2026-03-03,Sale,9.000\n"), 'may_be_another'));
    }

    /** الملفُّ نفسُه حرفاً بحرفٍ يُقال إنّه أُدخل، ولا يُسأل عنه شيء. وبعد استرجاعه يدخل بلا سؤال */
    #[Test]
    public function the_very_same_file_is_told_and_not_asked_about(): void
    {
        $said = "Date,Description,Amount\n2026-03-02,Coffee,-20.50\n2026-03-03,Sale,9.00\n";
        $this->takeFile($first = $this->read($this->source, 'a.csv', $said));
        $again = $this->read($this->source, 'b.csv', $said);
        self::assertContains('brought_before', self::codes($again));
        self::assertSame([], Looks::asked($again->found['findings']));
        $this->undoFile($first->refresh());
        self::assertSame([], self::codes($this->read($this->source, 'c.csv', $said)));
    }

    /** كشفٌ بلا رصيدٍ يوافق ما قبله، أو جدولٌ بعد كشفٍ بلا أرصدة: ما يُترك لأنه يشبه غيرَه يُسأل عنه بأيِّ صيغةٍ كان */
    #[Test]
    public function what_is_left_out_of_a_statement_or_a_table_without_balances_is_asked_about(): void
    {
        $this->takeFile($this->bring($this->source, 'a.sta', self::mt940('2026-03-01', '100.000', '2026-03-02', '80.000', [['2026-03-02', '-20.000', '']])));
        self::assertSameByKey(['rows' => 1, 'day' => '2026-03-02'], self::with($this->read($this->source, 'b.csv', "Date,Description,Amount\n2026-03-02,Invented payment,-20.000\n2026-03-03,Sale,9.000\n"), 'may_be_another'));
    }

    /** بنكٌ أعاد رقمَه وبين الكشفين ما لم يُحضَر: الرقمُ والمبلغُ واليومُ أنفسُها، والرصيدان لا يلتقيان */
    #[Test]
    public function a_number_that_stands_where_the_balances_do_not_meet_is_asked_about(): void
    {
        $one = static fn (string $opening, string $closing, string $number): string => self::mt940('2026-03-02', $opening, '2026-03-02', $closing, [['2026-03-02', '-20.000', '1']], number: $number);
        $this->takeFile($this->bring($this->source, 'a.sta', $one('100.000', '80.000', '1')));
        self::assertNull(self::with($this->bring($this->source, 'again.sta', $one('100.000', '80.000', '1') . "\r\n"), 'number_with_another_balance'));
        self::assertSame(1, self::with($this->bring($this->source, 'b.sta', $one('60.000', '40.000', '3')), 'number_with_another_balance')['rows'] ?? null);
    }

    /** رصيدٌ قامت به اثنتان: تُعرف كلٌّ بجارتها، نزولاً وصعوداً. وسطرٌ وحدَه لا يُعرف فيُسأل عنه */
    #[Test]
    public function of_two_at_one_balance_each_is_known_by_what_stands_beside_it(): void
    {
        $lines = ['-20.500,79.500', '20.500,100.000', '20.500,120.500', '-20.500,100.000', '-20.500,79.500'];
        $table = static fn (array $some): string => "Date,Description,Amount,Balance\n" . implode('', array_map(static fn (string $one): string => "2026-03-02,Invented payment,{$one}\n", $some));
        $keys = static fn (ConnectImport $one): array => DB::table('connect_import_rows')->where('connect_import_id', $one->id)->orderBy('line')->pluck('key')->all();
        $this->takeFile($whole = $this->read($this->source, 'whole.csv', $table($lines)));
        foreach ([[0, 3], [1, 4], [2, 3], [3, 2]] as [$from, $many]) foreach ([false, true] as $isUp) {
            $some = array_slice($lines, $from, $many);
            $part = $this->read($this->source, "part{$from}.csv", $table($isUp ? array_reverse($some) : $some));
            self::assertNull(self::with($part, 'may_be_another'), "{$from}+{$many} " . ($isUp ? 'صعوداً ' : 'نزولاً ') . implode(' ', self::codes($part)));
            $this->takeFile($part);
            $its = array_slice($keys($whole), $from, $many);
            self::assertSame($isUp ? array_reverse($its) : $its, $keys($part), "{$from}+{$many}");
        }
        self::assertSameByKey(['rows' => 1, 'day' => '2026-03-02'], self::with($this->read($this->source, 'alone.csv', $table([$lines[4]])), 'may_be_another'));
        self::assertNull(self::with($this->read($this->source, 'again.csv', $table($lines) . "\n"), 'may_be_another'));
    }

    /** ملفّان باقيان يقول كلٌّ منهما دفعةً من اثنتين متشابهتين، وأحدُهما لا يقول رصيدَها: أهي نفسُها أم الأخرى؟ لا يُخمَّن */
    #[Test]
    public function taking_a_file_back_stops_where_it_is_not_known_which_one_another_file_says(): void
    {
        [$first, $second, $head] = ["2026-03-02,Invented payment,20.500,120.500\n", "2026-03-02,Invented payment,20.500,141.000\n", "Date,Description,Amount,Balance\n"];
        $this->takeFile($whole = $this->read($this->source, 'whole.csv', $head . $first . $second));
        $this->takeFile($second = $this->read($this->source, 'second.csv', $head . $second));
        $plain = $this->bring($this->source, 'plain.csv', "Date,Description,Amount\n2026-03-02,Invented payment,20.500\n");
        $this->takeFile($plain = $this->readAsProposed($plain, ['amounts' => 'point']));

        self::assertRefused('others_say_one_like_it', fn () => $this->undoFile($whole->refresh()));
        self::assertSame(ConnectImport::TAKEN, $whole->refresh()->state);
        self::assertCount(2, $this->told());

        // وبلا ما لا يقول رصيدَه يُعرف
        self::assertSame([(int) $plain->id], $whole->found['only_with']);
        self::assertSame([[(int) $plain->id], [(int) $second->id]], $whole->found['ways']);
        $this->undoFile($plain->refresh());
        self::assertRefused('looked_at_meanwhile', fn () => $this->undoFile($whole->refresh(), with: [(int) $plain->id]));
        $this->undoFile($whole->refresh());
        self::assertSame(['2026-03-02 20.500000'], $this->told());
    }

    /** ثلاثةُ ملفّاتٍ يمنع كلٌّ منها استرجاعَ غيره: تُسترجع معاً، في ملفٍّ كبيرٍ لا يُنظر فيه إلا حين يُحمل العملُ كما في الصغير. ثم يُحضَر ما يُراد */
    #[Test]
    #[TestWith([3])]
    #[TestWith([6_000])]
    public function files_that_stop_each_other_are_taken_back_together(int $rows): void
    {
        $plain = fn (string $name, string $more = ''): ConnectImport => $this->read($this->source, $name, "Date,Description,Amount\n2026-03-02,Invented payment,20.500\n{$more}");
        $this->takeFile($whole = $this->read($this->source, 'whole.csv', "Date,Description,Amount,Balance\n2026-03-02,Invented payment,20.500,120.500\n2026-03-02,Invented payment,20.500,141.000\n"));
        $this->takeFile($first = $plain('first.csv'));
        $this->takeFile($second = $plain('second.csv', "2026-03-05,Rent,-1.000\n"));
        $this->takeFile($kept = $plain('kept.csv', "2026-03-06,Gift,3.000\n"));
        // عددُ أسطره وحدَه يقول متى يُنظر فيه
        ConnectImport::query()->where('connect_source_id', $this->source->id)->update(['rows_read' => $rows]);
        $others = [(int) $first->id, (int) $second->id, (int) $kept->id];

        if ($rows > 5_000) {
            $whole = $this->undoFile($whole->refresh());
            self::assertSame([ConnectImport::TAKEN, 'others_say_one_like_it', null], [$whole->state, $whole->state_why, $whole->undone_by]);
        } else {
            self::assertRefused('others_say_one_like_it', fn () => $this->undoFile($whole->refresh()));
        }
        // يكفي أن يبقى منها واحدٌ يُعرف: أيُّها يبقى يختاره شخص
        [$one, $two, $three] = $others;
        self::assertEqualsCanonicalizing([[$one, $two], [$one, $three], [$two, $three]], $whole->refresh()->found['ways']);
        self::assertCount(4, $this->told());
        self::assertRefused('looked_at_meanwhile', fn () => $this->undoFile($whole, with: [(int) $whole->id + 1_000]));

        self::assertSame(ConnectImport::UNDONE, $this->undoFile($whole, with: $others)->state);
        self::assertSame([], $this->told());
        self::assertSame(array_fill(0, 3, [ConnectImport::UNDONE, 'It was the wrong file.', (string) $this->owner->id]), ConnectImport::whereKey($others)->orderBy('id')->get()->map(static fn (ConnectImport $one): array => [$one->state, $one->undone_because, (string) $one->undone_by])->all());
        self::assertSame(4, AuditEntry::query()->where('action', Takes::AUDIT_UNDONE)->count());

        $this->travel(1)->hours();
        $this->takeFile($plain('kept.csv', "2026-03-06,Gift,3.000\n"));
        self::assertSame(['2026-03-02 20.500000', '2026-03-06 3.000000'], $this->told());
    }

    /** أيُّها اختير يكفي: يبقى الآخرُ وما يقوله، ولا يذهب ما لم يُختر */
    #[Test]
    #[TestWith([0])]
    #[TestWith([1])]
    public function taking_back_either_one_of_two_is_enough_and_the_other_stays(int $chosen): void
    {
        $plain = fn (string $name, string $more): ConnectImport => $this->takeFile($this->read($this->source, $name, "Date,Description,Amount\n2026-03-02,Invented payment,20.500\n{$more}"));
        $this->takeFile($whole = $this->read($this->source, 'whole.csv', "Date,Description,Amount,Balance\n2026-03-02,Invented payment,20.500,120.500\n2026-03-02,Invented payment,20.500,141.000\n"));
        $others = [$plain('first.csv', "2026-03-04,Rent,-1.000\n"), $plain('second.csv', "2026-03-05,Rent,-2.000\n2026-03-06,Rent,-3.000\n")];
        self::assertRefused('others_say_one_like_it', fn () => $this->undoFile($whole->refresh()));
        self::assertSame(array_map(static fn (ConnectImport $one): array => [(int) $one->id], $others), $whole->refresh()->found['ways']);

        $this->undoFile($whole, with: [(int) $others[$chosen]->id]);
        self::assertSame([ConnectImport::UNDONE, ConnectImport::TAKEN], [$others[$chosen]->refresh()->state, $others[1 - $chosen]->refresh()->state]);
        self::assertSame([['2026-03-02 20.500000', '2026-03-05 -2.000000', '2026-03-06 -3.000000'], ['2026-03-02 20.500000', '2026-03-04 -1.000000']][$chosen], $this->told());
        // وما بقي يُسترجع وحدَه
        $this->undoFile($others[1 - $chosen]);
        self::assertSame([], $this->told());
    }

    /** أحدُهما يجرّ غيرَه والآخرُ لا يجرّ شيئاً: يُعرض الأقلُّ أوّلاً، ولا يُعرض ما فيه زيادة */
    #[Test]
    public function the_least_that_is_enough_comes_first_and_nothing_is_offered_that_holds_more_than_needed(): void
    {
        $head = "Date,Description,Amount,Balance\n";
        $plain = fn (string $name, string $said): int => (int) $this->takeFile($this->read($this->source, $name, "Date,Description,Amount\n{$said}"))->id;
        $this->takeFile($whole = $this->read($this->source, 'whole.csv', "{$head}2026-03-02,Invented payment,20.500,120.500\n2026-03-02,Invented payment,20.500,141.000\n"));
        $this->takeFile($this->read($this->source, 'later.csv', "{$head}2026-03-09,Gift,3.000,144.000\n2026-03-09,Gift,3.000,147.000\n"));
        $pulls = $plain('pulls.csv', "2026-03-02,Invented payment,20.500\n2026-03-09,Gift,3.000\n");
        $alone = $plain('alone.csv', "2026-03-02,Invented payment,20.500\n");
        $gift = $plain('gift.csv', "2026-03-09,Gift,3.000\n");
        self::assertRefused('others_say_one_like_it', fn () => $this->undoFile($whole->refresh()));

        $ways = $whole->refresh()->found['ways'];
        self::assertSame([$alone], $ways[0]);
        self::assertContains([$pulls, $gift], $ways);
        self::assertNotContains([$pulls], $ways);
        foreach ($ways as $at => $one) foreach ($ways as $other => $its) if ($at !== $other) self::assertNotSame([], array_diff($one, $its));
        $this->undoFile($whole, with: $ways[0]);
        self::assertSame(['2026-03-02 20.500000', '2026-03-09 3.000000', '2026-03-09 3.000000'], $this->told());
    }

    /** انقطع بعد أن ذهب بعضُها: يُقال عن كلٍّ منها، ومن طلبه ثانيةً أتمّه */
    #[Test]
    public function taking_files_back_together_goes_on_where_it_broke_off(): void
    {
        $plain = fn (string $name, string $more): ConnectImport => $this->read($this->source, $name, "Date,Description,Amount\n2026-03-02,Invented payment,20.500\n{$more}");
        $this->takeFile($whole = $this->read($this->source, 'whole.csv', "Date,Description,Amount,Balance\n2026-03-02,Invented payment,20.500,120.500\n2026-03-02,Invented payment,20.500,141.000\n"));
        $this->takeFile($first = $plain('first.csv', "2026-03-04,Rent,-1.000\n"));
        $this->takeFile($second = $plain('second.csv', "2026-03-05,Rent,-1.000\n"));
        $with = [(int) $first->id, (int) $second->id];
        self::assertRefused('others_say_one_like_it', fn () => $this->undoFile($whole->refresh()));

        // ذهب الأوّلُ كلُّه وانقطع العملُ عند الثاني
        $isBroken = true;
        DB::listen(static function ($query) use (&$isBroken, $second): void {
            if ($isBroken && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'rows_gone + ') && in_array($second->id, $query->bindings, false)) throw new ImportRefused('broke_off');
        });
        self::assertSame(ConnectImport::STOPPED, $this->undoFile($whole->refresh(), with: $with)->state);
        self::assertSame([ConnectImport::UNDONE, ConnectImport::TAKEN], [$first->refresh()->state, $second->refresh()->state]);

        $isBroken = false;
        self::assertSame(ConnectImport::UNDONE, $this->undoFile($whole->refresh())->state);
        self::assertSame(ConnectImport::UNDONE, $second->refresh()->state);
        self::assertSame([], $this->told());
    }

    /** ألوفٌ متشابهةٌ بلا نهايةٍ لوقتها: الساعةُ تُسأل داخل الصفحة */
    #[Test]
    public function the_clock_is_asked_between_one_look_alike_and_another(): void
    {
        $ceiling = 'takes_too_long';
        $line = ['made' => 'f:' . str_repeat('a', 40), 'balance' => '1', 'day' => '2026-03-02'];
        try {
            Ceiling::within(-1, fn (): array => (new LookAlikes($this->source, app(Stands::class), []))->settle([$line]));
            self::fail('لم تُسأل الساعة');
        } catch (FileRefused $refused) {
            self::assertSame($ceiling, $refused->why);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function mixed(): iterable
    {
        yield 'كلمةٌ ثالثةٌ في العمود' => ["Date,Description,Amount,Type\n2026-03-13,Rent,500.250,DR\n2026-03-14,Sale,20.500,CR\n2026-03-15,Fixed,-1.000,Reversal\n"];
        yield 'واسمُه لا يقول شيئاً' => ["Date,Description,Amount,Way\n2026-03-13,Rent,500.250,Debit\n2026-03-14,Sale,20.500,Credit\n2026-03-15,Fixed,-1.000,Reversal\n"];
    }

    /** سالبٌ واحدٌ في المبالغ لا يعني أنّ إشاراتِها كلَّها قيلت */
    #[Test]
    #[DataProvider('mixed')]
    public function a_column_that_contradicts_the_sign_beside_it_is_asked_about_though_one_amount_is_negative(string $said): void
    {
        self::assertNotNull(self::with($this->read($this->source, 'bank.csv', $said), 'direction_not_read'));
    }

    /** `27-Jan-05` يناير 2027 أو السابعُ والعشرون منه في 2005. و`05-Jan-27` المألوفةُ لا يُسأل عنها */
    #[Test]
    public function a_named_month_after_a_year_of_two_figures_is_asked_about_and_the_usual_way_is_not(): void
    {
        $this->travelTo('2027-02-01 09:00:00');
        $table = static fn (string ...$days): string => "Date,Description,Amount\n" . implode('', array_map(static fn (string $one): string => "{$one},Rent,-500.250\n", $days));
        foreach ([['27-Jan-05'], ['27-Jan-01', '27-Jan-15', '27-Jan-31'], ['27-يناير-05']] as $days) {
            $asked = $this->bring($this->source, 'bank.csv', $table(...$days));
            self::assertContains('days_not_settled', $asked->found['open'], implode(' ', $days));
            self::assertEqualsCanonicalizing(['named', 'yynamed'], $asked->found['days']);
        }
        foreach ([['05-Jan-27'], ['05-Jan-27', '15-Jan-27', '31-Jan-27'], ['05-Jan-2027'], ['28-Dec-26', '05-Jan-27'], ['27-Jan-26']] as $days) {
            self::assertNotContains('days_not_settled', $this->bring($this->source, 'bank.csv', $table(...$days))->found['open'], implode(' ', $days));
        }
        $this->takeFile($this->readAsProposed($this->bring($this->source, 'bank.csv', $table('27-Jan-05')), ['amounts' => 'point', 'days' => 'yynamed']));
        self::assertSame(['2027-01-05 -500.250000'], $this->told());
    }

    /** ما يحسبه Excel يترك ذيلاً وراء خمس عشرة خانة. ليس كسراً كتبه أحد، فلا يُردّ به السطر */
    #[Test]
    public function the_tail_a_computation_leaves_is_not_a_longer_amount(): void
    {
        $cells = '<row r="1"><c r="A1" t="inlineStr"><is><t>Date</t></is></c><c r="B1" t="inlineStr"><is><t>Description</t></is></c><c r="C1" t="inlineStr"><is><t>Amount</t></is></c></row>';
        foreach (['0.30000000000000004', '1234.5600000000002', '-20.099999999999998', '1.1234567'] as $at => $value) $cells .= '<row r="' . ($at + 2) . '"><c r="A' . ($at + 2) . '" t="inlineStr"><is><t>2026-03-1' . $at . '</t></is></c><c r="B' . ($at + 2) . '" t="inlineStr"><is><t>Sale</t></is></c><c r="C' . ($at + 2) . '"><v>' . $value . '</v></c></row>';
        $book = self::workbook(['A' => [['Date']]], ['xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $cells . '</sheetData></worksheet>']);
        $json = '[{"Date":"2026-03-10","Description":"Sale","Amount":0.30000000000000004},{"Date":"2026-03-11","Description":"Sale","Amount":1234.5600000000002},{"Date":"2026-03-12","Description":"Sale","Amount":-20.099999999999998},{"Date":"2026-03-13","Description":"Sale","Amount":1.1234567}]';
        foreach (['bank.xlsx' => $book, 'bank.json' => $json] as $name => $said) {
            $source = $this->fileSource($this->ours, name: "Invented {$name}");
            $import = $this->read($source, $name, $said);
            self::assertSame(['more_decimals_than_kept' => 1], $import->found['seen']['reasons'], $name);
            $this->takeFile($import);
            self::assertSame(['2026-03-10 0.300000', '2026-03-11 1234.560000', '2026-03-12 -20.100000'], $this->told($source), $name);
        }
    }

    /** ساعةُ الجدول غيرُ ساعة المصدر: كلُّ لحظةٍ فيه، قيلت منطقتُها بجانبها أو قالها شخصٌ للجدول، يومُها يومُ المصدر */
    #[Test]
    public function an_instant_falls_on_the_day_of_the_source_whatever_clock_the_table_keeps(): void
    {
        $import = $this->bring($this->source, 'bank.csv', "Date,Description,Amount\n2026-03-05T22:30:00Z,Rent,-20.000\n2026-03-05T22:30:00,Rent,-21.000\n");
        $this->takeFile($this->readAsProposed($import, ['amounts' => 'point', 'zone' => 'UTC']));
        self::assertSame(['2026-03-06 -20.000000', '2026-03-06 -21.000000'], $this->told());
    }

    /** ورصيدُ آخر الكشف لحظةٌ كذلك: يومُه في رقمه هو اليومُ الذي يُحسب فيه */
    #[Test]
    public function a_balance_at_an_instant_is_kept_under_the_day_of_the_source(): void
    {
        $this->takeFile($this->bring($this->source, 'march.ofx', "OFXHEADER:100\r\nDATA:OFXSGML\r\nVERSION:102\r\nENCODING:USASCII\r\nCHARSET:1252\r\n\r\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>KWD<BANKACCTFROM><BANKID>KWNB01<ACCTID>0100200300<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>20260301<DTEND>20260305"
            . '<STMTTRN><TRNTYPE>OTHER<DTPOSTED>20260305<TRNAMT>-20.000<FITID>F1</STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>80.000<DTASOF>20260305223000[0:GMT]</LEDGERBAL></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>'));
        $balance = $this->standing($this->source, 'balances')[0];
        self::assertSame(['booked:KWD:2026-03-06', '2026-03-06'], [$balance->key, substr((string) $balance->on_day, 0, 10)]);
    }

    /** شركةُ توصيلٍ تكتب رسمَها بسالبه: الصافي يقول إنه رسمٌ خُصم. وحيث لا يقوله يُسأل */
    #[Test]
    public function a_delivery_fee_written_with_its_minus_is_still_a_fee(): void
    {
        $carrier = $this->fileSource($this->ours, 'carrier', 'Invented carrier');
        $given = ['kind' => 'cod_statement', 'given' => ['key' => 'P-1', 'made_on' => '2026-03-31']];
        $take = function (string $said) use ($carrier, $given): ConnectImport {
            $import = $this->bring($carrier, 'cod.csv', $said, $given);

            return in_array('shape_needed', self::codes($import), true) ? $this->readAsProposed($import, ['amounts' => 'point'], ['given' => $given['given']]) : $import;
        };
        $unsure = $take("Tracking number,COD,Delivery fee,Net\nAWB-1,18.500,-1.250,18.000\n");
        self::assertSame(['rows' => 1], self::with($unsure, 'fee_with_a_minus'), implode(' ', self::codes($unsure)));

        $import = $take("Tracking number,COD,Delivery fee,Net\nAWB-1,18.500,-1.250,17.250\nAWB-2,10.000,1.000,9.000\n");
        self::assertSame([], array_intersect(['fee_with_a_minus', 'lines_do_not_add_up'], self::codes($import)), implode(' ', self::codes($import)));
        $this->takeFile($import);
        self::assertSame(['1.250000', '1.000000'], array_map(static fn (object $one): string => self::amount($one->fee, 6), DB::table('fabric_payout_items')->orderBy('id')->get()->all()));
    }

    private function read(ConnectSource $source, string $name, string $said): ConnectImport
    {
        $import = $this->bring($source, $name, $said);

        return array_intersect(['shape_needed', 'headings_changed'], self::codes($import)) !== [] ? $this->readAsProposed($import, ['amounts' => 'point']) : $import;
    }

    /** @return list<string> */
    private function told(?ConnectSource $source = null): array
    {
        return array_map(static fn (object $one): string => substr((string) $one->booked_on, 0, 10) . ' ' . $one->amount, $this->standing($source ?? $this->source, 'movements'));
    }
}
