<?php

namespace App\Support\Insights\Strategy\Presence;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Presence/Sites/SiteState.php
 *
 * ما قاسه المراقبُ القائم (`Uptime`) لموقع: أيُجيب الآن، وكم أجاب في ثلاثين يوماً، ومتى تنتهي شهادتُه. لا طلبَ يخرج
 * من هنا. ومن ردّ ومنع البرامجَ لا يُقال فيه «لا يعمل»: ما يراه الزائرُ غيرُ معلوم.
 */
final readonly class SiteReading
{
    /** إخفاقٌ أو اثنان قد يكونان تعثّراً */
    public const DOWN_AFTER = 3;

    /** وبين أوّلها وآخرها دقائق: ثلاثُ ضغطاتٍ متتابعةٍ على «افحص الآن» ليست عطلاً */
    private const DOWN_FOR = 9;

    public const UP_AFTER = 2;

    /** ما مضى عليه يومٌ لا يقول شيئاً عن الآن */
    private const FRESH_HOURS = 24;

    public const SHARE_DAYS = 30;

    /** نهايةُ شهادةٍ قِيست قبل هذا لا يُبنى عليها: ربما بُدّلت */
    private const CERT_DAYS = 35;

    public const WHY = [
        'shut' => 'يردّ ولا يفتح لبرنامجٍ يفحصه', 'server' => 'يردّ بخطأٍ في الخادم', 'gone' => 'يقول إن الصفحةَ غيرُ موجودة', 'refused' => 'يردّ ولا يفتح الصفحة',
        'cert' => 'شهادتُه لا تُقبل', 'name' => 'لا عنوانَ لنطاقه', 'closed' => 'يرفض الاتصال', 'late' => 'لم يردّ في المهلة', 'cut' => 'لم يكتمل الاتصالُ به',
    ];

    private function __construct(
        public ?Carbon $last,           // آخرُ فحصٍ في يومٍ مضى
        public bool $up,
        public ?int $code,
        public ?string $why,
        public ?Carbon $failing,        // أوّلُ إخفاقٍ من الإخفاقات المتتالية القائمة
        public int $fails,
        public int $ups,                // كم أجاب متتالياً حتى الآن
        public int $checks,             // في ثلاثين يوماً
        public int $good,
        public ?Carbon $since,          // أوّلُ فحصٍ فيها
        public ?Carbon $lastEver,
        public ?Carbon $certTo,
        public ?Carbon $certFrom,
        public ?Carbon $certOn,
    ) {
    }

    /** @param list<string> $ids @return array<string, self> بثلاثة استعلاماتٍ مهما كثرت المواقع */
    public static function many(array $ids): array
    {
        if ($ids === []) return [];
        $all = fn (string $metric) => DB::table('metric_points')->where('module', 'websites')->where('metric', $metric)->whereIn('record_id', $ids);
        $share = $all('up')->where('at', '>=', now()->subDays(self::SHARE_DAYS))->selectRaw('record_id, count(*) as n, sum(case when value > 0 then 1 else 0 end) as good, min(at) as since, max(at) as last_at')->groupBy('record_id')->get()->keyBy('record_id');
        $rank = 'record_id, value, at, meta, row_number() over (partition by record_id order by at desc, id desc) as n';
        $top = fn ($q, int $most) => DB::query()->fromSub($q->selectRaw($rank), 'r')->where('n', '<=', $most)->orderBy('record_id')->orderBy('n')->get()->groupBy('record_id');
        $recent = $top($all('up')->where('at', '>=', now()->subHours(self::FRESH_HOURS)), 12);
        $certs = $top($all('cert_end')->where('at', '>=', now()->subDays(self::CERT_DAYS)), 1);
        $out = [];
        foreach ($ids as $id) $out[$id] = self::one($recent[$id] ?? collect(), $share[$id] ?? null, $certs[$id][0] ?? null);

        return $out;
    }

    /** موقعٌ لا قراءةَ له */
    public static function none(): self
    {
        return self::one(collect(), null, null);
    }

    /** @param \Illuminate\Support\Collection<int, object> $rows الأحدثُ أولاً */
    private static function one($rows, ?object $share, ?object $cert): self
    {
        $last = $rows[0] ?? null;
        $fails = $ups = 0;
        $failing = null;
        foreach ($rows as $r) {
            if ((float) $r->value > 0) {
                if ($fails) break;
                $ups++;
            } else {
                if ($ups) break;
                $fails++;
                $failing = $r->at;
            }
        }
        $meta = (array) json_decode((string) ($last->meta ?? ''), true);
        $from = json_decode((string) ($cert->meta ?? ''), true)['from'] ?? null;

        return new self($last === null ? null : Carbon::parse($last->at), $last !== null && (float) $last->value > 0, $fails && isset($meta['code']) ? (int) $meta['code'] : null, $fails ? self::why($meta) : null,
            $failing === null ? null : Carbon::parse($failing), $fails, $ups, (int) ($share->n ?? 0), (int) ($share->good ?? 0), isset($share->since) ? Carbon::parse($share->since) : null, isset($share->last_at) ? Carbon::parse($share->last_at) : null,
            $cert === null ? null : Carbon::createFromTimestamp((int) $cert->value, config('app.timezone')), $from === null ? null : Carbon::createFromTimestamp((int) $from, config('app.timezone')), $cert === null ? null : Carbon::parse($cert->at));
    }

    /** @return 'up'|'down'|'shaky'|'shut'|'unread'|'unwatched' */
    public function state(bool $watched): string
    {
        return match (true) {
            ! $watched => 'unwatched',
            $this->last === null => 'unread',
            $this->up => 'up',
            $this->why === 'shut' => 'shut',
            $this->fails >= self::DOWN_AFTER && $this->failing !== null && $this->failing->diffInMinutes($this->last) >= self::DOWN_FOR => 'down',
            default => 'shaky',
        };
    }

    /** لماذا لم يُجب، بكلماتنا: نصُّ الخطأ قد يحمل عنواناً داخلياً فلا يُعرض */
    public static function said(?string $why, ?int $code): string
    {
        return (self::WHY[$why] ?? self::WHY['cut']) . ($code === null ? '' : " ({$code})");
    }

    /** من مئةٍ في ثلاثين يوماً كما تقوله لوحةُ المراقبة في صفحة الموقع (`hub_uptime`)، أو null بلا فحص */
    public function percent(): ?string
    {
        if ($this->checks === 0) return null;

        // ولا يُقال «١٠٠٪» لما أخفق فيه فحصٌ واحد
        return (string) ($this->good === $this->checks ? 100 : min(99.99, round($this->good * 100 / $this->checks, 2)));
    }

    /** كم يوماً قبل النهاية يُقلق: أسبوعان، أو ثلثُ عمرِها إن كانت أقصر */
    public function certDays(): int
    {
        return $this->certFrom === null || $this->certTo === null ? 14 : max(1, min(14, intdiv((int) $this->certFrom->diffInDays($this->certTo), 3)));
    }

    /** أتنتهي شهادتُه قريباً أو انتهت؟ */
    public function certNear(): bool
    {
        return $this->certTo !== null && $this->certTo->lte(now()->addDays($this->certDays()));
    }

    /** @param array<mixed> $meta */
    private static function why(array $meta): string
    {
        if (isset($meta['code'])) {
            $c = (int) $meta['code'];

            return match (true) { in_array($c, [401, 403, 407, 429, 451], true) => 'shut', $c >= 500 => 'server', in_array($c, [404, 410], true) => 'gone', default => 'refused' };
        }
        if (isset($meta['why'], self::WHY[$meta['why']])) return (string) $meta['why'];
        preg_match('/cURL error (\d+)/', (string) ($meta['error'] ?? ''), $m);

        return match ((int) ($m[1] ?? 0)) { 35, 51, 58, 60, 77 => 'cert', 6 => 'name', 7 => 'closed', 28 => 'late', default => 'cut' };
    }
}
