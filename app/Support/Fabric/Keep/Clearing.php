<?php

namespace App\Support\Fabric\Keep;

use App\Models\Fabric\FabricKeepRule;
use App\Support\Fabric\Contracts\HoldsFacts;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Intake\Conflicts;
use App\Support\Fabric\Intake\Reads;
use App\Support\Fabric\Intake\Tables;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * **يزيل ما انتهت مدّةُ حفظه.** بلا مدّةٍ اختارها المالكُ لا يذهب شيء. وتسري والقدرةُ مطفأة: ما دخل قبلها ما زال محفوظاً.
 *
 * ما وقع في يومٍ يذهب بكلِّ حالاته. وما يقوم كعرضٍ لا يذهب إلا بعد أن يذهب من مصدره، وتذهب قبلها حالاتُه التي لا يُسأل
 * عنها. وما يدوم كاشتراكٍ أو نزاعٍ يبقى ما دام، وعمرُه من نهايته. وما تقوم عليه حالةٌ مفتوحةٌ يبقى مهما قالت المدّة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Keep/Retention.php
 */
final class Clearing
{
    public const AUDIT_ACTION = 'إزالة حقائق انتهت مدة حفظها';

    /** كلُّ شريحةٍ معاملةٌ وحدها: من انقطع أكمل من حيث وقف */
    private const SLICE = 500;

    /** @param iterable<HoldsFacts> $holders */
    public function __construct(private readonly Retention $retention, private readonly Tables $tables, private readonly iterable $holders = []) {}

    /** الشركاتُ التي اختير لها شيء @return list<string> */
    public static function due(): array
    {
        return ! FactScope::isReady() ? [] : FabricKeepRule::query()->whereNotNull('days')->distinct()->orderBy('company_id')->pluck('company_id')->map('strval')->all();
    }

    /**
     * @param  ?float  $until  لحظةٌ (`microtime`) يقف عندها ويُكمل في المرّة التالية
     * @return array<string, array{facts: int, records: int, held: int}> ما ذهب، بالنوع
     */
    public function clear(string $company, ?float $until = null): array
    {
        $done = [];
        foreach ($this->retention->limits($company) as $limit) {
            if ($limit->days === null || self::isLate($until)) continue;
            $went = $this->clearOne($company, Datasets::get($limit->dataset), $limit, $until);
            if ($went['facts'] + $went['records'] > 0) $done[$limit->dataset] = $went;
        }

        return $done;
    }

    /** @return array{facts: int, records: int, held: int} */
    private function clearOne(string $company, Dataset $set, Limit $limit, ?float $until): array
    {
        $before = CarbonImmutable::parse(BusinessDate::today())->subDays((int) $limit->days)->toDateString();
        // أوّلُ يومٍ يُحفظ، بلحظته
        $edge = CarbonImmutable::parse($before, BusinessDate::tz())->utc()->format(Reads::MOMENT);
        $past = fn (): Builder => $set->isStanding()
            ? DB::table($set->table())->where('company_id', $company)->whereNotNull('gone_at')->where('gone_at', '<', $edge)
            : DB::table($set->table())->where('company_id', $company)->where('on_day', '<', $before);
        $columns = ['id', 'connect_source_id as source', 'key', 'on_day', 'seen_at', 'gone_at', ...($set->goesOn === null ? [] : [$set->goesOn->field, ...$set->goesOn->ends])];

        // يُقال قبل أوّل شريحة: من انقطع أزال بعضَه. وما لم يذهب منه شيءٌ لا يدخل ما قبله ثانيةً كذلك (`Intake`)
        if (! $set->isStanding()) Cleared::note($company, $set->key, $before);
        $write = static function (array $went, array $heldBy = []) use ($company, $set, $limit, $before): void {
            if ($went['facts'] + $went['records'] > 0) hub_audit(self::AUDIT_ACTION, 'companies', $company, Words::dataset($set->key), ['after' => ['dataset' => $set->key, 'before' => $before, 'days' => $limit->days, 'whose' => $limit->whose, 'rule' => $limit->version, 'held_by' => $heldBy] + $went]);
        };
        [$went, $after] = [['facts' => 0, 'records' => 0, 'held' => 0], 0];
        do {
            $some = $past()->where('id', '>', $after)->orderBy('id')->limit(self::SLICE)->get(['id', 'connect_source_id as source'])->all();
            if ($some === []) break;
            $after = (int) $some[count($some) - 1]->id;
            $one = $this->inTurn($set, array_column($some, 'source'), function () use ($company, $set, $past, $columns, $some, $before, $write): array {
                // تُقرأ ثانيةً بعد الدور: ما قيل عنها للتوّ يُعدّ
                $facts = array_values(array_filter($past()->whereIn('id', array_column($some, 'id'))->orderBy('id')->get($columns)->all(), static fn (object $fact): bool => $set->isStanding() || self::isOver($set, $fact, $before)));
                [$held, $by] = $this->held($company, $set->key, $facts);
                $free = array_values(array_filter($facts, static fn (object $fact): bool => ! isset($held[(int) $fact->id])));

                $one = ['facts' => count($free), 'records' => $this->remove($company, $set, $free), 'held' => count($held)];
                // في معاملتها: ما ذهب مكتوبٌ ولو انقطع ما بعدها
                $write($one, $by);

                return $one;
            });
            foreach (['facts', 'records', 'held'] as $what) $went[$what] += $one[$what];
        } while (count($some) === self::SLICE && ! self::isLate($until));

        $went['records'] += $this->clearStates($company, $set, $edge, $until, static fn (int $records) => $write(['facts' => 0, 'records' => $records, 'held' => 0]));

        return $went;
    }

