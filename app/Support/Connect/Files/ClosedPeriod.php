<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\User;
use App\Support\Fabric\Intake\Reads;
use App\Support\Fabric\Reconcile\Matched;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Finance\JournalPosting;
use App\Support\Platform\SchemaCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **استرجاعُ ملفٍّ أسطرُه في فترةٍ أُقفلت**: لا يُمنع، فالملفُّ نسخةٌ ممّا قاله البنكُ وليس قيداً. يُقال قبل أن يُفعل ويُكتب في السجلّ. وإن
 * كانت مطابقةٌ قد قامت على شيءٍ منها قيل ذلك في صفحة الإقفال، لمن وقّع عليها. والإقفالُ نفسُه لا يقرأ غيرَ القيود والمستندات.
 */
final class ClosedPeriod
{
    private const MOST_SHOWN = 20;

    /** آخرُ يومٍ أُقفل من دفاتر شركته */
    public static function through(ConnectImport $import): ?string
    {
        return JournalPosting::closedThrough((string) $import->company_id);
    }

    /**
     * ما عُدّ ممّا ذهب منه في فترةٍ مقفلة، ومعه هذه الصفحة.
     *
     * @param  array{through: string, rows: int, matched: int, first: ?string, last: ?string, at: string}|null  $was
     * @param  list<array{source: string, key: string, day: string, ...}>  $page
     * @return array{through: string, rows: int, matched: int, first: ?string, last: ?string, at: string}|null
     */
    public static function counted(?array $was, ConnectImport $import, string $dataset, array $page): ?array
    {
        // أرصدةُ الكشف ليست من حركاته
        $through = $page === [] || $dataset !== $import->dataset ? null : self::through($import);
        $its = $through === null ? [] : array_values(array_filter($page, static fn (array $one): bool => $one['day'] !== '' && $one['day'] <= $through));
        if ($its === [] || $through === null) return $was;

        $matched = array_column(Matched::among((string) $import->company_id, $dataset, $its), 'day');
        $days = array_filter([$was['first'] ?? null, $was['last'] ?? null, ...$matched]);

        return [
            'through' => $through, 'rows' => ($was['rows'] ?? 0) + count($its), 'matched' => ($was['matched'] ?? 0) + count($matched),
            'first' => $days === [] ? null : min($days), 'last' => $days === [] ? null : max($days), 'at' => CarbonImmutable::now('UTC')->format(Reads::MOMENT),
        ];
    }

    /**
     * ما استُرجع بعد الإقفال وقد طوبق شيءٌ منه، حتى تُقفل أيّامُه من جديد. واسمُ الملفّ لمن يقرأ ما هو عنه وحدَه.
     *
     * @return array{all: list<array{id: ?int, name: ?string, matched: int, first: string, last: string, at: CarbonImmutable}>, more: int}
     */
    public static function changed(User $reader, string $company): array
    {
        [$all, $more, $signed] = [[], 0, self::signed($company)];
        foreach (ConnectImport::where('company_id', $company)->whereNotNull('found->closed->first')->lazyByIdDesc(200) as $import) {
            $its = $import->found['closed'];
            $at = CarbonImmutable::parse($its['at'], 'UTC');
            // أوّلُ أيّامه وآخرُها: وما بينهما أُقفل مع أحدهما
            if (self::isSignedAnew($signed, $its['first'], $at) && self::isSignedAnew($signed, $its['last'], $at)) continue;
            if (count($all) === self::MOST_SHOWN) {
                $more++;

                continue;
            }
            $isTheirs = WhoSees::whatItIsAbout($reader, $import);
            $all[] = ['id' => $isTheirs ? (int) $import->id : null, 'name' => $isTheirs ? (string) $import->file_name : null, 'matched' => $its['matched'], 'first' => $its['first'], 'last' => $its['last'], 'at' => $at];
        }

        return ['all' => $all, 'more' => $more];
    }

    /** @return list<array{through: string, from: CarbonImmutable, until: ?CarbonImmutable}> كلُّ إقفالٍ اعتُمد، ومتى أُعيد فتحُه إن أُعيد */
    private static function signed(string $company): array
    {
        if (! SchemaCache::hasTable(PeriodLock::TABLE)) return [];
        $moment = static fn (mixed $at): CarbonImmutable => CarbonImmutable::parse((string) $at, config('app.timezone'));

        return array_values(DB::table(PeriodLock::TABLE)->where('company_id', $company)->whereIn('state', [PeriodLock::CLOSED, 'reopened'])->whereNotNull('decided_at')->orderBy('decided_at')->orderBy('id')->get(['through', 'decided_at', 'reopened_at'])
            ->map(static fn (object $one): array => ['through' => substr((string) $one->through, 0, 10), 'from' => $moment($one->decided_at), 'until' => $one->reopened_at === null ? null : $moment($one->reopened_at)])->all());
    }

    /**
     * أأُقفل هذا اليومُ من جديدٍ بعد تلك اللحظة؟ إعادةُ الفتح ليست إقفالاً، وإقفالُ شهرٍ بعده وهو مقفلٌ ليس توقيعاً ثانياً عليه.
     *
     * @param  list<array{through: string, from: CarbonImmutable, until: ?CarbonImmutable}>  $signed
     */
    private static function isSignedAnew(array $signed, string $day, CarbonImmutable $since): bool
    {
        foreach ($signed as $at => $one) {
            if ($one['through'] < $day || ! $one['from']->greaterThan($since)) continue;
            $stood = array_filter(array_slice($signed, 0, $at), static fn (array $was): bool => $was['through'] >= $day && ($was['until'] === null || $was['until']->greaterThan($one['from'])));
            if ($stood === []) return true;
        }

        return false;
    }
}
