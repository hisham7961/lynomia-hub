<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Models\Fabric\ReconciliationStep;
use App\Models\User;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Bound;
use App\Support\Fabric\Identity\Desk;
use App\Support\Fabric\Identity\Sides;
use App\Support\Fabric\Identity\Transfers;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * ما لا يتّفق، لقارئٍ بعينه: كلُّ نوعٍ لمن يرى طرفيه معاً، ومن لا يرى أحدَهما لا يعرف كم حالةً فيه. لا يكتب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Reconciled/{Cases,TheWay}.php
 */
final class CaseDesk
{
    public const PAGE = 20;

    /** ما يُعرض: ما ينتظر من يقرّر، وما لا يُحكم عليه بعد، وما يُعرف ما يفسّره، وما أُغلق */
    public const SHOWS = ['waiting' => 'تنتظر قراراً', 'unsure' => 'لا يمكن الحكم بعد', 'explained' => 'مفسَّرة', 'closed' => 'أُغلقت'];

    /** ما لا يُحكم عليه بعد: لا ينتظر قراراً */
    public const NOT_YET = 'not_enough_evidence';

    /** أكثرُ ما يُعرض من خطوات حالة */
    private const STEPS = 40;

    /** ما يلزم من المجالات لرؤية الطرفين */
    private const AREAS = [ReconciliationCase::ORDER_BOOKS => ['selling'], ReconciliationCase::ORDER_PAYMENT => ['selling', 'payments'], ReconciliationCase::PAYOUT_PARTS => ['payments'], ReconciliationCase::PAYOUT_BANK => ['payments', 'bank']];

    /** اسمُ ما تُقال عنه الحالة، وعمودُ رقمه */
    private const ABOUT = ['orders' => ['طلب', 'number'], 'payouts' => ['تحويل', 'reference'], 'movements' => ['حركة', 'reference']];

    public function __construct(private readonly Sides $sides, private readonly Reconciling $all, private readonly Sales $sales, private readonly Payments $payments) {}

    /** ما يرى هذا القارئُ طرفيه في هذه الشركة @return list<string> */
    public static function kinds(?User $u, string $company): array
    {
        $areas = [];
        foreach (array_unique(array_merge(...array_values(self::AREAS))) as $area) $areas[$area] = FactScope::companies($area, $u, [$company]) !== [];

        return array_keys(array_filter(self::AREAS, static fn (array $its, string $kind): bool => array_filter($its, static fn (string $area): bool => ! $areas[$area]) === []
            && ($kind !== ReconciliationCase::ORDER_BOOKS || ($u !== null && MirrorScope::sources($u, [$company])->isNotEmpty())), ARRAY_FILTER_USE_BOTH));
    }

    /** أيقرّر في هذه الشركة؟ من يعدّل المستنداتِ الماليّةَ بلا موافقةِ غيره */
    public static function mayDecide(?User $u, string $company): bool
    {
        return Desk::mayDecide($u, $company);
    }

    /** أوّلُ شركةٍ فيها سؤالٌ أو حالةٌ لهذا القارئ، وإلا فالأولى @param list<string> $companies */
    public static function whereItWaits(User $u, array $companies): string
    {
        foreach (count($companies) > 1 ? $companies : [] as $one) if (array_sum(Desk::counts($u, $one)) + self::counts($u, $one)['waiting'] > 0) return $one;

        return $companies[0] ?? '';
    }

