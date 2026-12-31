<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Contracts\TellsWhatWasBrought;
use App\Support\Connect\Files\Bank\OneAfterAnother;
use App\Support\Connect\Runs\Covers;
use App\Support\Fabric\Contracts\Covered;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * **إلى أين تبلغ ملفّاتُ مصدر، كما تقول الملفّاتُ نفسُها.**
 *
 * كشفُ البنك يسمّي أيّامَه ويسرد كلَّ ما فيها، فتُقال كاملةً متى قُرئ كلُّ سطرٍ منه ولم يخالفه رصيدُه. وما بين كشفين فراغٌ يُسمّى.
 * والجدولُ (CSV أو Excel أو JSON) لا يقول لأيِّ أيّامٍ هو، فلا يُعرف مداه مهما كثرت صفوفُه. وكذلك الأرصدة: يقول الكشفُ رصيدَ
 * يومه الأخير لا رصيدَ كلِّ يوم.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Coverage.php (`brought`)، وكان يعدّ ما بين أوّل صفٍّ وآخره كاملاً.
 */
final class Reach implements TellsWhatWasBrought
{
    private const BY_HAND = 'brought_by_hand';

    public function of(string $company, array $sources, string $dataset): array
    {
        if (! FileSources::areReady()) return array_combine($sources, array_map(static fn (string $one): Covered => new Covered($one, $dataset, Covered::UNTOLD), $sources));

        $zones = ConnectSource::query()->where('company_id', $company)->whereKey($sources)->pluck('zone', 'id');
        $files = ConnectImport::where('company_id', $company)->whereIn('connect_source_id', $zones->keys())->whereIn('state', ConnectImport::HOLDS)
            ->where(static function ($its) use ($dataset): void {
                $its->where('dataset', $dataset);
                // تأتي الأرصدةُ مع كشف الحركات
                if ($dataset === 'balances') $its->orWhereIn('format', Format::STATEMENTS);
            })->orderBy('id')->get(['id', 'connect_source_id', 'dataset', 'format', 'state', 'found', 'rows_refused', 'looked_at', 'taken_at'])->groupBy('connect_source_id');

        $told = [];
        foreach ($files as $source => $its) $told[(string) $source] = self::told((string) $source, $dataset, $its, ($zones[$source] ?? null) ?: 'UTC');

        return $told;
    }

    /** @param  Collection<int, ConnectImport>  $files */
    private static function told(string $source, string $dataset, Collection $files, string $zone): Covered
    {
        $all = [];
        foreach ($files as $file) {
            foreach ($dataset === $file->dataset ? $file->found['sections'] ?? [] : [] as $section) {
                if ($section['days'][1] !== null) $section['days'][1] = min($section['days'][1], self::lastDay($file, $section, $zone));
                $all[] = [...$section, 'is_read' => self::isReadToItsEnd($file, $section)];
            }
        }

        $last = $files->max('taken_at');
        $asked = $last === null ? null : CarbonImmutable::instance($last);
        $taken = $files->where('state', ConnectImport::TAKEN)->max('taken_at');
        $wholeAt = $taken === null ? null : CarbonImmutable::instance($taken);
        $told = OneAfterAnother::days($all);
        if ($told === []) return new Covered($source, $dataset, Covered::UNTOLD, askedAt: $asked, wholeAt: $wholeAt, why: self::BY_HAND);

        $whole = $broken = Covers::read([]);
        foreach ($told as $one) {
            $its = [CarbonImmutable::parse($one['from'], $zone)->startOfDay(), CarbonImmutable::parse($one['to'], $zone)->endOfDay()];
            if ($one['is_read']) $whole = $whole->with(...$its);
            else $broken = $broken->with(...$its);
        }
        [$to, $holes] = [$whole->ends(), $whole->holes()];

        return new Covered(
            $source, $dataset,
            match (true) {
                $to === null => Covered::NEVER,
                $holes !== [] => Covered::HOLES,
                // كشفٌ أحدثُ لم يُقرأ كلُّه: ما بعد `to` ليس هنا كاملاً
                $broken->ends()?->greaterThan($to) === true => Covered::PARTIAL,
                default => Covered::WHOLE,
            },
            $whole->begins(), $to, $holes, $asked, $wholeAt, $to, $to === null ? null : max(0, CarbonImmutable::now()->getTimestamp() - $to->getTimestamp()), why: self::BY_HAND,
        );
    }

    /**
     * أدخل كلُّ سطرٍ منه، وبلغت حركاتُه رصيدَه الأخير حيث قال رصيديه.
     *
     * @param  array<string, mixed>  $section
     */
    private static function isReadToItsEnd(ConnectImport $file, array $section): bool
    {
        return $file->state === ConnectImport::TAKEN && $file->rows_refused === 0 && ($section['refused'] ?? 0) === 0 && ($section['fits'] ?? null) !== false;
    }

    /**
     * آخرُ يومٍ يعرفه كلَّه: لا يقول ملفٌّ ما لم يقع حين صُنع. وما يُنزَّل في أثناء يومه (OFX) لا يعرف بقيّتَه، أمّا كشفُ آخر اليوم
     * (CAMT وMT940) فيقول رصيدَ ختامه.
     *
     * @param  array<string, mixed>  $section
     */
    private static function lastDay(ConnectImport $file, array $section, string $zone): string
    {
        $made = (isset($section['made_at']) ? CarbonImmutable::parse($section['made_at'], $zone) : CarbonImmutable::instance($file->looked_at))->setTimezone($zone);

        return ($file->format === Format::OFX ? $made->subDay() : $made)->toDateString();
    }
}
