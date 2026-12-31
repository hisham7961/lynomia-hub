<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Connect\ConnectSource;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\TellsHowFarASourceGoes;
use App\Support\Platform\BusinessDate;
use App\Support\Sources\MirrorFreshness;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * أقُرئ الطرفُ المنتظَرُ كلُّه حتى يوم الاستحقاق؟ بلا ذلك لا يُقال إنّ شيئاً لم يصل.
 *
 * وحيث لا يقول أحدٌ إلى أين قُرئ مصدرٌ (ما دخل بملفّ) يكفي أنّ له شيئاً بعد ذلك اليوم.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/Judgement.php (`notReadThrough`)
 */
final class HowFar
{
    public const BOOKS = 'books';

    public const BANK = 'movements';

    public const PAYMENTS = 'charges';

    /** @var array<string, array{covers: list<Covered>, last: array<string, string>}> */
    private array $read = [];

    /** @var array<string, ?CarbonImmutable> */
    private array $books = [];

    public function __construct(private readonly TellsHowFarASourceGoes $runs) {}

    /** لماذا لا يُعرف أنه لم يصل؟ null = قُرئ حتى ذلك اليوم */
    public function limit(string $company, string $waitsFor, string $from, string $due): ?string
    {
        if ($waitsFor === self::BOOKS) {
            // ومرآةٌ لم تكتمل يُسأل عنها مرّةً لا لكلِّ حالة
            if (! array_key_exists($company, $this->books)) $this->books[$company] = MirrorFreshness::for(MirrorScope::forCompany($company), 'orders')['complete_through'];
            $through = $this->books[$company];

            return $through !== null && $through->greaterThanOrEqualTo(self::end($due)) ? null : 'not_read_that_far';
        }
        ['covers' => $covers, 'last' => $last] = $this->read["{$company} {$waitsFor}"] ??= $this->reach($company, $waitsFor);
        if ($covers === []) return $waitsFor === self::BANK ? 'no_bank_is_connected' : 'not_read_that_far';
        foreach ($covers as $one) {
            $has = $one->has(CarbonImmutable::parse($from, BusinessDate::tz())->startOfDay(), self::end($due)) ?? ($last[$one->source] ?? '') > $due;
            if (! $has) return 'not_read_that_far';
        }

        return null;
    }

    /** مصادرُ الشركة القائمةُ التي تقول هذا النوع @return list<string> */
    public static function telling(string $company, string $dataset): array
    {
        return self::given($company)->whereExists(static fn (Builder $q) => $q->selectRaw('1')->from('fabric_turns as t')->whereColumn('t.connect_source_id', 's.id')->where('t.dataset', $dataset))->pluck('s.id')->map('strval')->all();
    }

    /**
     * المالُ قد يصل أيَّ حسابٍ بنكيٍّ للشركة، فكلُّها تُنتظر ولو لم يُقرأ بعضُها. والدفعةُ يقولها من يذكر الدفعات.
     *
     * @return array{covers: list<Covered>, last: array<string, string>}
     */
    private function reach(string $company, string $dataset): array
    {
        $sources = $dataset === self::BANK ? self::given($company)->where('s.kind', 'bank_account')->pluck('s.id')->map('strval')->all() : self::telling($company, $dataset);
        if ($sources === []) return ['covers' => [], 'last' => []];
        $last = DB::table("fabric_{$dataset}")->where('company_id', $company)->whereIn('connect_source_id', $sources)->whereNull('gone_at')->groupBy('connect_source_id')->selectRaw('connect_source_id, max(on_day) as day')->pluck('day', 'connect_source_id');
        $covers = array_values($this->runs->of($company, $sources, $dataset));

        return ['covers' => $dataset === self::BANK ? $covers : array_values(array_filter($covers, static fn (Covered $one): bool => $one->state !== Covered::NOT_READ)), 'last' => $last->map(static fn (string $day): string => substr($day, 0, 10))->all()];
    }

    private static function given(string $company): Builder
    {
        return DB::table('connect_sources as s')->where('s.company_id', $company)->where('s.state', ConnectSource::GIVEN)->orderBy('s.id');
    }

    private static function end(string $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day, BusinessDate::tz())->endOfDay();
    }
}
