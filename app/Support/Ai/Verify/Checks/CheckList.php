<?php

namespace App\Support\Ai\Verify\Checks;

/**
 * **فحوصُ ما كتبه نموذجٌ قبل أن يراه إنسان** (C-062): لا ادعاءَ فعلٍ، وما ينقص يُقال، ولكلِّ رقمٍ مصدر، ولكلِّ مبلغٍ عملة.
 * مسودةُ الموظف الرقميّ تُعاد إليه مرّةً بما نقصها ثم يُكتب ما بقي بجنبها. والملخّصُ المجدول لا يُدفع له نداءٌ ثانٍ، فيُكتب تحته ما نقص
 * وما كُتب بلا عملته وحدَهما.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Quality/{CheckList,Inspection}.php
 */
final class CheckList
{
    /** الأهمُّ أوّلاً: ما يُقصّ من آخر السطر أهونُه @var list<class-string<Check>> */
    private const ALL = [ClaimsNoAct::class, SaysWhatIsMissing::class, HasItsSources::class, MoneyIsNamed::class];

    /**
     * ولا يُسأل ملخّصٌ عن سند فعل: يعيد كلامَ الناس بكلماتٍ أخرى. وعن أرقامه يسأله `FiguresFromTheData`، لا `HasItsSources`
     * الذي نبّه خطأً على ستّةٍ من ثلاثين ملخّصاً سليماً يجمع أصحابُها ويقسمون.
     */
    private const OF_SUMMARY = [SaysWhatIsMissing::class, MoneyIsNamed::class];

    /**
     * @param  list<class-string<Check>>  $checks
     * @return list<array{check: string, tell: ?string, note: string}>
     */
    public static function of(Made $made, array $checks = self::ALL): array
    {
        if (preg_match('/\p{L}/u', $made->text) !== 1) return [];
        $out = [];
        foreach ($checks as $check) {
            $found = (new $check)->look($made);
            if ($found !== null) $out[] = ['check' => class_basename($check)] + $found;
        }

        return $out;
    }

    /**
     * ما يُكتب تحت ملخّصٍ بُني من بياناتٍ أُعطيت للنموذج. وهو من الخادم فلا يُقبل من النموذج مثلُه.
     *
     * @param  array<array-key, mixed>  $payload  ما أُرسل إليه كما أُرسل
     * @param  list<string>  $gaps
     * @param  list<string>  $told  ملاحظاتُ الملخّص الذي بُني عليه هذا
     * @param  list<string>  $proposed  أسطرٌ منه تقترح ولا تروي
     * @return list<string>
     */
    public static function notes(string $text, array $payload, array $gaps = [], array $told = [], array $proposed = []): array
    {
        $figures = FiguresFromTheData::note($text, $payload, $told, $proposed);

        return [...($figures === null ? [] : [$figures]), ...array_column(self::of(Made::from($text, $payload, $gaps), self::OF_SUMMARY), 'note')];
    }

    /** بنودٌ يُذكر أوّلُها ويُعدّ باقيها @param list<string> $items */
    public static function some(array $items, int $most = 6): string
    {
        return implode('، ', array_slice($items, 0, $most)) . (count($items) > $most ? ' و' . (count($items) - $most) . ' غيرها' : '');
    }
}
