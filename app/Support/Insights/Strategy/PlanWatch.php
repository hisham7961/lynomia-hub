<?php

namespace App\Support\Insights\Strategy;

use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\User;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;

/**
 * تنبيهٌ واحد لصاحب الخطة: حان موعدُ مراجعتها، أو تأخر فيها منذ آخر مراجعة ما لم يكن متأخراً. يُغلق بتسجيل المراجعة
 * أو بزوال السبب أو بانتهاء الخطة أو إطفاء القدرة. ولا يسمّي ما تأخر: أسماؤه في الصفحة، بحقِّ من يفتحها.
 */
final class PlanWatch
{
    public const DOMAIN = 'strategy';

    /** عودةُ السبب خلال أسبوعٍ وقوعٌ واحد */
    private const REOPEN_MINUTES = 7 * 1440;

    /** @return 'off'|'fine'|'raised'|'updated'|'reopened'|'unavailable' */
    public static function check(Plan $p): string
    {
        $p = Plan::query()->find($p->id) ?? $p;
        $company = (string) $p->company_id;
        $key = self::DOMAIN . ":{$company}:{$p->id}";
        $v = $p->state === 'in_force' ? PlanDesk::inForce($p) : null;
        $owner = User::with('role')->find($v?->owner_id);
        if (! $owner instanceof User || ! PlanAccess::mayRead($owner, $company)) {
            AlertEngine::settle($key);

            return 'off';
        }
        $last = $p->reviews()->limit(1)->get()->get(0);
        $due = PlanPage::due($p, $last);
        $why = array_values(array_filter([$due['late'] ? "حان موعدُ مراجعتها ({$due['on']})." : null, self::slipped($owner, $p, $last) ? ($last === null ? 'فيها ما تأخر ولم تُراجَع بعد.' : 'تأخر فيها ما لم يكن متأخراً في آخر مراجعة.') : null]));
        if ($why === []) {
            AlertEngine::settle($key);

            return 'fine';
        }

        return AlertEngine::raise($key, ['title' => "راجع خطة «{$p->name}»", 'body' => implode(' ', $why), 'module' => 'okrs', 'company_id' => $company, 'severity' => 'medium', 'domain' => self::DOMAIN,
            'subject' => (string) $p->id, 'link' => route('strategy.show', $p->id, false), 'recipients' => [(string) $owner->id], 'reopen_after_min' => self::REOPEN_MINUTES])['outcome'];
    }

    /** النافذةُ في الشركات المفعَّلة، وما بقي له تنبيهٌ مفتوح @return list<Plan> */
    public static function plans(): array
    {
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', self::DOMAIN)->where('status', '!=', 'resolved')->select('subject');

        return Plan::query()->where(fn ($q) => $q->where('state', 'in_force')->whereIn('company_id', CompanyFeatures::onlyEnabled(PlanAccess::FEATURE, null)))->orWhereIn('id', $open)->orderBy('id')->get()->all();
    }

    /** أتأخر سطرٌ يراه صاحبُها ولم يكن متأخراً في آخر مراجعة؟ */
    private static function slipped(User $owner, Plan $p, ?PlanReview $last): bool
    {
        [$now, $was] = [PlanPage::now($owner, $p)['lines'], $last === null ? [] : PlanView::lines($owner, (string) $p->company_id, $last->lines)];

        return array_diff_key(PlanReviewing::asks($now), PlanReviewing::asks($was)) !== [];
    }
}
