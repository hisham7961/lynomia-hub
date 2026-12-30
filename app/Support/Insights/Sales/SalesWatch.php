<?php

namespace App\Support\Insights\Sales;

use App\Models\Company;
use App\Models\User;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesAnswer;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **راصدُ انخفاض المبيعات** — قاعدةٌ معلنةٌ لا نموذج: آخرُ ٢٨ يوماً مكتملاً مقابل ٢٨ قبلها
 * (أربعةُ أسابيعَ مقابل أربعة، فلا تُقارَن جُمعةٌ بأحد). بلغ النقصُ العتبةَ ⇒ تنبيهٌ واحدٌ للشركة واقتراحُ مهمّةٍ واحد.
 *
 * والمجهولُ لا يُنبّه ولا يُشفي: استيرادٌ متأخّرٌ (فترةٌ مقصوصة) أو سعرُ صرفٍ ناقصٌ يُبقي التنبيهَ على حاله.
 * وثباتُ المبيعات عند مستواها المنخفض ليس تعافياً: يبقى التنبيهُ حتى تقترب ممّا كانت عليه، أو تمضي `LASTING_DAYS`
 * فيصير المستوى الجديدُ هو المعتاد. والحسابُ كلُّه في `SalesMetrics`.
 */
final class SalesWatch
{
    public const FEATURE = 'sales.decline_watch';
    public const DAYS = 28;
    public const DOMAIN = 'sales';
    public const LASTING_DAYS = 84;

    /** تذبذبٌ حول العتبة خلال أسبوعٍ وقوعٌ واحدٌ لا جرسٌ كلَّ يومين */
    private const REOPEN_MINUTES = 7 * 1440;

    public static function threshold(): int
    {
        return max(1, min(90, (int) setting('sales.watch_drop_pct', '15')));
    }

    public static function key(string $companyId): string
    {
        return 'sales.decline:' . $companyId;
    }

    public static function question(string $companyId, string $metric, ?string $by = 'product'): SalesQuestion
    {
        $end = CarbonImmutable::now(config('app.timezone'))->startOfDay()->subDay();

        return new SalesQuestion($metric, $companyId, $end->subDays(self::DAYS - 1), $end, by: $by, limit: 10, span: 'days');
    }

    /** @return array{outcome: string, pct: ?string, metric: ?string} outcome: off · unknown · fine · lasting · raised · updated · reopened · unavailable */
    public static function check(string $companyId): array
    {
        $company = Company::query()->find($companyId);
        if ($company === null || ! self::watched($companyId)) {
            self::close($companyId, RemovedSource::note($companyId));

            return ['outcome' => 'off', 'pct' => null, 'metric' => null];
        }
        $a = self::reading($companyId);
        if ($a === null) return ['outcome' => 'unknown', 'pct' => null, 'metric' => null];

        $out = ['pct' => $a->pct, 'metric' => $a->question->metric];
        if ($a->pct === null || BigDecimal::of($a->pct)->isGreaterThan(-self::threshold())) {
            if (self::stillBelow($companyId, $a)) return ['outcome' => 'lasting'] + $out;
            self::close($companyId);

            return ['outcome' => 'fine'] + $out;
        }

        $name = trim((string) ($company->name_ar ?: $company->name_en));
        $told = AlertEngine::raise(self::key($companyId), [
            'title' => 'انخفضت مبيعات ' . $name . ' ' . self::percent($a) . '%',
            'body' => self::sentence($a), 'module' => 'fin', 'company_id' => $companyId, 'severity' => 'high',
            'domain' => self::DOMAIN, 'subject' => $name, 'fields' => ['total'], 'link' => self::link($a),
            'recipients' => self::readers($companyId), 'reopen_after_min' => self::REOPEN_MINUTES,
        ]);
        if ($told['outcome'] !== 'unavailable') SalesFollowUp::propose($companyId, $a);

        return ['outcome' => $told['outcome']] + $out;
    }

    /** أتُرصد الآن؟ القدرةُ مفعَّلةٌ لها، وعرضُ مبيعاتها مفعَّل، ولها شركةُ مصدرٍ مربوطة */
    public static function watched(string $companyId): bool
    {
        return CompanyFeatures::on(self::FEATURE, $companyId) && MirrorScope::forCompany($companyId)->isNotEmpty();
    }

    /** كلُّ من يمرّ عليه الأمرُ المجدول: المفعَّلةُ، وما أُطفئ أو فُكّ ربطُه وبقي له تنبيهٌ مفتوح @return list<string> */
    public static function companies(?string $only = null): array
    {
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', self::DOMAIN)->where('status', '!=', 'resolved')
            ->whereNotNull('company_id')->when($only !== null, fn ($q) => $q->where('company_id', $only))->orderBy('id')->pluck('company_id')->map('strval')->all();

        return array_values(array_unique([...CompanyFeatures::onlyEnabled(self::FEATURE, $only === null ? null : [$only]), ...$open]));
    }

    /** يُغلق التنبيهَ ويسحب الاقتراح معاً: لا يبقى أحدُهما بعد الآخر */
    private static function close(string $companyId, ?string $why = null): void
    {
        AlertEngine::settle(self::key($companyId), $why);
        ProposalService::withdrawAction(SalesFollowUp::KIND, $companyId);
    }