    /** @return array{waiting: int, unsure: int, explained: int, by: array<string, int>} كم حالةً لم تُغلق، و`by` ما ينتظر قراراً بنوعه */
    public static function counts(?User $reader, string $company): array
    {
        $kinds = self::kinds($reader, $company);
        $its = ['waiting' => 0, 'unsure' => 0, 'explained' => 0, 'by' => array_fill_keys($kinds, 0)];
        $rows = $kinds === [] ? [] : DB::table('reconciliation_cases')->where('company_id', $company)->whereIn('kind', $kinds)->whereIn('state', ReconciliationCase::LIVE)->groupBy('kind', 'state', 'reason')->selectRaw('kind, state, reason, count(*) as n')->get();
        foreach ($rows as $row) {
            $show = $row->state === ReconciliationCase::EXPLAINED ? 'explained' : ($row->reason === self::NOT_YET ? 'unsure' : 'waiting');
            $its[$show] += (int) $row->n;
            if ($show === 'waiting') $its['by'][$row->kind] += (int) $row->n;
        }

        return $its;
    }

    /**
     * الأكبرُ فرقاً أوّلاً في كلِّ عملة، والمغلقةُ آخرُها أوّلاً.
     *
     * @return array{all: int, page: int, pages: int, rows: list<array<string, mixed>>}
     */
    public function list(User $reader, string $company, ?string $kind = null, string $show = 'waiting', int $page = 1, int $size = self::PAGE): array
    {
        $kinds = self::kinds($reader, $company);
        if ($kind !== null) $kinds = array_values(array_intersect($kinds, [$kind]));
        if ($kinds === [] || ! isset(self::SHOWS[$show])) return ['all' => 0, 'page' => 1, 'pages' => 1, 'rows' => []];
        $its = self::shown($company, $kinds, $show);
        $all = (clone $its)->count();
        $pages = max(1, (int) ceil($all / $size));
        $page = max(1, min($page, $pages));
        $rows = $its->with('acceptedBy:id,name')->tap(static fn ($q) => $show === 'closed' ? $q->orderByDesc('moved_at')->orderByDesc('id')->forPage($page, $size) : $q->orderBy('currency')->orderByRaw('abs(difference) desc')->orderBy('id')->forPage($page, $size))->get()->values()->all();

        return ['all' => $all, 'page' => $page, 'pages' => $pages, 'rows' => self::told($reader, $company, $rows)];
    }

    /**
     * حالاتُ شيءٍ واحد، ما لم يُغلق منها أوّلاً.
     *
     * @return list<array<string, mixed>>
     */
    public function about(User $reader, string $company, string $about, string $source, string $key): array
    {
        $kinds = self::kinds($reader, $company);
        if ($kinds === []) return [];
        $its = ReconciliationCase::query()->with('acceptedBy:id,name')->where('company_id', $company)->where('about', $about)->where('connect_source_id', $source)->where('about_key', $key)
            ->tap(static fn ($q) => $q->whereIn('kind', $kinds)->orderByRaw('case when closed_at is null then 0 else 1 end')->orderByDesc('id'))->get()->values()->all();

        return self::told($reader, $company, $its);
    }

    /** في أيِّ شركةٍ ممّا يقرؤه هذا الحساب؟ null = لا يعرف أنها هناك */
    public static function companyOf(User $reader, int $id): ?string
    {
        $company = ReconciliationCase::query()->whereKey($id)->tap(static fn ($q) => $q->whereIn('company_id', FactScope::companies('selling', $reader)))->value('company_id');

        return $company === null ? null : (string) $company;
    }

