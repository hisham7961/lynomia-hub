<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\AiHold;
use App\Models\AiOffice;
use App\Models\AiRun;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Once;

/**
 * **الحكمُ قبل كلِّ خطوة، من القاعدة لا من الذاكرة.** الترتيبُ مقصود: المحظورُ أوّلاً فلا يُسأل عن حقٍّ فيه، ثم ما يوقف
 * الكلّ، ثم الشروطُ المعتمدة، ثم حقُّ الشخص المسؤول الآن، ثم المهارةُ والمستوى.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Governance/Resolver.php
 */
final class Judge
{
    public const FEATURE = 'workforce.digital';

    public static function of(string $deploymentId, string $act, ?string $skill = null, ?AiRun $run = null): Verdict
    {
        return self::many([$deploymentId], $act, $skill, $run)[$deploymentId];
    }

    /**
     * الحكمُ على دفعةٍ معاً: كلُّ ما يُقرأ يُقرأ الآن من القاعدة مرّةً للدفعة، وما يملكه الشخصُ المسؤول يُحسب مرّةً له في شركته ومهاراته.
     *
     * @param  list<string>  $ids
     * @param  ?AiRun  $run  الجولةُ التي يُسأل عنها: ما أخذ مكانَه من التفويض لا يوقفه بلوغُ حدّه
     * @return array<string, Verdict>
     */
    public static function many(array $ids, string $act, ?string $skill = null, ?AiRun $run = null): array
    {
        if (isset(Acts::NEVER[$act])) return array_fill_keys($ids, Verdict::no('never', Acts::NEVER[$act] . ': لا يفعله موظف رقمي أبداً'));
        if (! isset(Acts::LEVELS[$act])) return array_fill_keys($ids, Verdict::no('unknown_act', 'فعلٌ غيرُ معروف'));

        $all = AiDeployment::query()->findMany($ids)->keyBy('id');
        $on = CompanyFeatures::onlyEnabled(self::FEATURE, $all->pluck('company_id')->map('strval')->unique()->values()->all());
        $holds = HoldBook::overMany($all);
        $versions = AiDeploymentVersion::query()->findMany($all->pluck('version_id')->filter()->unique()->values()->all())->keyBy('id');
        $people = User::query()->with(['role', 'memberships'])->findMany($versions->pluck('responsible_user_id')->filter()->unique()->values()->all())->keyBy('id');
        $offices = Offices::ready() ? AiOffice::query()->with('responsible.role')->findMany($all->pluck('office_id')->filter()->unique()->values()->all())->keyBy('id') : collect();
        $stops = SkillBook::stoppedIn(array_values($all->pluck('company_id')->map('strval')->unique()->all()));
        $mandates = Mandates::whyNotMany($all, $run);
        $once = new Once;
        $out = [];
        foreach ($ids as $id) {
            $d = $all->get($id);
            $v = $versions->get((string) $d?->version_id);
            $out[$id] = $d === null ? Verdict::no('not_employed', 'هذا الموظف الرقمي غير موجود')
                : self::judge($d, in_array((string) $d->company_id, $on, true), $holds[$id] ?? null, filled($d->office_id ?? null) ? self::office($offices->get($d->office_id), (string) $d->company_id) : null, $v, $people->get((string) $v?->responsible_user_id), $act, $skill, $once, $stops[(string) $d->company_id] ?? [], $mandates[$id] ?? null);
        }

        return $out;
    }

    /** مكتبٌ بلا مسؤولٍ يصلح الآن لا يعمل من فيه */
    private static function office(?AiOffice $o, string $companyId): ?string
    {
        return $o === null || $o->state !== 'open' || (string) $o->company_id !== $companyId ? 'مكتبه مغلق أو غير موجود' : Offices::unfit($o->responsible, $companyId);
    }

