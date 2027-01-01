<?php

namespace Tests\Feature\Review35;

use App\Support\Group\Falls;
use App\Support\Group\GroupLines;
use PHPUnit\Framework\TestCase;

/** الجولةُ الرابعة: أمورٌ عشوائيّةٌ في قيدٍ واحد. الجوابُ إمّا مجموعُها وحدَها، وإمّا «لا يُعرف». لا جوابَ خاطئاً */
class FourthFallsTest extends TestCase
{
    /** @return array{0: list<array{0: string, 1: string, 2: int}>, 1: array<string, int>} سطورٌ، وعلى من تقع */
    private static function matter(int $most): array
    {
        $who = ['أ', 'ب', 'ج', 'د'];
        shuffle($who);
        [$x, $y, $z] = $who;
        $v = mt_rand(1, $most);
        $w = mt_rand(1, $most);

        return match (mt_rand(0, 8)) {
            0 => [[['income', $x, $v], ['asset_current', $y, -$v]], [$x => -$v]],                       // ربحٌ لم يتحقّق
            1 => [[['expense_direct_cost', $x, -$v], ['asset_current', $y, $v]], [$x => $v]],           // تحقّق ربحُ ما مضى
            2 => [[['income_other', $x, $v], ['equity', $y, -$v]], []],                                  // توزيعٌ وصل
            3 => [[['asset_cash', $x, $v], ['equity', $y, -$v]], [$x => $v]],                            // في الطريق
            4 => [[['income_other', $x, $v], ['asset_cash', $x, $w], ['equity', $y, -$v - $w]], [$x => $w]],
            5 => [[['income_other', $x, $v], ['income_other', $z, $w], ['equity', $y, -$v - $w]], []],
            6 => [[['liability_payable', $x, $v], ['asset_receivable', $y, -$v]], []],
            7 => [[['expense', $x, $v], ['liability_payable', $x, -$v]], [$x => -$v]],                   // مصروفٌ مستحقّ
            default => [[['income', $x, $v], ['expense_direct_cost', $x, -$w], ['asset_current', $y, $w - $v]], [$x => $w - $v]],
        };
    }

    public function test_an_answer_is_never_a_wrong_one(): void
    {
        mt_srand(35);
        $wrong = [];
        foreach ([[9, 2, 3], [30, 2, 4], [1000000, 2, 5], [1000000, 6, 9]] as [$most, $least, $max]) {
            $null = 0;
            for ($i = 0; $i < ($least > 5 ? 150 : 700); $i++) {
                $lines = $want = [];
                for ($n = mt_rand($least, $max); $n > 0; $n--) {
                    [$l, $of] = self::matter($most);
                    array_push($lines, ...$l);
                    foreach ($of as $c => $v) $want[$c] = ($want[$c] ?? 0) + $v;
                }
                shuffle($lines);
                $x = Falls::of(['kind' => 'other', 'subject' => null, 'lines' => array_map(fn (array $l) => ['line' => $l[0], 'company' => $l[1], 'debit' => (string) max($l[2], 0), 'credit' => (string) max(-$l[2], 0)], $lines)], new GroupLines());
                if ($x === null) {
                    $null++;
                    continue;
                }
                $got = array_filter(array_map(fn (array $v) => (int) (string) $v['worth'], $x));
                $want = array_filter($want);
                ksort($got);
                ksort($want);
                if ($got !== $want) $wrong["حتى {$most}، {$least}-{$max}"][] = json_encode([$lines, 'قيل' => $got, 'باليد' => $want], JSON_UNESCAPED_UNICODE);
            }
            $this->assertLessThan($i * 0.9, $null);
        }
        $this->assertSame([], array_map(fn (array $w) => [count($w), array_slice($w, 0, 2)], $wrong));
    }
}