    /** حالةٌ واحدةٌ بطرفيها ودليلها وخطواتها، أو null إن لم تكن هنا لهذا القارئ @return ?array<string, mixed> */
    public function one(User $reader, string $company, int $id, int $page = 1): ?array
    {
        $case = ReconciliationCase::query()->with('acceptedBy:id,name')->where('company_id', $company)->whereKey($id)->first();
        if ($case === null || ! in_array($case->kind, self::kinds($reader, $company), true)) return null;
        $amount = static fn (mixed $of): string => (string) Sides::money($of, $case->currency);
        $counts = [];
        foreach (CaseWords::COUNTED as $key => $label) if (is_int($n = $case->evidence[$key] ?? null) && $n > 0) $counts[] = ['key' => $key, 'label' => $label, 'value' => $n];
        $way = array_map(static fn (array $part): array => ['label' => CaseWords::PARTS[$part['code']] ?? $part['code'], 'text' => $amount($part['amount']), 'amount' => $part['amount']], $case->evidence['way'] ?? $case->parts);
        $waiting = $case->isOfADay() ? $this->waiting($company, $case) : [];
        $pages = max(1, (int) ceil(count($waiting) / self::PAGE));
        $page = max(1, min($page, $pages));

        return self::told($reader, $company, [$case])[0] + [
            'closes' => CaseWords::CLOSES[$case->kind], 'said' => is_string($said = $case->evidence['said'] ?? null) ? Words::word($case->about, 'state', $said) : null,
            'like' => CaseWords::LIKE[$case->evidence['like'] ?? ''] ?? null, 'counts' => $counts, 'gross' => isset($case->evidence['gross']) ? $amount($case->evidence['gross']) : null, 'way' => $way,
            'parts' => $case->isOfADay() ? [] : $this->parts($reader, $company, $case), 'steps' => self::steps($company, $case),
            'waiting' => array_slice($waiting, ($page - 1) * self::PAGE, self::PAGE), 'waiting_all' => count($waiting), 'page' => $page, 'pages' => $pages,
        ];
    }

    /**
     * @param  list<string>  $kinds
     * @return Builder<ReconciliationCase>
     */
    private static function shown(string $company, array $kinds, string $show): Builder
    {
        $its = ReconciliationCase::query()->where('company_id', $company)->tap(static fn ($q) => $q->whereIn('kind', $kinds));

        return match ($show) {
            'explained' => $its->where('state', ReconciliationCase::EXPLAINED),
            'closed' => $its->tap(static fn ($q) => $q->whereIn('state', [ReconciliationCase::SETTLED, ReconciliationCase::ACCEPTED])),
            default => $its->where('reason', $show === 'unsure' ? '=' : '!=', self::NOT_YET)->tap(static fn ($q) => $q->whereIn('state', ReconciliationCase::WAITING)),
        };
    }

    /**
     * @param  array<int, ReconciliationCase>  $cases
     * @return list<array<string, mixed>>
     */
    private static function told(User $reader, string $company, array $cases): array
    {
        if ($cases === []) return [];
        $by = $numbers = [];
        foreach ($cases as $one) if (! $one->isOfADay()) $by[$one->about][$one->connect_source_id][] = $one->about_key;
        foreach ($by as $about => $sources) foreach ($sources as $source => $keys) {
            foreach (DB::table("fabric_{$about}")->where('company_id', $company)->where('connect_source_id', $source)->whereIn('key', array_unique($keys))->get(['key', self::ABOUT[$about][1] . ' as number']) as $row) $numbers["{$about}|{$source}|{$row->key}"] = $row->number;
        }
        $names = DB::table('connect_sources')->where('company_id', $company)->whereIn('id', array_unique(array_map(static fn (ReconciliationCase $one): string => $one->connect_source_id, $cases)))->pluck('name', 'id');
        $mayDecide = self::mayDecide($reader, $company);

        return array_values(array_map(static function (ReconciliationCase $one) use ($numbers, $names, $mayDecide): array {
            $day = substr($one->on_day, 0, 10);
            $amount = static fn (?string $of): ?string => $of === null ? null : (string) Sides::money($of, $one->currency);
            $plain = static fn (?string $of): ?string => $of === null ? null : (string) BigDecimal::of($of)->toScale(6);

            return [
                'id' => $one->id, 'kind' => $one->kind, 'kind_label' => ReconciliationCase::KINDS[$one->kind], 'about' => $one->about, 'key' => $one->about_key, 'source_id' => $one->connect_source_id, 'source' => (string) ($names[$one->connect_source_id] ?? 'مصدر محذوف'),
                'title' => $one->isOfADay() ? "طلبات يوم {$day}" : self::ABOUT[$one->about][0] . ' ' . ($numbers["{$one->about}|{$one->connect_source_id}|{$one->about_key}"] ?? $one->about_key), 'is_of_a_day' => $one->isOfADay(), 'counted' => $one->counted, 'day' => $day,
                'currency' => $one->currency, 'sides' => CaseWords::SIDES[$one->kind], 'expected' => $plain($one->expected), 'observed' => $plain($one->observed), 'difference' => $plain($one->difference),
                'expected_text' => $amount($one->expected), 'observed_text' => $amount($one->observed), 'difference_text' => $amount($one->difference),
                'gap_text' => self::gap($one), 'bars' => self::bars($one),
                'state' => $one->state, 'state_label' => CaseWords::STATES[$one->state] ?? $one->state, 'reason' => $one->reason, 'reason_label' => CaseWords::REASONS[$one->reason] ?? $one->reason,
                'limits' => array_map(static fn (string $code): string => CaseWords::LIMITS[$code] ?? $code, $one->evidence['limits'] ?? []), 'due_on' => $one->due_on === null ? null : substr($one->due_on, 0, 10),
                'opened_at' => self::moment($one->opened_at), 'moved_at' => self::moment($one->moved_at), 'accepted_by' => $one->accepted_by === null ? null : ($one->acceptedBy->name ?? 'حساب محذوف'), 'why' => $one->why,
                'seen' => ByHand::seen($one), 'may_accept' => $mayDecide && in_array($one->state, ReconciliationCase::LIVE, true), 'may_reopen' => $mayDecide && $one->state === ReconciliationCase::ACCEPTED,
            ];
        }, $cases));
    }

