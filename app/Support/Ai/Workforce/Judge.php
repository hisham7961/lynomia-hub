<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Platform\CompanyFeatures;

/**
 * **الحكمُ قبل كلِّ خطوة، من القاعدة لا من الذاكرة.** الترتيبُ مقصود: المحظورُ أوّلاً فلا يُسأل عن حقٍّ فيه، ثم ما يوقف
 * الكلّ، ثم الشروطُ المعتمدة، ثم حقُّ الشخص المسؤول الآن، ثم المهارةُ والمستوى.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Governance/Resolver.php
 */
final class Judge
{
    public const FEATURE = 'workforce.digital';

    public static function of(string $deploymentId, string $act, ?string $skill = null): Verdict
    {
        if (isset(Acts::NEVER[$act])) return Verdict::no('never', Acts::NEVER[$act] . ': لا يفعله موظف رقمي أبداً');
        if (! isset(Acts::LEVELS[$act])) return Verdict::no('unknown_act', 'فعلٌ غيرُ معروف');

        $d = AiDeployment::query()->find($deploymentId);
        if ($d === null) return Verdict::no('not_employed', 'هذا الموظف الرقمي غير موجود');
        $company = (string) $d->company_id;
        if (! CompanyFeatures::on(self::FEATURE, $company)) return Verdict::no('off', 'قدرة «الموظفون الرقميون» مطفأة لهذه الشركة');
        if (($h = HoldBook::over($d)) !== null) return Verdict::no('held', 'موقوف (' . HoldBook::SCOPES[$h->scope] . '): ' . $h->why);

        $v = $d->version_id === null ? null : AiDeploymentVersion::query()->find($d->version_id);
        if ($d->state !== 'active' || $v === null || $v->state !== 'approved') return Verdict::no('not_employed', 'لا نسخة شروط معتمدة سارية');
        if (! hash_equals((string) $v->digest, $v->seal())) return Verdict::no('not_employed', 'شروط النسخة تغيّرت بعد اعتمادها — اعتمد نسخة جديدة');

        $p = User::query()->find($v->responsible_user_id);
        if ($p === null || ($no = Acting::unfit($p, $company)) !== null) return Verdict::no('person', $no ?? 'الشخص المسؤول غير موجود');
        // ما يقترحه أو يبدؤه مهمّةٌ جديدة: لا يقترح باسم من لا يملك إنشاءها
        if (in_array($act, [Acts::PROPOSE, Acts::OWN_ROUND], true) && ! hub_can($p, 'tasks', 'a')) return Verdict::no($act === Acts::PROPOSE ? 'level' : 'person', 'الشخص المسؤول لا ينشئ المهام');
        if ($act === Acts::OWN_ROUND && hub_needs_approval($p, 'tasks', 'a')) return Verdict::no('person', 'إنشاء المهام في دور الشخص المسؤول يمرّ بالموافقات، فلا تبدأ دورة وحدها');

        $lent = Acting::lends($p, $company, (array) $v->skills);
        if ($lent === []) return Verdict::no('person', 'الشخص المسؤول لا يرى الآن ما تقرؤه مهاراته، أو أن مصدرها مطفأ');
        if ($act === Acts::READ) {
            if ($skill === null || ! in_array($skill, (array) $v->skills, true)) return Verdict::no('terms', 'هذه المهارة ليست في شروطه المعتمدة');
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