    /** @param list<string> $stops مهاراتٌ أُوقفت لشركته كلِّها */
    private static function judge(AiDeployment $d, bool $on, ?AiHold $h, ?string $office, ?AiDeploymentVersion $v, ?User $p, string $act, ?string $skill, Once $once, array $stops, ?string $mandate): Verdict
    {
        $company = (string) $d->company_id;
        if (! $on) return Verdict::no('off', 'قدرة «الموظفون الرقميون» مطفأة لهذه الشركة');
        if ($h !== null) return Verdict::no('held', 'موقوف (' . HoldBook::SCOPES[$h->scope] . '): ' . $h->why);
        if ($office !== null) return Verdict::no('person', $office);
        if ($d->state !== 'active' || $v === null || $v->state !== 'approved') return Verdict::no('not_employed', 'لا نسخة شروط معتمدة سارية');
        if ($mandate !== null) return Verdict::no('mandate', $mandate);
        if (! hash_equals((string) $v->digest, $v->seal())) return Verdict::no('not_employed', 'شروط النسخة تغيّرت بعد اعتمادها — اعتمد نسخة جديدة');

        if ($p === null || ($no = $once->of("fit:{$p->id}:{$company}", fn () => Acting::unfit($p, $company))) !== null) return Verdict::no('person', $no ?? 'الشخص المسؤول غير موجود');
        // ما يقترحه أو يبدؤه مهمّةٌ جديدة: لا يقترح باسم من لا يملك إنشاءها
        if (in_array($act, [Acts::PROPOSE, Acts::OWN_ROUND], true) && ! hub_can($p, 'tasks', 'a')) return Verdict::no($act === Acts::PROPOSE ? 'level' : 'person', 'الشخص المسؤول لا ينشئ المهام');
        if ($act === Acts::OWN_ROUND && hub_needs_approval($p, 'tasks', 'a')) return Verdict::no('person', 'إنشاء المهام في دور الشخص المسؤول يمرّ بالموافقات، فلا تبدأ دورة وحدها');

        $skills = (array) $v->skills;
        if ($skills !== [] && array_diff($skills, $stops) === []) return Verdict::no('person', 'أُوقفت مهاراته كلها في هذه الشركة');
        $lent = $once->of("lends:{$p->id}:{$company}:" . implode(',', $skills), fn () => Acting::lends($p, $company, $skills, $stops));
        if ($lent === []) return Verdict::no('person', 'الشخص المسؤول لا يرى الآن ما تقرؤه مهاراته، أو أن مصدرها مطفأ');
        if ($act === Acts::READ) {
            if ($skill === null || ! in_array($skill, $skills, true)) return Verdict::no('terms', 'هذه المهارة ليست في شروطه المعتمدة');
            if (in_array($skill, $stops, true)) return Verdict::no('skill', 'أُوقفت هذه المهارة في هذه الشركة: ' . Roles::skill($skill));
            if (! in_array($skill, $lent, true)) return Verdict::no('skill', 'هذه المهارة غير متاحة الآن: ' . Roles::skill($skill));
        }
        if ($v->level > Acts::MAX_LEVEL || $v->level < Acts::LEVELS[$act]) return Verdict::no('level', 'مستواه المعتمد لا يبلغ هذا الفعل');

        return Verdict::yes();
    }

    /** لماذا لا يُنادى نموذجٌ الآن؟ شروطُ «اسأل Hub» نفسُها وغرضُه نفسُه، إلا الأدوات: الخادمُ هو من يقرأ */
    public static function modelWhyNot(): ?string
    {
        if (! \App\Support\Ai\Gateway\AiGateway::enabled()) return 'بوابة النماذج غير مهيّأة';
        if (! \App\Support\Ai\Gateway\AiGateway::probePassed()) return 'لم يُفحص الاتصال ببوابة النماذج على الإعداد الحالي';
        if (! hub_capability(AskPolicy::CAPABILITY)) return 'لم يُثبت توليد النماذج بعد';

        return Mind::profile() === null ? 'لا نموذج صالح في غرض «' . AskPolicy::profileKey() . '»' : null;
    }
}