    /** ما قاله كلُّ أصلٍ في الحالة @return list<array<string, mixed>> */
    private function parts(User $reader, string $company, ReconciliationCase $case): array
    {
        $kind = $case->about === 'orders' ? 'order' : 'transfer';
        $ref = "source:{$case->connect_source_id}|" . match ($case->about) {
            'payouts' => Transfers::PAYOUT,
            'movements' => Transfers::MOVEMENT,
            default => '',
        } . $case->about_key;
        [$of, $on] = Bound::to($company, $kind, [$ref]);
        $refs = array_values(array_unique([$ref, ...($on[$of[$ref] ?? 0] ?? [])]));
        if ($case->kind === ReconciliationCase::PAYOUT_PARTS) $refs = [$ref];
        // دفعةُ الطلب لا تُذكر فيها أوامرُ أودو، وأمرُه لا تُذكر فيه الدفعات
        if ($case->kind === ReconciliationCase::ORDER_PAYMENT) $refs = array_values(array_filter($refs, static fn (string $one): bool => str_starts_with($one, 'source:')));
        $said = array_values($this->sides->of($company, $kind, $refs, $reader));

        return $case->kind === ReconciliationCase::ORDER_PAYMENT ? [...$said, ...$this->paid($company, $case)] : $said;
    }

    /** دفعاتُ الطلب، ما يُحتسب منها وما ذكره غيرُه @return list<array<string, mixed>> */
    private function paid(string $company, ReconciliationCase $case): array
    {
        $sale = $this->sales->of($company, ["source:{$case->connect_source_id}|{$case->about_key}"])[0] ?? null;
        if ($sale === null) return [];
        $paid = $this->payments->of($company, [$sale])[$sale->ref()];
        $names = DB::table('connect_sources')->where('company_id', $company)->pluck('name', 'id');
        $part = static fn (stdClass $one, bool $isHeard): array => ['ref' => "source:{$one->connect_source_id}|{$one->key}", 'hidden' => null, 'where' => (string) ($names[$one->connect_source_id] ?? 'مصدر محذوف'), 'name' => 'دفعة ' . $one->key, 'there' => true, 'source' => (string) $one->connect_source_id,
            'dataset' => 'charges', 'key' => (string) $one->key, 'note' => $isHeard ? null : 'الدفعة نفسها كما يذكرها مصدر آخر: لا تُجمع معها',
            'values' => array_values(array_filter([
                ['label' => 'اليوم', 'value' => substr((string) $one->on_day, 0, 10)], ['label' => 'المبلغ', 'value' => (string) Sides::money($one->amount, $one->currency)], ['label' => 'المقبوض', 'value' => (string) Sides::money($one->captured, $one->currency)],
                ['label' => 'المُعاد', 'value' => $one->refunded === null || BigDecimal::of((string) $one->refunded)->isZero() ? '' : (string) Sides::money($one->refunded, $one->currency)], ['label' => 'الحالة', 'value' => (string) Words::word('charges', 'state', $one->state)],
            ], static fn (array $its): bool => $its['value'] !== ''))];

        return [...array_map(static fn (stdClass $one): array => $part($one, true), $paid->heard), ...array_map(static fn (stdClass $one): array => $part($one, false), $paid->behind)];
    }

