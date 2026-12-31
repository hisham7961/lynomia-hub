<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\Digits;
use Illuminate\Http\Request;

/** ما تشترك فيه صفحاتُ السوق والحضور والقيمة: بابُ القسم، والشركةُ المختارة، وقراءةُ النموذج بكلماتٍ عربية */
abstract class StrategySectionController extends Controller
{
    protected const SECTION = SectionAccess::MARKET;

    /** @var array<string, string> أسماءُ الحقول في رسائل الخطأ */
    protected const NAMES = [];

    /** أرقامٌ يكتبها الناس بالعربية أو بفواصل: تُقرأ قبل الفحص */
    private const NUMBERS = ['amount', 'our_qty', 'their_qty', 'number', 'number_to', 'year', 'expected', 'cost'];

    private const WORDS = ['number.regex' => 'اكتب «:attribute» بلا فواصل آلاف ولا رموز، مثل 2500 أو -3.5', '*.regex' => 'اكتب «:attribute» رقماً موجباً بلا فواصل آلاف، مثل 2500.000', '*.required' => 'اكتب «:attribute».', '*.required_with' => 'اكتب «:attribute».', '*.url' => 'اكتب «:attribute» كاملاً، يبدأ بـ https.',
        '*.before_or_equal' => 'اختر لـ«:attribute» اليومَ أو يوماً قبله.', '*.after_or_equal' => 'اختر نهايةً بعد البداية.', '*.after' => 'اختر لـ«:attribute» يوماً قادماً.', '*.in' => 'اختر «:attribute» من القائمة.', '*.max' => 'اختصر «:attribute».'];

    protected function reader(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        $no = SectionAccess::denied(static::SECTION, $u);
        abort_if($no !== null, 403, (string) $no);

        return $u;
    }

    /** الشركاتُ التي يقرأ فيها القسم، والمختارةُ منها @return array{0: array<string, string>, 1: ?string} */
    protected function companies(Request $r, User $u): array
    {
        $all = SectionAccess::companies(static::SECTION, $u);
        $asked = hub_str($r->input('company'));
        abort_if($asked !== '' && ! isset($all[$asked]), 404);

        return [$all, $asked !== '' ? $asked : (array_key_first($all) === null ? null : (string) array_key_first($all))];
    }

    /** @param array<string, mixed> $rules @param array<string, string> $words رسائلُ أدقُّ من العامّة لحقلٍ بعينه @return array<string, mixed> */
    protected function read(Request $r, array $rules, array $words = []): array
    {
        return static::typed($r, $rules, $words);
    }

    /** ما كُتب، بقواعده وكلماته: يقرؤه الويبُ هنا، والجوالُ من باب القسم نفسِه @param array<string, mixed> $rules @param array<string, string> $words @return array<string, mixed> */
    public static function typed(Request $r, array $rules, array $words = []): array
    {
        foreach (self::NUMBERS as $f) if (is_string($v = $r->input($f))) $r->merge([$f => str_replace(['٫', '٬', ' ', '−'], ['.', '', '', '-'], Digits::latin($v))]);

        return $r->validate($rules, $words + self::WORDS, static::NAMES);
    }
}
