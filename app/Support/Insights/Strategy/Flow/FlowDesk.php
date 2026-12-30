<?php

namespace App\Support\Insights\Strategy\Flow;

use App\Models\Company;
use App\Models\Strategy\ProcessLimit;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\Remediation;
use App\Support\Platform\Counted;
use Illuminate\Support\Facades\DB;

/**
 * ما يكتبه الناسُ عن عملية: كم يبقى العملُ في كلِّ مرحلةٍ منها. وما عداه يُحسب ولا يكتبه أحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Operations/Agreements.php
 */
final class FlowDesk
{
    use Refuses;

    public const AUDIT_ACTION = 'مهلة المراحل';

    /** أطولُ مهلةٍ بالأيام */
    public const MOST = 365;

    /**
     * يحفظ ما غيّره الكاتبُ وحدَه: `was` ما كانت عليه المهلةُ يومَ فتح الصفحة، فلا يُعيد ما غيّره غيرُه بعدها
     *
     * @param  list<array{stage: string, days: ?int, was: ?int}>  $limits  وdays فارغةً تُلغي المهلة
     * @return int كم مهلةً تغيّرت
     */
    public static function limits(User $u, string $companyId, string $module, array $limits): int
    {
        SectionAccess::demandWrite(SectionAccess::VALUE, $u, $companyId);
        self::demandModule($u, $companyId, $module);
        foreach ($limits as $l) self::refuse(! in_array($l['stage'], Stages::open($module), true), 'اختر المرحلةَ من القائمة.', 'limits');
        $changed = DB::transaction(function () use ($u, $companyId, $module, $limits) {
            Company::query()->whereKey($companyId)->lockForUpdate()->value('id');
            $changed = [];
            foreach ($limits as ['stage' => $stage, 'days' => $days, 'was' => $was]) {
                $now = FlowBook::limits($companyId, $module)[$stage] ?? null;
                if ($days === $was || $now?->days === $days) continue;
                self::refuse($now?->days !== $was, "غيّر غيرُك مهلةَ «{$stage}» بعد أن فتحتَ الصفحة. راجعها ثم احفظ.", 'limits');
                $now?->update(['ended_at' => now(), 'ended_by' => $u->id]);
                $of = ['company_id' => $companyId, 'module' => $module, 'stage' => $stage];
                if ($days !== null) ProcessLimit::query()->create($of + ['version' => 1 + (int) ProcessLimit::query()->where($of)->max('version'), 'days' => $days, 'set_by' => $u->id]);
                hub_audit(self::AUDIT_ACTION, $module, null, hub_fit(Stages::name($module) . "، «{$stage}»: " . ($days === null ? 'أُلغيت المهلة' : 'المهلةُ ' . Counted::of($days, 'day')), 300), ['company_id' => $companyId, 'before' => ['days' => $now?->days], 'after' => ['days' => $days]]);
                $changed[] = $stage;
            }

            return $changed;
        });
        foreach ($changed as $stage) FlowWatch::check(FlowWatch::place($companyId, $module, $stage));

        return count($changed);
    }

    /** مهمةٌ واحدة لما جاوز مهلتَه في مرحلة @return array{task: Task, created: bool} */
    public static function task(User $u, string $companyId, string $module, string $stage): array
    {
        // ومن لا يقرأ هذه العمليةَ يردّه `one` بـ٤٠٤
        $s = collect(FlowBook::one($u, $companyId, $module, 30)['stages'])->firstWhere('name', $stage);
        if ($s === null || $s['late'] === 0) throw self::no('لا شيءَ جاوز المهلةَ في هذه المرحلة الآن.', 'stage');

        return Remediation::open(['kind' => 'process', 'module' => $module, 'record' => null, 'key' => 'process:' . FlowWatch::place($companyId, $module, $stage), 'title' => Stages::name($module) . ": ما جاوز المهلةَ في «{$stage}»",
            'body' => 'المهلةُ ' . Counted::of($s['limit'], 'day') . '، وجاوزها ' . Counted::of($s['late'], 'record') . '. ابدأ بالأقدم، ثم انظر لماذا يقف العملُ هنا.', 'company_id' => $companyId, 'project_id' => null, 'name' => Stages::name($module), 'link' => self::link($companyId, $module)], [], $u);
    }

    /** صفحةُ العملية، والشركةُ في الرابط: بها يُعرف من يقرأ إشعارَها */
    public static function link(string $companyId, string $module): string
    {
        return route('processes.show', [$module, 'company' => $companyId], false);
    }

    private static function demandModule(User $u, string $companyId, string $module): void
    {
        abort_unless(in_array($module, FlowBook::open($u, $companyId), true), 404);
    }
}