    /** أوامرُ البيع، والفواتيرُ لمن لا يستعمل الأوامر وحدَه. وبلا فترةٍ كاملةٍ ونسبةٍ معلومةٍ لا حكم. */
    private static function reading(string $companyId): ?SalesAnswer
    {
        $a = SalesMetrics::compareForCompany($companyId, self::question($companyId, self::metric($companyId)));

        return self::whole($a) && ($a->pct !== null || $a->direction === 'up') ? $a : null;
    }

    /** رقمٌ معلومٌ لأيّامه كلِّها: ما قُصّ لتأخّر الاستيراد يقارن أيّاماً غيرَ أيّام السؤال */
    private static function whole(SalesAnswer $a): bool
    {
        return $a->state === 'ok' && ! $a->partialDay && $a->period?->toArray() === $a->question->range->toArray();
    }

    /** من باع بأوامرَ في سنةٍ مضت تُرصد أوامرُه: تعذُّرُ رقمها اليومَ لا يُجيب عنه رقمُ الفواتير */
    private static function metric(string $companyId): string
    {
        $orders = DB::table('odoo_sales_orders')->whereIn('odoo_company_id', MirrorScope::forCompany($companyId)->pluck('id')->all())
            ->whereIn('state', ['sale', 'done'])->whereNull('removed_at')->where('order_day', '>=', now()->subYear()->toDateString())->exists();

        return $orders ? MetricRegistry::CONFIRMED : MetricRegistry::INVOICED;
    }

    /** أما زالت دون ما كانت عليه قبل بدء هذا التنبيه بالعتبة نفسِها؟ */
    private static function stillBelow(string $companyId, SalesAnswer $a): bool
    {
        $since = DB::table('alert_instances')->where('dedup_key', self::key($companyId))->where('status', '!=', 'resolved')->orderBy('id')->value('first_at');
        if ($since === null) return false;
        $day = CarbonImmutable::parse((string) $since)->startOfDay();
        if ($day->diffInDays(CarbonImmutable::now()) > self::LASTING_DAYS) return false;
        // ٢٨ يوماً قبل الفترة التي أُطلق عليها: يومُ الإطلاق ناقصُ يومٍ، ثم فترتُه، ثم ما قبلها
        $end = $day->subDays(self::DAYS + 1);
        $was = SalesMetrics::compareForCompany($companyId, new SalesQuestion($a->question->metric, $companyId, $end->subDays(self::DAYS - 1), $end, span: 'days'));

        return $was->current !== null && $was->period?->toArray() === $was->question->range->toArray() && BigDecimal::of((string) $a->current)->multipliedBy(100)
            ->isLessThanOrEqualTo(BigDecimal::of((string) $was->current)->multipliedBy(100 - self::threshold()));
    }

    /** الوقوعُ القائم: معرّفُ التنبيه ورقمُ وقوعه — أو null إن شفي أو لم يقع */
    public static function episode(string $companyId): ?string
    {
        $row = DB::table('alert_instances')->where('dedup_key', self::key($companyId))->where('status', '!=', 'resolved')
            ->orderBy('id')->first(['id', 'episode']);

        return $row === null ? null : $row->id . ':' . $row->episode;
    }

    /** النسبةُ بلا إشارة، بمنزلةٍ واحدة */
    public static function percent(SalesAnswer $a): string
    {
        return (string) BigDecimal::of((string) $a->pct)->abs()->toScale(1, \Brick\Math\RoundingMode::HalfUp);
    }

    /** ما قيس بلا مبالغ: الفترتان، وأكبرُ ثلاثةٍ نقصت بحصصها. النصُّ يبلغ من قد لا يملك المبالغ. */
    public static function sentence(SalesAnswer $a): string
    {
        $down = array_slice(array_values(array_filter($a->groups, fn ($g) => $g['kind'] === 'group' && str_starts_with((string) $g['delta'], '-'))), 0, 3);
        $names = array_map(fn ($g) => '«' . $g['label'] . '»' . ($g['present_in'] === 'previous' ? ' (توقّف بيعُه)' : ''), $down);

        return MetricRegistry::get($a->question->metric)->label . ' من ' . $a->period->from() . ' إلى ' . $a->period->to()
            . ' مقابل ' . $a->comparable->from() . ' إلى ' . $a->comparable->to() . '.'
            . ($names === [] ? '' : ' أكبرُ ما نقص: ' . implode('، ', $names) . '.')
            . ($a->held > 0 ? ' وفي المصدر ' . $a->held . ' صفّاً لم تُحفظ بعد، فقد يكون بعضُ النقص منها.' : '');
    }

    public static function link(SalesAnswer $a): string
    {
        return route('companysales.index', ['company' => $a->question->companyId, 'metric' => $a->question->metric, 'period' => 'custom',
            'from' => $a->period->from(), 'to' => $a->period->to(), 'span' => $a->period->kind, 'compare' => $a->question->comparison], false);
    }

    /** من يقرأ هذه الأرقامَ من شاشتها، لا أكثر @return list<string> */
    private static function readers(string $companyId): array
    {
        $ids = [];
        foreach (User::with('role')->where('status', User::STATUS_ACTIVE)->orderBy('id')->get() as $u) {
            /** @var User $u */
            if (MirrorScope::hubCompanies($u, [$companyId]) !== []) $ids[] = (string) $u->id;
        }

        return $ids;
    }
}
