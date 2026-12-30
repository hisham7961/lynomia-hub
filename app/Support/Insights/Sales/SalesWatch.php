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
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **راصدُ انخفاض المبيعات** — قاعدةٌ معلنةٌ لا نموذج: آخرُ ٢٨ يوماً مكتملاً مقابل ٢٨ قبلها
 * (أربعةُ أسابيعَ مقابل أربعة، فلا تُقارَن جُمعةٌ بأحد). بلغ النقصُ العتبةَ ⇒ تنبيهٌ واحدٌ للشركة واقتراحُ مهمّةٍ واحد.
 *
 * والمجهولُ لا يُنبّه ولا يُشفي: استيرادٌ متأخّرٌ أو سعرُ صرفٍ ناقصٌ يُبقي التنبيهَ على حاله. والحسابُ كلُّه في `SalesMetrics`.
 */
final class SalesWatch
{
    public const FEATURE = 'sales.decline_watch';
    public const DAYS = 28;
    public const DOMAIN = 'sales';
    public const DEFAULT_DROP = 15;

    /** تذبذبٌ حول العتبة خلال أسبوعٍ وقوعٌ واحدٌ لا جرسٌ كلَّ يومين */
    private const REOPEN_MINUTES = 7 * 1440;

    public static function threshold(): int
    {
        return max(1, min(90, (int) setting('sales.watch_drop_pct', (string) self::DEFAULT_DROP)));
    }

    public static function key(string $companyId): string
    {
        return 'sales.decline:' . $companyId;
    }

    public static function question(string $companyId, string $metric, ?string $by = 'product'): SalesQuestion
    {
        $end = CarbonImmutable::now(config('app.timezone'))->startOfDay()->subDay();

        return new SalesQuestion($metric, $companyId, $end->subDays(self::DAYS - 1), $end, by: $by, limit: 10);
    }

    /** @return array{outcome: string, pct: ?string, metric: ?string} outcome: off · unknown · fine · raised · updated · reopened · unavailable */
    public static function check(string $companyId): array
    {
        $company = Company::query()->find($companyId);
        if ($company === null || ! CompanyFeatures::on(self::FEATURE, $companyId)) return ['outcome' => 'off', 'pct' => null, 'metric' => null];
        $a = self::reading($companyId);
        if ($a === null) return ['outcome' => 'unknown', 'pct' => null, 'metric' => null];

        $out = ['pct' => $a->pct, 'metric' => $a->question->metric];
        if (BigDecimal::of((string) $a->pct)->isGreaterThan(-self::threshold())) {
            AlertEngine::settle(self::key($companyId));
            ProposalService::withdrawAction(SalesFollowUp::KIND, $companyId);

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

    /** أوامرُ البيع أوّلاً، والفواتيرُ لمن لا يستعمل الأوامر. وبلا نسبةٍ معلومةٍ لا حكم. */
    private static function reading(string $companyId): ?SalesAnswer
    {
        foreach ([MetricRegistry::CONFIRMED, MetricRegistry::INVOICED] as $metric) {
            $a = SalesMetrics::compareForCompany($companyId, self::question($companyId, $metric));
            if ($a->state === 'ok' && $a->pct !== null) return $a;
        }

        return null;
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
            . ($names === [] ? '' : ' أكبرُ ما نقص: ' . implode('، ', $names) . '.');
    }

    public static function link(SalesAnswer $a): string
    {
        return route('companysales.index', ['company' => $a->question->companyId, 'metric' => $a->question->metric, 'period' => 'custom',
            'from' => $a->period->from(), 'to' => $a->period->to()], false);
    }

    /** من يقرأ هذه الأرقامَ من شاشتها، لا أكثر @return list<string> */
    private static function readers(string $companyId): array
    {
        return User::query()->with('role')->where('status', User::STATUS_ACTIVE)->orderBy('id')->get()
            ->filter(fn (User $u) => MirrorScope::hubCompanies($u, [$companyId]) !== [])->map(fn (User $u) => (string) $u->id)->values()->all();
    }
}
