<?php

namespace App\Support\Ai\Ask;

use App\Support\Platform\Counted;
use App\Support\Sources\MirrorFreshness;
use Carbon\CarbonImmutable;

/**
 * **عمرُ الرقم** (C-030): حتى متى اكتملت بياناتُه. يُكتب بجانبه، وما تأخّر مصدرُه يُقال في الجواب نفسِه ولو لم يقله النموذج.
 *
 * `as_of` بساعته آخرُ ما وصل من مصدر، فيُحكم بتأخّره. ويومٌ بلا ساعةٍ نهايةُ ما قُرئ: يُعرض ولا يُحكم به.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Tools/Definitions/SyncStatusTool.php
 */
final class FigureAge
{
    /** حيٌّ من سجلّات Hub · معروفٌ إلى متى · متأخرٌ مصدرُه · لا يُعرف */
    public const AGES = ['now', 'known', 'late', 'unknown'];

    /**
     * @param  array<string, mixed>  $m  رقمٌ من `MeasuredValue::toArray`
     * @param  ?\DateTimeInterface  $asked  وقتُ السؤال في جوابٍ محفوظ؛ و`null` = الآن
     * @return array{age: string, as_of_text: string}
     */
    public static function of(array $m, ?\DateTimeInterface $asked = null): array
    {
        $as = trim((string) ($m['as_of'] ?? ''));
        if ($as === 'الآن') return ['age' => 'now', 'as_of_text' => 'قراءةُ ' . ($asked === null ? 'الآن' : self::clock($asked)) . ' من سجلّات Hub'];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $as) === 1) return ['age' => 'known', 'as_of_text' => "البياناتُ حتى {$as}"];
        if (($through = self::through($as)) === null) return ['age' => 'unknown', 'as_of_text' => 'لا يُعرف حتى متى اكتملت البيانات'];
        $late = self::late($through, $m['period']['to'] ?? null, $asked);

        return ['age' => $late ? 'late' : 'known', 'as_of_text' => ($late ? 'البياناتُ متأخرة: حتى ' : 'البياناتُ حتى ') . self::clock($through)];
    }

    /**
     * الجملةُ التي تلحق بالجواب حين يكون فيما قُرئ له رقمٌ متأخرٌ أو مجهولُ العمر. نصُّها ثابتٌ من الخادم.
     *
     * @param  list<array<string, mixed>>  $sources  من `AskContext::sources`
     */
    public static function note(array $sources): ?string
    {
        $all = array_filter(array_merge(...array_map(fn (array $s) => array_values((array) ($s['measured'] ?? [])), $sources)), 'is_array');
        $ages = array_map(fn (array $m) => self::of($m)['age'], $all);
        $bad = array_keys(array_filter($ages, fn (string $a) => $a === 'late' || $a === 'unknown'));
        if ($bad === []) return null;

        $which = count($bad) === count($all) ? 'هذه الأرقام' : 'بعضِ هذه الأرقام';
        $late = array_filter(array_map(fn (int $i) => $ages[$i] === 'late' ? self::through((string) $all[$i]['as_of']) : null, $bad));
        if ($late === []) return "(لا يُعرف حتى متى اكتملت بياناتُ {$which}.)";
        $oldest = min($late);
        $hours = (int) $oldest->diffInHours(CarbonImmutable::now());
        $ago = $hours < 48 ? Counted::of($hours, 'hour') : Counted::of(intdiv($hours, 24), 'day');

        return "(مصدرُ {$which} متأخر: آخرُ ما وصل منه " . self::clock($oldest) . '، قبل السؤال ب' . (ctype_digit($ago[0]) ? 'ـ' : '') . "{$ago}. وما حدث بعده ليس فيها.)";
    }

    /** فترةٌ انتهت قبل آخر ما وصل مكتملةٌ مهما تأخّر المصدر. وما قُصّ عند آخر يومٍ كاملٍ يبلغ حافّتَه */
    private static function late(CarbonImmutable $through, mixed $to, ?\DateTimeInterface $asked): bool
    {
        $at = $asked === null ? CarbonImmutable::now() : CarbonImmutable::instance($asked);

        return $through->lt($at->subHours(MirrorFreshness::STALE_HOURS)) && (! is_string($to) || $to >= $through->subDay()->toDateString());
    }

    private static function through(string $as): ?CarbonImmutable
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $as) === 1 ? CarbonImmutable::parse($as)->setTimezone((string) config('app.timezone')) : null;
    }

    private static function clock(\DateTimeInterface $t): string
    {
        return CarbonImmutable::instance($t)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i');
    }
}
