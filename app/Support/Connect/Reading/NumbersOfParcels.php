<?php

namespace App\Support\Connect\Reading;

use App\Models\Connect\ConnectSource;
use App\Support\Connect\Contracts\KnowsTheNumbers;
use App\Support\Connect\Contracts\WhichNumbers;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * طرودُ شركةٍ واحدةٍ يجوز أن تُسأل عنها شركةُ شحن.
 *
 * لا يُقال رقمٌ لشركة شحنٍ إلا إن عُرف أنّه لها: سمّاها الطرد، أو قالته هي، أو كان شكلُه لا يستعمله غيرُها. وما قيل
 * لحسابٍ عند مزوّدٍ ليس سبباً لسؤال حسابٍ ثانٍ هناك، وإن دلّ على أنّ الطردَ انتهى. وما انتهى يُسأل عنه بضعةَ أيّامٍ لأنّ
 * الكلمةَ قد تُسحب، ثم لا يُسأل.
 *
 * شكلُ الرقم يُفحص هنا لا في القاعدة: لا تعبيرَ نمطيٍّ واحدٌ على المحرّكين.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/NumbersOfParcels.php
 */
final readonly class NumbersOfParcels implements KnowsTheNumbers
{
    private const ENDS = ['delivered', 'returned', 'lost', 'cancelled'];

    private const AT = 'Y-m-d H:i:s.u';

    /** ما لم ينتهِ */
    private const NEVER = '9999-12-31 00:00:00.000000';

    private const AT_ONCE = 1_000;

    public function toAsk(ConnectSource $source, WhichNumbers $which, ?string $after, int $most): array
    {
        $now = CarbonImmutable::now()->utc();
        $ends = implode(',', array_fill(0, count(self::ENDS), '?'));

        // مصدران يقولان بدايتَه متباعدةً قليلاً: ما هو أقدمُ بكثيرٍ لا يُنظر فيه، والباقي يوزن أدناه.
        return self::fitting(fn (): Builder => $this->its($source, $which, $now->subDays($which->daysBack + 30))
            ->groupBy('number')
            ->havingRaw('max(is_his) = 1')
            ->havingRaw('max(since) >= ?', [$now->subDays($which->daysBack)->format(self::AT)])
            // من يعرف أنّه انتهى يعرف أكثرَ ممّن قيل له إنّه خرج.
            ->havingRaw("coalesce(max(case when state in ({$ends}) then ended else null end), ?) >= ?", [...self::ENDS, self::NEVER, $now->subDays($which->afterItsEnd)->format(self::AT)]), $which->like, $after, $most);
    }

    public function hasAny(ConnectSource $source, WhichNumbers $which): bool
    {
        return self::fitting(fn (): Builder => $this->its($source, $which)->where('is_his', 1)->groupBy('number'), $which->like, null, 1) !== [];
    }

    /**
     * @param  Closure(): Builder  $known
     * @return list<string>
     */
    private static function fitting(Closure $known, ?string $like, ?string $after, int $most): array
    {
        $found = [];

        do {
            $page = $known()->when($after !== null, static fn (Builder $rows): Builder => $rows->where('number', '>', $after))->orderBy('number')->limit(self::AT_ONCE)->pluck('number')->map(strval(...))->all();
            $found = [...$found, ...array_filter($page, static fn (string $one): bool => $like === null || preg_match($like, $one) === 1)];
            $after = $page === [] ? null : $page[count($page) - 1];
        } while (count($found) < $most && count($page) === self::AT_ONCE);

        return array_slice($found, 0, $most);
    }

    private function its(ConnectSource $source, WhichNumbers $which, ?CarbonImmutable $since = null): Builder
    {
        $company = (string) $source->company_id;
        $isProof = $which->like !== null && $which->isProof;
        $others = DB::table('connect_sources as its')->join('connect_accounts as a', 'a.id', '=', 'its.connect_account_id')
            ->where('its.company_id', $company)->where('its.id', '<>', $source->id)
            ->where('a.provider', DB::table('connect_accounts')->select('provider')->where('id', $source->connect_account_id)->limit(1))
            ->pluck('its.id')->all();

        $known = DB::table('fabric_parcels')->where('company_id', $company)->whereNull('gone_at')
            ->where(static function (Builder $either) use ($source, $which, $isProof): void {
                $either->where('connect_source_id', $source->id)->orWhereIn(DB::raw('lower(carrier)'), $which->carriers);
                $isProof && $either->orWhereNull('carrier');
            })
            ->when($since !== null, static fn (Builder $rows): Builder => $rows->where('made_at', '>=', $since->format(self::AT)))
            ->select([self::exact('key'), 'made_at as since', 'state', DB::raw('coalesce(closed_at, delivered_at, seen_at, made_at) as ended')])
            ->selectRaw($others === [] ? '1 as is_his' : 'case when connect_source_id in ('.implode(',', array_fill(0, count($others), '?')).') then 0 else 1 end as is_his', $others);

        // الطلبُ يسمّي رقمَ طرده ولا يقول لمن هو: لا يقول ذلك إلا شكلُ الرقم.
        $isProof && $known->unionAll(DB::table('fabric_orders')->where('company_id', $company)->whereNull('gone_at')->whereNotNull('refs->parcel')
            ->when($since !== null, static fn (Builder $rows): Builder => $rows->where('placed_at', '>=', $since->format(self::AT)))
            ->select([self::exact('refs->parcel'), DB::raw('coalesce(shipped_at, placed_at) as since'), DB::raw("'unknown' as state"), DB::raw('null as ended'), DB::raw('1 as is_his')]));

        return DB::query()->fromSub($known, 'known')->select('number');
    }

    /** الرقمُ بنصّه: حالةُ أحرفه تُميَّز على المحرّكين، ويلتقي ما في العمود بما في JSON. */
    private static function exact(string $column): \Illuminate\Contracts\Database\Query\Expression
    {
        $wrapped = DB::connection()->getQueryGrammar()->wrap($column);

        return DB::raw(in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? "cast({$wrapped} as char(191)) collate utf8mb4_bin as number" : "cast({$wrapped} as text) as number");
    }
}
