<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\User;
use App\Support\Fabric\Reconcile\Matched;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Finance\JournalPosting;
use App\Support\Fabric\Intake\Reads;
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
        $through = $page === [] ? null : self::through($import);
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
     * ما استُرجع بعد الإقفال وقد طوبق شيءٌ منه. واسمُ الملفّ لمن يقرأ ما هو عنه وحدَه.
     *
     * @return list<array{id: ?int, name: ?string, matched: int, first: string, last: string, at: CarbonImmutable}>
     */
    public static function changed(User $reader, string $company): array
    {
        $through = JournalPosting::closedThrough($company);
        if ($through === null) return [];

        $closed = DB::table(PeriodLock::TABLE)->where('company_id', $company)->where('state', PeriodLock::CLOSED)->orderBy('decided_at')->orderBy('id')->get(['through', 'decided_at']);
        $all = [];
        foreach (ConnectImport::where('company_id', $company)->whereNotNull('found->closed->first')->orderByDesc('id')->lazyByIdDesc(200) as $import) {
            $its = $import->found['closed'];
            // أُقفل يومُه بعد ذلك: من وقّع رآه كما صار
            $signed = $closed->first(static fn (object $one): bool => substr((string) $one->through, 0, 10) >= $its['first']);
            $at = CarbonImmutable::parse($its['at'], 'UTC');
            if ($its['first'] > $through || ($signed !== null && $at->lessThan(CarbonImmutable::parse((string) $signed->decided_at, config('app.timezone'))))) continue;

            $isTheirs = WhoSees::whatItIsAbout($reader, $import);
            $all[] = ['id' => $isTheirs ? (int) $import->id : null, 'name' => $isTheirs ? (string) $import->file_name : null, 'matched' => $its['matched'], 'first' => $its['first'], 'last' => $its['last'], 'at' => $at];
            if (count($all) === self::MOST_SHOWN) break;
        }

        return $all;
    }
}
