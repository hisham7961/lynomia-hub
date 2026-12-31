<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Company;
use App\Models\Fabric\FabricEntityLink;
use App\Models\Fabric\ReconciliationCase;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Desk;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **ما ينتظر قراراً بين المصادر**: تنبيهٌ واحدٌ للشركة، لمن يقرّر فيها ويرى شيئاً منه. لا يذكر نوعاً ولا مبلغاً ولا عدداً،
 * فكلٌّ يفتح الشاشةَ على ما يراه هو.
 *
 * يُقال مرّةً، ويُقال ثانيةً بعد أسبوعٍ إن جدّ غيرُه، ويُغلق حين لا يبقى ما ينتظر أو تُطفأ القدرة.
 */
final class ReviewWatch
{
    /** `alert_instances.domain`، وبابُ قراءته في `MirrorAudience` */
    public const DOMAIN = 'fabric';

    private const AGAIN_AFTER_DAYS = 7;

    public static function key(string $company): string
    {
        return 'fabric.review:' . $company;
    }

    /** أهناك ما يُقال، أو ما قيل ولم يُغلق؟ */
    public static function isDue(): bool
    {
        return self::open() !== [] || self::waiting() !== [];
    }

    /** @return int كم شركةً فيها ما ينتظر */
    public static function tell(): int
    {
        $due = self::waiting();
        $names = Company::query()->whereIn('id', array_keys($due))->pluck('name_ar', 'id')->all();
        $due = array_intersect_key($due, $names);   // شركةٌ حُذفت لا يُنبَّه عنها
        $open = self::open();
        $deciders = $due === [] ? [] : self::deciders(array_keys($due));
        foreach ($due as $company => $newest) {
            $told = $open[self::key($company)] ?? null;
            // الوقتان بتوقيت المنشأة: جدولُ التنبيه يكتب بها
            $isAgain = $told !== null && ($at = CarbonImmutable::parse((string) $told))->addDays(self::AGAIN_AFTER_DAYS)->isPast() && $newest->greaterThan($at);
            if ($isAgain) AlertEngine::settle(self::key($company));
            $name = (string) $names[$company];
            AlertEngine::raise(self::key($company), [
                'title' => "في مصادر «{$name}» ما ينتظر قراراً", 'body' => 'ما قد يكون شيئاً واحداً عند مصدرين، أو مبالغ لا تتفق بين المتجر وأودو والدفع والبنك. لا يُربط شيء ولا يُقبل فرق حتى يقرر شخص.',
                'module' => 'fin', 'company_id' => $company, 'severity' => 'medium', 'domain' => self::DOMAIN, 'subject' => $name, 'link' => route('sourcereview.index', ['company' => $company], false),
                'recipients' => $deciders[$company] ?? [], 'reopen_after_min' => $isAgain ? 0 : AlertFindings::REOPEN_AFTER_MIN,
            ]);
        }
        foreach (array_diff(array_keys($open), array_map(self::key(...), array_keys($due))) as $key) AlertEngine::settle((string) $key);

        return count($due);
    }

    /** بعد قرارٍ في الشاشة: لم يبقَ ما ينتظر ⇐ يُغلق الآن لا بعد ساعة */
    public static function decided(string $company): void
    {
        try {
            if (self::waiting([$company]) === []) AlertEngine::settle(self::key($company));
        } catch (\Throwable $e) {
            report($e);   // القرارُ حُفظ، ويلحق به أمرُ الساعة
        }
    }

    /** @return array<string, string> ما قيل ولم يُغلق، ومتى قيل */
    private static function open(): array
    {
        return DB::table('alert_instances')->where('domain', self::DOMAIN)->whereNull('rule_id')->where('status', '!=', 'resolved')->orderBy('id')->pluck('first_at', 'dedup_key')->map('strval')->all();
    }

    /**
     * ما ينتظر قراراً في كلِّ شركة، ومتى جدّ آخرُه.
     *
     * @param  list<string>|null  $only
     * @return array<string, CarbonImmutable>
     */
    private static function waiting(?array $only = null): array
    {
        $on = FactScope::isReady() ? CompanyFeatures::onlyEnabled(FactScope::FEATURE, $only) : [];
        if ($on === []) return [];
        $asked = DB::table('fabric_entity_links')->whereIn('company_id', $on)->where('state', FabricEntityLink::PROPOSED)->whereNull('valid_to')->groupBy('company_id')->selectRaw('company_id, max(valid_from) as newest')->pluck('newest', 'company_id');
        $cases = DB::table('reconciliation_cases')->whereIn('company_id', $on)->whereIn('state', ReconciliationCase::WAITING)->where('reason', '!=', CaseDesk::NOT_YET)->groupBy('company_id')
            ->selectRaw('company_id, max(case when state = ? then moved_at else opened_at end) as newest', [ReconciliationCase::REOPENED])->pluck('newest', 'company_id');
        $its = [];
        foreach ($on as $company) {
            $newest = max((string) ($asked[$company] ?? ''), (string) ($cases[$company] ?? ''));
            if ($newest !== '') $its[$company] = CarbonImmutable::parse($newest, 'UTC');
        }

        return $its;
    }

    /**
     * من يقرّر في كلِّ شركةٍ ويرى شيئاً ممّا ينتظر فيها.
     *
     * @param  list<string>  $companies
     * @return array<string, list<string>>
     */
    private static function deciders(array $companies): array
    {
        $of = [];
        foreach (User::query()->with('role')->where('status', User::STATUS_ACTIVE)->tap(static fn ($q) => $q->orderBy('id'))->get() as $one) {
            foreach ($companies as $company) {
                if (Desk::mayDecide($one, $company) && array_sum(Desk::counts($one, $company)) + CaseDesk::counts($one, $company)['waiting'] > 0) $of[$company][] = (string) $one->id;
            }
        }

        return $of;
    }
}
