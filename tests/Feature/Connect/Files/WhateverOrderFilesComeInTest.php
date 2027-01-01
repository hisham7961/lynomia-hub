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

    /** ممّا أخطأ قبل إصلاحه: زاد بعد استرجاعٍ ونقص، وضاع حيث الخطوةُ نفسُها بكلامٍ آخر. والضائعُ في وسط اليوم في المدى نفسِه (5 و24) */
    private const ONCE_WRONG = [69, 147, 564, 1195];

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
        self::assertGreaterThan($this->many['asked'], $this->many['silent'] * 4, (string) json_encode($this->many));
        self::assertGreaterThan($this->many['refused'] * 2, $this->many['undone'], (string) json_encode($this->many));
    }

    /** وما يحضره الناسُ كلَّ أسبوع، أيّاماً كاملةً يعيد كلٌّ منها يومين ممّا قبله، لا يُسأل عنه: لا كشوفاً بلا أرقامٍ ولا جداولَ بأرصدتها ولا هذه بعد تلك */
    #[Test]
    public function ordinary_weeks_that_overlap_ask_nothing(): void
    {
        $asked = [];
        foreach ([['statement'], ['down'], ['up'], ['statement', 'down']] as $nth => $ways) foreach ([1, 2] as $seed) {
            $luck = new Randomizer(new Mt19937($seed));
            [$lines, $balance] = [[], 100_000];
            for ($day = 1; $day <= 20; $day++) for ($left = $luck->getInt(1, 4); $left > 0; $left--) {
                $balance += $amount = [20_500, -20_500, 5_250, -250, 7_000][$luck->getInt(0, 4)];
                $lines[] = ['day' => sprintf('2026-03-%02d', $day), 'amount' => self::figure($amount), 'balance' => self::figure($balance), 'words' => ['Rent', 'Invented payment'][$luck->getInt(0, 1)]];
            }
            $source = $this->fileSource($this->ours, name: "Ordinary {$nth} {$seed}");
            $taken = [];
            foreach ([1, 6, 11, 16] as $week => $from) {
                $its = array_filter($lines, static fn (array $one): bool => $one['day'] >= sprintf('2026-03-%02d', max(1, $from - 2)) && $one['day'] < sprintf('2026-03-%02d', $from + 5));
                $way = $ways[$week % count($ways)];
                $import = $this->bring($source, "week{$week}." . ($way === 'statement' ? 'sta' : 'csv'), self::written($its, $way, $week + 1, false));
                if (in_array('shape_needed', self::codes($import), true)) $import = $this->readAsProposed($import, ['amounts' => 'point']);
                // الحسابُ المخترعُ واحدٌ لمصادرَ عدّةٍ هنا
                foreach (array_diff(Looks::asked($import->found['findings'] ?? []), ['account_of_another_source']) as $one) $asked[] = implode('+', $ways) . " {$seed}/{$week}: {$one}";
                $taken[] = [$this->takeFile($import), $its];
                self::assertNull($this->wrong($source, $taken));
            }
        }
        self::assertSame([], $asked);
    }

    /** @return list<string> ما خالف الحقيقة */
    private function tried(int $seed, string $account): array
    {
        $luck = new Randomizer(new Mt19937($seed));
        $lines = self::timeline($luck);
        $source = $this->fileSource($this->ours, name: $account);
        // أكثرُها قصير: كشفان أو ثلاثةٌ تُقاس حين تدخل. والباقي ملفّاتٌ أكثرُ تدخل ثم تُسترجع
        $isShort = $seed % 3 !== 0;
        $isNumbered = ! $isShort && $luck->getInt(1, 6) === 1;
        $taken = $story = $said = [];
        for ($nth = 0, $files = $isShort ? $luck->getInt(2, 3) : $luck->getInt(4, 7); $nth < $files; $nth++) {
            $its = self::some($luck, $lines, array_column($taken, 1));
            $way = ['statement', 'down', 'up', 'statement', 'down', 'up', 'plain'][$luck->getInt(1, 4) > ($isShort ? 1 : 3) ? 0 : $luck->getInt(0, 6)];
            $contents = self::written($its, $way, $nth + 1, $isNumbered);
            if (in_array($contents, $said, true)) continue;
            $said[] = $contents;
            $story[] = ($isNumbered && $way === 'statement' ? 'numbered ' : '') . "{$way} " . array_key_first($its) . '-' . array_key_last($its);

            $import = $this->bring($source, "part{$nth}." . ($way === 'statement' ? 'sta' : 'csv'), $contents);
            if (array_intersect(['shape_needed', 'headings_changed'], self::codes($import)) !== []) $import = $this->readAsProposed($import, ['amounts' => 'point']);
            $asked = Looks::asked($import->found['findings'] ?? []);
            $this->many[$asked === [] ? 'silent' : 'asked']++;
            // سُئل، ومن يعرف الحقيقةَ يرى أنّ ما سيدخل ليس ما فيه من جديد: لا يُدخله
            $fresh = $import->found['seen']['datasets']['movements']['rows'] - $import->found['seen']['datasets']['movements']['there'];
            if (in_array('stand_under_another_number', $asked, true) || ($asked !== [] && $fresh !== count(array_diff_key($its, ...array_column($taken, 1))))) {
                app(Imports::class)->letGo($import, $this->owner);
                array_pop($story);

                continue;
            }
            $this->takeFile($import);
            $this->travel(1)->minutes();
            $taken[] = [$import, $its];
            $wrong = $this->wrong($source, $taken);
            // سُئل ووافق العددُ وحدَه: من أجاب بنعمٍ أخطأ، ولا شيءَ يُقاس بعده
            if ($wrong !== null) return $asked !== [] ? [] : [self::told($seed, $lines, $story, "بلا سؤال: {$wrong}")];
        }

        // تُسترجع كلُّها واحداً بعد آخر، ويُقاس ما بقي بعد كلٍّ منها
        foreach ($isShort ? [] : $luck->shuffleArray(array_keys($taken)) as $gone) {
            if (! isset($taken[$gone])) continue;
            $its = $taken[$gone][0];
            try {
                self::assertSame(ConnectImport::UNDONE, $this->undoFile($its->refresh())->state);
                $this->many['undone']++;
                unset($taken[$gone]);
                $story[] = "استُرجع {$gone}";
            } catch (ImportRefused $why) {
                self::assertSame(['others_say_one_like_it'], $why->problems);
                $this->many['refused']++;
                self::assertNull($this->wrong($source, $taken), 'رُدّ ولم يمسّ شيئاً');
                // أيُّها اختير يكفي
                $ways = $its->refresh()->found['ways'];
                self::assertNotSame([], $ways);
                $with = $ways[($seed + $gone) % count($ways)];
                self::assertSame(ConnectImport::UNDONE, $this->undoFile($its, with: $with)->state);
                $taken = array_filter($taken, static fn (array $one): bool => $one[0]->id !== $its->id && ! in_array((int) $one[0]->id, $with, true));
                $story[] = "استُرجع {$gone} ومعه " . count($with);
            }
            $wrong = $this->wrong($source, $taken);
            if ($wrong !== null) return [self::told($seed, $lines, $story, $wrong)];
        }

        return [];
    }

    /** @return list<array{day: string, amount: string, balance: string, words: string}> */
    private static function timeline(Randomizer $luck): array
    {
        [$balance, $day, $lines, $seen] = [100_000, 2, [], []];
        for ($left = $luck->getInt(5, 7); $left > 0; $left--) {
            $day += $luck->getInt(0, 5) === 0 ? 1 : 0;
            foreach ($luck->shuffleArray([20_500, -20_500, 20_500, -20_500, 5_250]) as $amount) {
                $words = $luck->getInt(1, 3) === 1 ? 'Rent' : 'Invented payment';
                if (isset($seen["{$day} {$amount} {$words} " . $balance + $amount])) continue;
                $balance += $amount;
                $seen["{$day} {$amount} {$words} {$balance}"] = true;
                $lines[] = ['day' => sprintf('2026-03-%02d', $day), 'amount' => self::figure($amount), 'balance' => self::figure($balance), 'words' => $words];

                break;
            }
        }

        return $lines;
    }

    /**
     * أسطرٌ متتاليةٌ تكون ملفّاً. وأكثرُها ممّا يخدع: فيه جديدٌ يشبه ما دخل، وطرفٌ منه برصيد طرفِ
     * ملفٍّ قبله وليس هو، فقد عاد الرصيدُ إلى ما كان.
     *
     * @param  list<array{day: string, amount: string, balance: string, words: string}>  $lines
     * @param  list<array<int, array{day: string, amount: string, balance: string, words: string}>>  $before
     * @return non-empty-array<int, array{day: string, amount: string, balance: string, words: string}>
     */
    private static function some(Randomizer $luck, array $lines, array $before): array
    {
        $balances = ['100.000', ...array_column($lines, 'balance')];
        $all = $likely = [];
        $said = array_replace([], ...$before);
        // والخطوةُ نفسُها بكلامٍ آخر
        $steps = static fn (array $one): string => "{$one['day']} {$one['amount']} {$one['balance']}";
        $looks = static fn (array $one): string => "{$one['day']} {$one['amount']} {$one['words']}";
        for ($from = 0; $from < count($lines); $from++) for ($to = $from + 1; $to <= count($lines); $to++) {
            $all[] = [$from, $to];
            $its = array_slice($lines, $from, $to - $from, true);
            if (array_intersect(array_map($looks, array_diff_key($its, $said)), array_map($looks, $said)) === []) continue;
            $isStep = array_intersect(array_map($steps, array_diff_key($its, $said)), array_map($steps, $said)) !== [];
            foreach ($before as $one) foreach ([[(int) array_key_first($one), $from], [(int) array_key_last($one) + 1, $to]] as [$edge, $end]) {
                if ($end !== $edge && $balances[$end] === $balances[$edge]) $likely[$isStep ? 1 : 0]["{$from}-{$to}"] = [$from, $to];
            }
        }
        if ($likely !== [] && $luck->getInt(1, 4) > 1) $all = array_values($likely[$luck->getInt(0, 1)] ?? reset($likely));
        [$from, $to] = $all[$luck->getInt(0, count($all) - 1)];

        return array_slice($lines, $from, $to - $from, true);
    }

    /** @param  non-empty-array<int, array{day: string, amount: string, balance: string, words: string}>  $its */
    private static function written(array $its, string $way, int $number, bool $isNumbered): string
    {
        [$first, $last] = [reset($its), end($its)];
        if ($way === 'statement') {
            $opening = self::figure((int) str_replace('.', '', $first['balance']) - (int) str_replace('.', '', $first['amount']));

            $said = self::mt940($first['day'], $opening, $last['day'], $last['balance'], array_map(static fn (array $one, int $at): array => [$one['day'], $one['amount'], $isNumbered ? "NO{$at}" : ''], $its, array_keys($its)), number: (string) $number);
            $words = array_column($its, 'words');

            return (string) preg_replace_callback('/^:86:Invented payment/m', static function () use (&$words): string {
                return ':86:' . array_shift($words);
            }, $said);
        }

        if ($way === 'plain') return "Date,Description,Amount\n" . implode('', array_map(static fn (array $one): string => "{$one['day']},{$one['words']},{$one['amount']}\n", $its));

        return "Date,Description,Amount,Balance\n" . implode('', array_map(static fn (array $one): string => "{$one['day']},{$one['words']},{$one['amount']},{$one['balance']}\n", $way === 'up' ? array_reverse($its) : $its));
    }

    /**
     * @param  array<int, array{ConnectImport, array<int, array{day: string, amount: string, balance: string, words: string}>}>  $taken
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
     * @param  list<array{day: string, amount: string, balance: string, words: string}>  $lines
     * @param  list<string>  $story
     */
    private static function told(int $seed, array $lines, array $story, string $wrong): string
    {
        return "{$seed}: {$wrong} [" . implode(' | ', array_map(static fn (array $one): string => substr($one['day'], 8) . " {$one['amount']}→{$one['balance']}" . ($one['words'] === 'Rent' ? ' Rent' : ''), $lines)) . '] ' . implode('، ', $story);
    }

    private static function figure(int $thousandths): string
    {
        return number_format($thousandths / 1_000, 3, '.', '');
    }
}
