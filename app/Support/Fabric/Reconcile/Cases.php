<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\CanonicalJson;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Identity\Hands;
use App\Support\Fabric\Identity\Turn;
use App\Support\Fabric\Intake\Tables;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * **الحالةُ واحدةٌ كلّما نُظر**: تتحرّك بما يُعرف، وتُغلق من تلقاء نفسها حين يتّفق الطرفان وتقول ذلك، وتُفتح من جديدٍ حيث
 * يستجدّ ما يخالف. وما قبله شخصٌ يبقى مقبولاً ما بقيت مبالغُه كما قبلها. وكلُّ حركةٍ خطوةٌ لا تُمحى، ولا تُصحَّح بها حقيقة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/Cases.php
 */
final class Cases
{
    private const AT_ONCE = 500;

    public function __construct(private readonly Tables $tables, private readonly Judgement $judge) {}

    /** من يقرّر في حالةٍ ومن يطابق لا يعملان معاً: الثاني ينتظر ثم يقرأ */
    public static function turn(string $kind): string
    {
        return "cases.{$kind}";
    }

    public function look(string $company, Compares $what, Span $days): Looked
    {
        return Turn::take($this->tables, $company, self::turn($what->kind()), function () use ($company, $what, $days): Looked {
            $done = new Looked;
            $found = [];
            foreach ($what->found($company, $days) as $one) $found[$one->ref()] = $one;
            $was = $this->standing($company, $what->kind(), $found);
            $new = $steps = [];
            foreach ($found as $ref => $one) {
                $case = $was[$ref] ?? null;
                // من لم يعد يُعرف له وقتٌ معتادٌ يبقى على اليوم الذي قيل له
                $due = $one->dueOn ?? ($one->waits && $case !== null && $case->closed_at === null && $case->due_on !== null ? substr($case->due_on, 0, 10) : null);
                $said = $this->judge->of($company, $one, $what->waitsFor(), $due);
                $row = self::row($one, $said, $due);
                if ($case === null) {
                    if ($said['state'] !== null) $new[$ref] = ['company_id' => $company, 'kind' => $what->kind(), 'about' => $one->about, 'connect_source_id' => $one->source, 'about_key' => $one->key, 'currency' => $one->currency, 'state' => $said['state']] + $row;
                } elseif (($step = $this->follow($case, $said['state'], $row)) !== null) {
                    $steps[] = $step;
                }
            }
            array_push($steps, ...$this->open($company, $what->kind(), $new), ...$this->closeWhatIsNoMore($company, $what, $days, $found, $done));
            foreach (array_chunk($steps, self::AT_ONCE) as $some) DB::table('reconciliation_steps')->insert(array_map(static fn (array $one): array => $one + ['company_id' => $company, 'made_by' => null, 'why' => null, 'made_at' => Hands::moment()], $some));
            foreach ($steps as $one) $done->count($one['what']);

            return $done;
        });
    }

    /**
     * أيُّها كانت له حالةٌ وحدَه، قائمةً أو مغلقة؟ والقيمةُ: ألم تُغلق؟
     *
     * @param  list<array{0: string, 1: string}>  $things  مصدرٌ ومفتاح
     * @return array<string, bool> `المصدر|المفتاح`
     */
    public static function had(string $company, string $kind, string $about, array $things): array
    {
        $by = $had = [];
        foreach ($things as [$source, $key]) $by[$source][] = $key;
        foreach ($by as $source => $keys) foreach (array_chunk($keys, self::AT_ONCE) as $some) {
            $rows = DB::table('reconciliation_cases')->where('company_id', $company)->where('kind', $kind)->where('connect_source_id', $source)->where('about', $about)->whereIn('about_key', $some)->orderBy('id')->get(['about_key', 'state']);
            foreach ($rows as $row) $had["{$source}|{$row->about_key}"] = ($had["{$source}|{$row->about_key}"] ?? false) || in_array($row->state, ReconciliationCase::LIVE, true);
        }

        return $had;
    }

    /** حالاتُ الأيّام التي لم تُغلق @return array<string, true> `المصدر|اليوم|العملة` */
    public static function ofDays(string $company, string $kind, Span $days): array
    {
        $its = [];
        $rows = DB::table('reconciliation_cases')->where('company_id', $company)->where('kind', $kind)->whereIn('state', ReconciliationCase::LIVE)->where('on_day', '>=', $days->from->toDateString())->where('on_day', '<=', $days->to->toDateString())
            ->where('about_key', 'like', ReconciliationCase::OF_A_DAY . '%')->orderBy('id')->get(['connect_source_id', 'about_key', 'currency']);
        foreach ($rows as $row) $its["{$row->connect_source_id}|" . substr((string) $row->about_key, strlen(ReconciliationCase::OF_A_DAY)) . "|{$row->currency}"] = true;

        return $its;
    }