    /** طلباتُ اليوم التي لا تزال تنتظر @return list<array{source: string, key: string, number: string, state: string, total: string}> */
    private function waiting(string $company, ReconciliationCase $case): array
    {
        $day = substr($case->about_key, strlen(ReconciliationCase::OF_A_DAY));

        return array_map(static fn (Sale $one): array => ['source' => (string) $one->first->connect_source_id, 'key' => (string) $one->first->key, 'number' => (string) ($one->first->number ?? $one->first->key), 'state' => (string) Words::word('orders', 'state', $one->first->state),
            'total' => (string) Sides::money($one->first->total, $one->first->currency)], $this->all->kind($case->kind)->waiting($company, $case->connect_source_id, $day, $case->currency));
    }

    /** آخرُ ما جرى أوّلاً @return list<array<string, mixed>> */
    private static function steps(string $company, ReconciliationCase $case): array
    {
        return ReconciliationStep::query()->with('madeBy:id,name')->where('company_id', $company)->where('reconciliation_case_id', $case->id)->tap(static fn ($q) => $q->orderByDesc('id')->limit(self::STEPS))->get()
            ->map(static fn (ReconciliationStep $one): array => ['what' => $one->what, 'label' => CaseWords::STEPS[$one->what] ?? $one->what, 'reason_label' => CaseWords::REASONS[$one->reason] ?? $one->reason, 'at' => self::moment($one->made_at),
                'by' => $one->made_by === null ? null : ($one->madeBy->name ?? 'حساب محذوف'), 'why' => $one->why, 'expected_text' => $one->expected === null ? null : (string) Sides::money($one->expected, $case->currency), 'observed_text' => $one->observed === null ? null : (string) Sides::money($one->observed, $case->currency)])->values()->all();
    }

    /** أيُّ الطرفين أقلّ وبكم، جملةً. null = لا فرق */
    private static function gap(ReconciliationCase $one): ?string
    {
        if ($one->difference === null || ($gap = BigDecimal::of($one->difference))->isZero()) return null;
        if ($one->observed === null) return CaseWords::MISSING[$one->kind];

        return CaseWords::SIDES[$one->kind][1] . ($gap->isPositive() ? ' أقل بـ' : ' أكثر بـ') . Sides::money((string) $gap->abs(), $one->currency);
    }

    /** طولُ كلِّ طرفٍ نسبةً إلى أكبرهما، نصّاً @return array{expected: string, observed: string} */
    private static function bars(ReconciliationCase $one): array
    {
        [$expected, $observed] = [BigDecimal::of($one->expected ?? '0')->abs(), BigDecimal::of($one->observed ?? '0')->abs()];
        $most = $expected->isGreaterThan($observed) ? $expected : $observed;
        $long = static fn (BigDecimal $its): string => $most->isZero() ? '0' : (string) $its->multipliedBy(100)->dividedBy($most, 2, RoundingMode::HalfUp);

        return ['expected' => $long($expected), 'observed' => $long($observed)];
    }

    private static function moment(string $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at, 'UTC')->setTimezone((string) config('app.timezone'));
    }
}
