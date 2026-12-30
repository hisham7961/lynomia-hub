<?php

namespace App\Support\Insights\Strategy\Flow;

use App\Models\Strategy\ProcessLimit;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\WorthWatch;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use Illuminate\Support\Facades\DB;

/**
 * خبرٌ واحدٌ لكلِّ مرحلةٍ فيها ما جاوز مهلتَه، يُغلق حين لا يبقى فيها شيءٌ منه. وما لا مهلةَ له لا يُقال إنه متأخر.
 */
final class FlowWatch
{
    private const KEY = WorthWatch::DOMAIN . ':stage:';

    /** المرحلةُ في مفتاحٍ قصير: اسمُها عربيٌّ قد يطول */
    public static function place(string $companyId, string $module, string $stage): string
    {
        return "{$companyId}:{$module}:" . substr(hash('sha256', $stage), 0, 12);
    }

    /** ما له مهلةٌ في الشركات المفعَّلة، وما بقي له تنبيهٌ مفتوح @return list<string> */
    public static function places(): array
    {
        $q = ProcessLimit::query();
        $q->whereNull('ended_at')->whereIn('company_id', CompanyFeatures::onlyEnabled(SectionAccess::VALUE))->orderBy('id');
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('dedup_key', 'like', self::KEY . '%')->where('status', '!=', 'resolved')->orderBy('id')->pluck('subject');

        return array_values(array_unique([...$q->get()->map(fn (ProcessLimit $l) => self::place($l->company_id, $l->module, $l->stage))->all(), ...$open->map('strval')->all()]));
    }

    /** @return 'fine'|'raised'|'updated'|'reopened'|'unavailable' */
    public static function check(string $place): string
    {
        [$companyId, $module] = explode(':', $place);
        $limit = null;
        if (isset(Stages::ALL[$module]) && CompanyFeatures::on(SectionAccess::VALUE, $companyId)) {
            foreach (FlowBook::limits($companyId, $module) as $l) if (self::place($companyId, $module, $l->stage) === $place && in_array($l->stage, Stages::open($module), true)) $limit = $l;
        }
        $late = $limit === null ? 0 : FlowBook::lateIn($companyId, $module, $limit->stage, $limit->days);
        if ($limit === null || $late === 0) {
            AlertEngine::settle(self::KEY . $place);

            return 'fine';
        }

        return AlertEngine::raise(self::KEY . $place, ['title' => Stages::name($module) . ': جاوز المهلةَ في «' . $limit->stage . '» ' . Counted::of($late, 'record'), 'body' => 'المهلةُ المتفقُ عليها ' . Counted::of($limit->days, 'day') . '. ' . (Stages::waitsOnOthers($module, $limit->stage) ? 'ننتظر في هذه المرحلة غيرَنا.' : 'افتح القائمة وابدأ بالأقدم.'),
            'module' => $module, 'company_id' => $companyId, 'fields' => ['status'], 'severity' => 'medium', 'domain' => WorthWatch::DOMAIN, 'subject' => $place, 'link' => FlowDesk::link($companyId, $module), 'recipients' => [$limit->set_by], 'reopen_after_min' => 7 * 1440])['outcome'];
    }
}
