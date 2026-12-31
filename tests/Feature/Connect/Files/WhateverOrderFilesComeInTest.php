<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\ImportRefused;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Looks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * ملفّاتٌ تتداخل كيفما اتّفق من حسابٍ واحد: كشوفٌ بأرقام البنك وبلا أرقام، وجداولُ بأرصدتها نزولاً وصعوداً، وجداولُ بلا أرصدة. والحقيقةُ معروفةٌ هنا، فيُقاس عليها ما
 * قام: لا يُعدّ شيءٌ مرّتين، ولا يضيع شيءٌ بلا سؤال، ولا يذهب مع الاسترجاع إلا ما يقوله الملفُّ وحدَه.
 *
 * البذورُ ثابتةٌ فلا قرعةَ بين تشغيلٍ وآخر، و`FILES_SEEDS=من-إلى` تجرّب غيرَها. وما استُثني حركتان لا يميّزهما شيء: يومٌ ومبلغٌ
 * وكلامٌ ورصيدٌ واحد.
 */
class WhateverOrderFilesComeInTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    private const SEEDS = '1-30';

    /** أخطأت قبل أن يُصلح ما وجدته: ضاع في اثنتين بلا سؤال، وزاد أو نقص في الباقية بعد استرجاع */
    private const ONCE_WRONG = [74, 1146, 573, 612, 1108, 1539];

    /** @var array<string, int> */
    private array $many = ['silent' => 0, 'asked' => 0, 'undone' => 0, 'refused' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-10 09:00:00');
    }

    #[Test]
    public function what_stands_is_what_the_files_say_and_no_more(): void
    {
        $wrong = [];
        foreach ([...range(...array_map(intval(...), explode('-', getenv('FILES_SEEDS') ?: self::SEEDS))), ...self::ONCE_WRONG] as $nth => $seed) $wrong = [...$wrong, ...$this->tried($seed, "Invented account {$nth}")];

        self::assertSame([], $wrong, count($wrong) . ' ' . json_encode($this->many) . "\n" . implode("\n", $wrong));
        // سؤالٌ عن كلِّ شيءٍ ورفضٌ لكلِّ استرجاعٍ لا يُثبتان شيئاً
        self::assertGreaterThan($this->many['asked'], $this->many['silent'], (string) json_encode($this->many));
        self::assertGreaterThan($this->many['refused'] * 2, $this->many['undone'], (string) json_encode($this->many));
    }

    /** @return list<string> ما خالف الحقيقة */
    private function tried(int $seed, string $account): array
    {
        $luck = new Randomizer(new Mt19937($seed));
        $lines = self::timeline($luck);
        $source = $this->fileSource($this->ours, name: $account);
        $isNumbered = $luck->getInt(1, 4) === 1;
        $taken = $story = $said = [];
        for ($nth = 0, $files = $luck->getInt(2, 4); $nth < $files; $nth++) {
            $at = $luck->getInt(0, count($lines) - 1);
            $its = array_slice($lines, $at, $luck->getInt(1, count($lines) - $at), true);
            $way = ['statement', 'down', 'up', 'statement', 'down', 'up', 'plain'][$luck->getInt(0, 6)];
            $contents = self::written($its, $way, $nth + 1, $isNumbered);
            if (in_array($contents, $said, true)) continue;
            $said[] = $contents;
            $story[] = ($isNumbered && $way === 'statement' ? 'numbered ' : '') . "{$way} " . array_key_first($its) . '-' . array_key_last($its);

            $import = $this->bring($source, "part{$nth}." . ($way === 'statement' ? 'sta' : 'csv'), $contents);
            if (array_intersect(['shape_needed', 'headings_changed'], self::codes($import)) !== []) $import = $this->readAsProposed($import, ['amounts' => 'point']);
            $asked = Looks::asked($import->found['findings'] ?? []);
            $this->many[$asked === [] ? 'silent' : 'asked']++;
            // حركةٌ دخلت برقم البنك وجاءت بلا رقم: سُئل عنها، ومن قال نعم عدّها مرّتين
            if (in_array('stand_under_another_number', $asked, true)) {
                app(Imports::class)->letGo($import, $this->owner);
                array_pop($story);

                continue;
            }
            $this->takeFile($import);
            $this->travel(1)->minutes();
            $taken[] = [$import, $its];
            $wrong = $this->wrong($source, $taken);
            // سُئل، ومن أجاب بنعمٍ أخطأ: لا شيءَ يُقاس بعده
            if ($wrong !== null && $asked !== []) return [];
            if ($wrong !== null) return [self::told($seed, $lines, $story, "بلا سؤال: {$wrong}")];
        }

        $gone = $luck->getInt(0, count($taken) - 1);
        try {
            $undone = $this->undoFile($taken[$gone][0]->refresh());
            self::assertSame(ConnectImport::UNDONE, $undone->state);
            $this->many['undone']++;
            unset($taken[$gone]);
            $story[] = "استُرجع {$gone}";
        } catch (ImportRefused $why) {
            self::assertSame(['others_say_one_like_it'], $why->problems);
            $this->many['refused']++;
            $story[] = "لم يُسترجع {$gone}";
        }
        $wrong = $this->wrong($source, $taken);

        return $wrong === null ? [] : [self::told($seed, $lines, $story, $wrong)];
    }

    /** @return list<array{day: string, amount: string, balance: string}> */
    private static function timeline(Randomizer $luck): array
    {
        [$balance, $day, $lines, $seen] = [100_000, 2, [], []];
        for ($left = $luck->getInt(4, 8); $left > 0; $left--) {
            $day += $luck->getInt(0, 2) === 0 ? 1 : 0;
            foreach ($luck->shuffleArray([20_500, -20_500, 20_500, -20_500, 5_250]) as $amount) {
                if (isset($seen["{$day} {$amount} " . $balance + $amount])) continue;
                $balance += $amount;
                $seen["{$day} {$amount} {$balance}"] = true;
                $lines[] = ['day' => sprintf('2026-03-%02d', $day), 'amount' => self::figure($amount), 'balance' => self::figure($balance)];

                break;
            }
        }

        return $lines;
    }

    /** @param  non-empty-array<int, array{day: string, amount: string, balance: string}>  $its */
    private static function written(array $its, string $way, int $number, bool $isNumbered): string
    {
        [$first, $last] = [reset($its), end($its)];
        if ($way === 'statement') {
            $opening = self::figure((int) str_replace('.', '', $first['balance']) - (int) str_replace('.', '', $first['amount']));

            return self::mt940($first['day'], $opening, $last['day'], $last['balance'], array_map(static fn (array $one, int $at): array => [$one['day'], $one['amount'], $isNumbered ? "NO{$at}" : ''], $its, array_keys($its)), number: (string) $number);
        }

        if ($way === 'plain') return "Date,Description,Amount\n" . implode('', array_map(static fn (array $one): string => "{$one['day']},Invented payment,{$one['amount']}\n", $its));

        return "Date,Description,Amount,Balance\n" . implode('', array_map(static fn (array $one): string => "{$one['day']},Invented payment,{$one['amount']},{$one['balance']}\n", $way === 'up' ? array_reverse($its) : $its));
    }

    /**
     * @param  array<int, array{ConnectImport, array<int, array{day: string, amount: string, balance: string}>}>  $taken
     * @return ?string ما زاد وما نقص، وnull حيث قام ما تقوله الملفّاتُ لا غير
     */
    private function wrong(ConnectSource $source, array $taken): ?string
    {
        $true = [];
        foreach ($taken as [, $its]) $true += $its;
        $true = array_map(static fn (array $one): string => "{$one['day']} {$one['amount']}", array_values($true));
        $stands = array_map(static fn (object $one): string => substr((string) $one->booked_on, 0, 10) . ' ' . self::amount($one->amount, 3), $this->standing($source, 'movements'));
        sort($true);
        sort($stands);
        if ($true === $stands) return null;

        return 'قام ' . count($stands) . ' والحقيقةُ ' . count($true);
    }

    /**
     * @param  list<array{day: string, amount: string, balance: string}>  $lines
     * @param  list<string>  $story
     */
    private static function told(int $seed, array $lines, array $story, string $wrong): string
    {
        return "{$seed}: {$wrong} [" . implode(' | ', array_map(static fn (array $one): string => substr($one['day'], 8) . " {$one['amount']}→{$one['balance']}", $lines)) . '] ' . implode('، ', $story);
    }

    private static function figure(int $thousandths): string
    {
        return number_format($thousandths / 1_000, 3, '.', '');
    }
}