    /** بصمةُ ما يُحكم عليه: ما دامت هي هي لم يتحرّك شيء */
    public static function mark(?string $expected, ?string $observed, ?string $state, string $reason): string
    {
        return md5(($expected ?? '-') . '|' . ($observed ?? '-') . '|' . ($state ?? 'agreed') . "|{$reason}");
    }

    /**
     * أين تصير حالةٌ ممّا كانت. تُحدَّث في مكانها، والناتجُ خطوتُها إن تحرّكت.
     *
     * @param  array<string, mixed>  $row
     * @return ?array<string, mixed>
     */
    private function follow(ReconciliationCase $case, ?string $state, array $row): ?array
    {
        $isSame = self::plain($case->expected) === $row['expected'] && self::plain($case->observed) === $row['observed'];
        $isClosed = in_array($case->state, [ReconciliationCase::SETTLED, ReconciliationCase::ACCEPTED], true);
        if ($case->mark === $row['mark'] || ($case->state === ReconciliationCase::ACCEPTED && $isSame && $state !== null)) {
            // موعدٌ آخرُ أو عددٌ آخر: لا شيءَ يعيد أحدٌ قراءتَه
            if (! $isClosed && [substr((string) $case->on_day, 0, 10), $case->due_on === null ? null : substr($case->due_on, 0, 10), $case->counted, CanonicalJson::encode($case->evidence), CanonicalJson::encode($case->parts)]
                !== [$row['on_day'], $row['due_on'], $row['counted'], CanonicalJson::encode((array) json_decode($row['evidence'], true)), CanonicalJson::encode((array) json_decode($row['parts'], true))]) {
                DB::table('reconciliation_cases')->where('company_id', $case->company_id)->where('id', $case->id)->update(array_intersect_key($row, ['on_day' => 1, 'due_on' => 1, 'counted' => 1, 'evidence' => 1, 'parts' => 1]));
            }

            return null;
        }
        [$goes, $what] = match (true) {
            $state === null => [ReconciliationCase::SETTLED, $case->state === ReconciliationCase::SETTLED ? null : 'settled'],
            $state === ReconciliationCase::EXPLAINED => [ReconciliationCase::EXPLAINED, $case->state === ReconciliationCase::EXPLAINED ? 'moved' : 'explained'],
            $isClosed => [ReconciliationCase::REOPENED, 'reopened'],
            $case->state === ReconciliationCase::EXPLAINED => [ReconciliationCase::OPEN, 'opened'],
            default => [$case->state, 'moved'],
        };
        $now = Hands::moment();
        DB::table('reconciliation_cases')->where('company_id', $case->company_id)->where('id', $case->id)->update($row + ['state' => $goes, 'lock_version' => $case->lock_version + 1, 'moved_at' => $now,
            'closed_at' => $goes === ReconciliationCase::SETTLED ? ($case->closed_at ?? $now) : null, 'accepted_by' => null, 'why' => null]);

        return $what === null ? null : ['reconciliation_case_id' => $case->id, 'what' => $what, 'state' => $goes, 'reason' => $row['reason'], 'expected' => $row['expected'], 'observed' => $row['observed']];
    }

    /**
     * @param  array<string, array<string, mixed>>  $new
     * @return list<array<string, mixed>> خطواتُها
     */
    private function open(string $company, string $kind, array $new): array
    {
        if ($new === []) return [];
        $its = static fn () => DB::table('reconciliation_cases')->where('company_id', $company)->where('kind', $kind);
        // الدورُ مأخوذٌ: كلُّ ما بعد هذا الرقم كُتب هنا
        $last = (int) $its()->max('id');
        $now = Hands::moment();
        foreach (array_chunk(array_values($new), 200) as $some) DB::table('reconciliation_cases')->insert(array_map(static fn (array $one): array => $one + ['opened_at' => $now, 'moved_at' => $now], $some));

        return $its()->where('id', '>', $last)->orderBy('id')->get(['id', 'state', 'reason', 'expected', 'observed'])->map(static fn (\stdClass $one): array => ['reconciliation_case_id' => (int) $one->id,
            'what' => $one->state === ReconciliationCase::EXPLAINED ? 'explained' : 'opened', 'state' => $one->state, 'reason' => $one->reason, 'expected' => $one->expected, 'observed' => $one->observed])->all();
    }

