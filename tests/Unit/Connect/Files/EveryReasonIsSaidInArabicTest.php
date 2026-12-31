<?php

namespace Tests\Unit\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Support\Connect\Files\CharacterSet;
use App\Support\Connect\Files\FileRefused;
use App\Support\Connect\Files\Format;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Looks;
use App\Support\Connect\Files\Sentences;
use App\Support\Connect\Files\Written\Amounts;
use App\Support\Connect\Files\Written\WrittenDays;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\Intake\Broken;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * كلُّ رمزٍ يقوله ملفٌّ لشخصٍ له جملةٌ عربيّة، وما في ملفّ الجمل مستعمَلٌ كلُّه.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Files/FilesComeInFromAPageTest.php (every_reason_has_words_in_both_languages)
 */
class EveryReasonIsSaidInArabicTest extends TestCase
{
    #[Test]
    public function whatever_is_found_and_whatever_a_file_can_be_is_said(): void
    {
        foreach ([
            'findings' => array_keys(Looks::FINDINGS), 'levels' => [Looks::STOPS, Looks::ASKS, Looks::SAYS], 'states' => ConnectImport::STATES,
            'formats' => [Format::CSV, Format::XLSX, Format::OFX, Format::MT940, Format::CAMT, Format::JSON], 'days' => WrittenDays::ALL, 'amounts' => Amounts::ALL,
            'kinds' => array_keys(array_filter(Kinds::all(), static fn ($kind): bool => $kind->isPrepared)),
        ] as $group => $codes) {
            $said = array_keys(Sentences::group($group));
            self::assertSame([], array_values(array_diff($codes, $said)), "بلا جملة: {$group}");
            self::assertSame([], array_values(array_diff($said, $codes)), "جملةٌ لا يقولها شيء: {$group}");
        }
        foreach (Kinds::all() as $kind) self::assertMatchesRegularExpression('/\p{Arabic}/u', Sentences::kind($kind->key), $kind->key);
    }

    #[Test]
    public function why_a_file_is_refused_or_breaks_off_or_nothing_is_done_is_said(): void
    {
        $refused = [...array_values(array_filter((new ReflectionClass(FileRefused::class))->getConstants(), is_string(...))), ...self::toldBy(['FileRefused', 'letGo', 'brokeOff'])];
        // ما يقوله من يسأل عن القدرة يُكمَل بحاله
        $refused = [...array_diff(array_unique($refused), ['center_']), 'center_off', 'center_stopped', 'looked_anew', 'undoing_broke_off', 'a_backup_came_back'];
        self::assertGreaterThan(25, count($refused));
        foreach ($refused as $code) self::assertTrue(Sentences::has('refused', $code), "لا جملةَ للرمز refused.{$code}");

        preg_match_all("/\\? '([a-z_]+)' : null,|null : '([a-z_]+)',/", (string) file_get_contents(app_path('Support/Connect/Files/FileSources.php')), $opened);
        $problems = [...array_diff(self::toldBy(['ImportRefused']), ['center_']), ...array_filter([...$opened[1], ...$opened[2]])];
        self::assertGreaterThan(20, count($problems));
        foreach ($problems as $code) self::assertTrue(Sentences::has('problems', $code) || Sentences::has('refused', $code), "لا جملةَ للرمز problems.{$code}");

        preg_match_all("/\\\$problems\\[\\] = '([a-z_]+)|return \\['([a-z_]+)'\\]|'([a-z_]+):' \\. /", (string) file_get_contents(app_path('Support/Connect/Files/Shapes/Shape.php')), $found);
        // وما يمنعه من الاستمارة نفسِها يُقال باسمه كاملاً: `shape.amount_told_twice`
        $shape = array_values(array_unique(array_filter([...$found[1], ...$found[2], ...$found[3], ...self::toldBy(['ImportRefused'], 'shape\\.')])));
        self::assertSame([], array_diff($shape, array_keys(Sentences::group('shape'))));
        self::assertSame([], array_diff(array_keys(Sentences::group('shape')), $shape));

        // وما كُتب ولا يقوله شيءٌ يُحذف
        self::assertTrue(Sentences::has('problems', 'no_permission_for_it'), 'يُقال مع الرفض ٤٠٣');
        $all = [...$refused, ...$problems, 'shape_without_a_name', 'no_permission_for_it'];
        self::assertSame([], array_values(array_diff([...array_keys(Sentences::group('refused')), ...array_keys(Sentences::group('problems'))], $all)));
    }