    /** أانتهى هذا قبل ذلك اليوم؟ وما وقع في يومٍ انتهى فيه. وبلا كلمةٍ عن متى، فمنذ قيل آخرَ مرّة */
    private static function isOver(Dataset $set, object $fact, string $before): bool
    {
        if ($set->goesOn === null) return true;
        $end = $set->goesOn->isOn((array) $fact) ? $fact->gone_at : ($set->goesOn->endOf((array) $fact) ?? $fact->seen_at);
        if ($end === null) return false;

        return (strlen((string) $end) === 10 ? (string) $end : CarbonImmutable::parse((string) $end, 'UTC')->setTimezone(BusinessDate::tz())->toDateString()) < $before;
    }

    /**
     * حالاتُ ما يقوم التي انقضت قبل أوّل يومٍ يُحفظ، وما لا يُذكر منه إلا أنه ذهب. والحالةُ التي كانت قائمةً في ذلك اليوم
     * تبقى: بلاها لا يقول أحدٌ ما كان السعرُ حينها.
     *
     * @param  Closure(int): void  $write
     */
    private function clearStates(string $company, Dataset $set, string $edge, ?float $until, Closure $write): int
    {
        [$went, $after] = [0, 0];
        do {
            $some = DB::table('fabric_records as r')->leftJoin("{$set->table()} as f", fn ($join) => $join->on('f.connect_source_id', '=', 'r.connect_source_id')->on('f.key', '=', 'r.key'))
                ->where('r.company_id', $company)->where('r.dataset', $set->key)->where('r.id', '>', $after)->where('r.seen_at', '<', $edge)
                ->where(function (Builder $w) use ($set, $edge): void {
                    $w->whereNull('f.id');
                    if (! $set->isStanding()) return;
                    $w->orWhere(fn (Builder $o) => $o->whereNull('r.live_key')->whereExists(fn (Builder $n) => $n->selectRaw('1')->from('fabric_records', 'n')->whereColumn('n.connect_source_id', 'r.connect_source_id')
                        ->whereColumn('n.dataset', 'r.dataset')->whereColumn('n.key', 'r.key')->whereColumn('n.seen_at', '>', 'r.seen_at')->where('n.seen_at', '<', $edge)));
                })
                ->orderBy('r.id')->limit(self::SLICE)->get(['r.id as record', 'r.connect_source_id as source', 'r.key', 'f.id', 'f.on_day'])->all();
            if ($some === []) break;
            $after = (int) $some[count($some) - 1]->record;
            $went += $this->inTurn($set, array_column($some, 'source'), function () use ($company, $set, $some, $write): int {
                [$held] = $this->held($company, $set->key, array_values(array_filter($some, static fn (object $one): bool => $one->id !== null)));
                $free = array_column(array_filter($some, static fn (object $one): bool => $one->id === null || ! isset($held[(int) $one->id])), 'record');

                if ($free === []) return 0;
                Conflicts::drop($company, array_map(intval(...), $free));
                $write($gone = DB::table('fabric_records')->whereIn('id', $free)->where('company_id', $company)->delete());

                return $gone;
            });
        } while (count($some) === self::SLICE && ! self::isLate($until));

        return $went;
    }

    /** @param list<object> $facts @return int كم حالةً ذهبت معها */
    private function remove(string $company, Dataset $set, array $facts): int
    {
        if ($facts === []) return 0;
        $ids = array_column($facts, 'id');
        $keys = $records = [];
        foreach ($facts as $fact) $keys[$fact->source][] = (string) $fact->key;
        foreach ($keys as $source => $its) {
            $records[] = DB::table('fabric_records')->where('company_id', $company)->where('connect_source_id', $source)->where('dataset', $set->key)->whereIn('key', $its)->delete();
            Conflicts::dropOf($company, (string) $source, $set->key, $its);
        }
        // لا قيدَ في القاعدة يحذف التوابع مع أصلها
        foreach ($set->children as $part) DB::table($part->table())->where('company_id', $company)->whereIn('parent_id', $ids)->delete();
        DB::table($set->table())->where('company_id', $company)->whereIn('id', $ids)->delete();

        return array_sum($records);
    }

    /**
     * @param  list<object>  $facts
     * @return array{0: array<int, true>, 1: array<string, int>} ما يبقى، وكم لكلِّ سبب
     */
    private function held(string $company, string $dataset, array $facts): array
    {
        [$held, $by] = [[], []];
        if ($facts === []) return [$held, $by];
        $told = array_map(static fn (object $fact): array => ['id' => (int) $fact->id, 'source' => (string) $fact->source, 'key' => (string) $fact->key, 'day' => (string) $fact->on_day], $facts);
        foreach ($this->holders as $holder) {
            $its = $holder->among($company, $dataset, $told);
            $held += array_fill_keys($its, true);
            if ($its !== []) $by[$holder->why()] = ($by[$holder->why()] ?? 0) + count($its);
        }

        return [$held, $by];
    }

    /**
     * @template T
     *
     * @param  list<string>  $sources
     * @param  callable(): T  $do
     * @return T
     */
    private function inTurn(Dataset $set, array $sources, callable $do): mixed
    {
        $sources = array_values(array_unique($sources));
        sort($sources);
        foreach ($sources as $source) $this->tables->readyTurns($source, $set->key);

        return DB::transaction(function () use ($set, $sources, $do): mixed {
            foreach ($sources as $source) $this->tables->takeTurns($source, $set->key);

            return $do();
        }, 3);
    }

    private static function isLate(?float $until): bool
    {
        return $until !== null && microtime(true) >= $until;
    }
}