    /**
     * ما لم يُغلق ولم يعد له ما يُقارَن.
     *
     * @param  array<string, Found>  $found
     * @return list<array<string, mixed>>
     */
    private function closeWhatIsNoMore(string $company, Compares $what, Span $days, array $found, Looked $done): array
    {
        $rows = ReconciliationCase::query()->where('company_id', $company)->where('kind', $what->kind())->where('on_day', '>=', $days->from->toDateString())->where('on_day', '<=', $days->to->toDateString())
            ->tap(static fn ($q) => $q->whereIn('state', ReconciliationCase::LIVE)->orderBy('id')->lockForUpdate())->get();
        $rows = $rows->filter(static fn (ReconciliationCase $one): bool => ! isset($found[self::ref($one)]))->keyBy('id');
        if ($rows->isEmpty()) return [];
        $steps = [];
        $now = Hands::moment();
        foreach ($what->over($company, $days, $rows->values()->all()) as $id => $why) {
            $case = $rows->get($id);
            if ($case === null) continue;
            if (! in_array($why, ['agreed', 'gone'], true)) {
                // انتقل إلى يومٍ آخر: تتبعه، ويُحكم عليها هناك
                DB::table('reconciliation_cases')->where('company_id', $company)->where('id', $id)->update(['on_day' => $why]);
                $done->days[] = $why;

                continue;
            }
            DB::table('reconciliation_cases')->where('company_id', $company)->where('id', $id)->update(['state' => ReconciliationCase::SETTLED, 'reason' => $why, 'expected' => null, 'observed' => null, 'difference' => '0', 'parts' => '[]', 'evidence' => '{}', 'due_on' => null,
                'mark' => self::mark(null, null, null, $why), 'lock_version' => $case->lock_version + 1, 'moved_at' => $now, 'closed_at' => $now]);
            $steps[] = ['reconciliation_case_id' => $id, 'what' => 'settled', 'state' => ReconciliationCase::SETTLED, 'reason' => $why, 'expected' => null, 'observed' => null];
        }

        return $steps;
    }

    /**
     * ما لِما وُجد من حالات، مقفلةً.
     *
     * @param  array<string, Found>  $found
     * @return array<string, ReconciliationCase>
     */
    private function standing(string $company, string $kind, array $found): array
    {
        $by = $its = [];
        foreach ($found as $one) $by["{$one->source}|{$one->about}"][] = $one->key;
        foreach ($by as $of => $keys) {
            [$source, $about] = explode('|', $of);
            foreach (array_chunk(array_values(array_unique($keys)), self::AT_ONCE) as $some) {
                $rows = ReconciliationCase::query()->where('company_id', $company)->where('kind', $kind)->where('connect_source_id', $source)->where('about', $about)->tap(static fn ($q) => $q->whereIn('about_key', $some)->orderBy('id')->lockForUpdate())->get();
                foreach ($rows as $row) $its[self::ref($row)] = $row;
            }
        }

        return $its;
    }

    /**
     * @param  array{state: ?string, reason: string, difference: string, limits: list<string>}  $said
     * @return array<string, mixed>
     */
    private static function row(Found $one, array $said, ?string $due): array
    {
        [$expected, $observed] = [self::plain($one->expected), self::plain($one->observed)];
        $parts = $said['state'] === null ? [] : array_map(static fn (array $part): array => ['code' => $part['code'], 'amount' => self::plain($part['amount'])], $one->parts);

        return ['expected' => $expected, 'observed' => $observed, 'difference' => $said['difference'], 'reason' => $said['reason'], 'parts' => Tables::json($parts),
            'evidence' => Tables::json((object) ($one->evidence + ($said['limits'] === [] ? [] : ['limits' => $said['limits']]))), 'counted' => $one->counted, 'on_day' => $one->day, 'due_on' => $due, 'mark' => self::mark($expected, $observed, $said['state'], $said['reason'])];
    }

    /** المبلغُ كما يُكتب، من العمود أو من الحساب */
    private static function plain(BigDecimal|string|null $amount): ?string
    {
        return $amount === null ? null : (string) BigDecimal::of($amount)->toScale(6, RoundingMode::HALF_UP);
    }

    private static function ref(ReconciliationCase $one): string
    {
        return "{$one->connect_source_id}|{$one->about}|{$one->about_key}|{$one->currency}";
    }
}