    #[Test]
    public function why_a_line_was_turned_down_is_said(): void
    {
        $codes = array_unique([...self::toldBy(['Unreadable', 'unread', 'refuse']), 'more_cells_than_columns', 'lines_run_together', 'not_an_entry']);
        // أسماءُ حقولٍ ونوعِ حقائق في النداء نفسِه، لا أسباب
        $codes = array_values(array_diff($codes, ['key', 'movements', 'balances', 'currency', 'sum']));
        self::assertGreaterThan(20, count($codes));
        foreach ([...$codes, ...Broken::REASONS] as $code) self::assertTrue(Sentences::has('lines', $code) || Words::refused($code) !== $code, "لا جملةَ لسبب ردّ السطر {$code}");
        self::assertSame([], array_values(array_diff(array_keys(Sentences::group('lines')), $codes)), 'جملٌ لا يقولها شيء');
    }

    #[Test]
    public function every_sentence_is_arabic_and_says_what_stands_in_it(): void
    {
        foreach (['kinds', 'states', 'levels', 'findings', 'lines', 'refused', 'problems', 'shape', 'days'] as $group) {
            foreach (Sentences::group($group) as $code => $said) {
                self::assertMatchesRegularExpression('/\p{Arabic}/u', $said, "{$group}.{$code}");
                self::assertDoesNotMatchRegularExpression('/[a-z]{3,}_[a-z]+/', $said, "{$group}.{$code}");
            }
        }
        self::assertSame('حدّد العمود الذي فيه: ' . Words::field('booked_on') . '.', Sentences::problem('shape.field_missing:booked_on'));
        self::assertSame('لا يوجد في الجدول عمود «Paid: in».', Sentences::problem('shape.column_unknown:Paid: in'));
        self::assertSame('الأعمدة تختلف عن أعمدة «Invented». الناقص: Paid. الجديد: لا شيء. راجع معناها قبل إدخال أي شيء.', Sentences::finding(['code' => 'headings_changed', 'level' => 'stops', 'with' => ['shape' => 'Invented', 'missing' => ['Paid'], 'new' => []]]));
        foreach (CharacterSet::READ as $letters) self::assertNotSame('', $letters);
    }

    /**
     * الكلماتُ المكتوبةُ بين قوسي نداءٍ أو إنشاء، في ملفّات هذا الجزء كلِّها وفي بابه.
     *
     * @param  list<string>  $calls
     * @param  string  $before  نمطُ ما يسبق الرمزَ في كلمته، ولا يعود معه
     * @return list<string>
     */
    private static function toldBy(array $calls, string $before = ''): array
    {
        $codes = [];
        foreach ([app_path('Http/Controllers/Web/ConnectFilesController.php'), ...new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Support/Connect/Files'), RecursiveDirectoryIterator::SKIP_DOTS))] as $file) {
            $tokens = array_values(array_filter(token_get_all((string) file_get_contents((string) $file)), static fn (mixed $one): bool => ! is_array($one) || ! in_array($one[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
            foreach ($tokens as $at => $token) {
                if (! is_array($token) || $token[0] !== T_STRING || ! in_array($token[1], $calls, true) || ($tokens[$at + 1] ?? null) !== '(') continue;
                for ($depth = 0, $i = $at + 1; isset($tokens[$i]); $i++) {
                    $depth += match ($tokens[$i]) {
                        '(' => 1, ')' => -1, default => 0,
                    };
                    if ($depth === 0) break;
                    // `$one['why']` موضعٌ لا رمز
                    $code = is_array($tokens[$i]) && $tokens[$i][0] === T_CONSTANT_ENCAPSED_STRING && ($tokens[$i - 1] !== '[' || $tokens[$i + 1] !== ']') ? trim($tokens[$i][1], '\'"') : '';
                    if (preg_match("/^{$before}([a-z][a-z_]+)$/D", $code, $said) === 1) $codes[] = $said[1];
                }
            }
        }

        return array_values(array_unique($codes));
    }
}
