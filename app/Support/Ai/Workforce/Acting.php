<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Law\EntityScope;
use App\Support\Platform\TwoPeople;

/**
 * **بمن يعمل الموظفُ الرقميّ:** حقُّ الشخص المسؤول الآن ∩ سقفُ النسخة المعتمدة ∩ شركةٌ واحدة.
 *
 * هويّةٌ في الذاكرة تُبنى من القاعدة عند كلِّ خطوة وتمرّ بها كلُّ قراءةٍ عبر `hub_can` و`hub_scope` و`hub_field_mode`. لا صفَّ لها في
 * `users`، و`exists` فيها كاذب، فلا تحسم اقتراحاً ولا اعتماداً (`TwoPeople::isPerson`). ودورُها عرضٌ فقط على وحدات مهاراته.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/{Actor,ActingFor,Who}.php
 */
final class Acting
{
    /** لماذا لا يصلح هذا الشخصُ أن يعمل عنه موظفٌ رقميٌّ في هذه الشركة الآن؟ null = يصلح */
    public static function unfit(?User $p, string $companyId): ?string
    {
        if ($p === null || ! TwoPeople::isPerson($p) || hub_is_client($p)) return 'الشخص المسؤول لم يعد له حساب نشط';
        if (! self::inCompany($p, $companyId)) return 'الشخص المسؤول لم تعد له هذه الشركة';
        if (! AskPolicy::canAsk($p)) return 'الشخص المسؤول لا يملك استعمال «اسأل Hub»';
        if (! hub_can($p, 'tasks', 'v')) return 'الشخص المسؤول لا يرى المهام';

        return null;
    }

    public static function inCompany(User $u, string $companyId): bool
    {
        $mine = hub_company_ids($u);

        return $mine === null || in_array($companyId, array_map('strval', $mine), true);
    }

    /** @param list<string> $skills @param ?string $officeId مكتبُه: يقرأ به ما اعتُمد له (`OfficeKnowledge`)، ولا يكتبه نموذج */
    public static function identity(User $p, string $companyId, array $skills, ?string $officeId = null): User
    {
        $matrix = [];
        foreach (Roles::reads($skills) as $m) {
            if (hub_can($p, $m, 'v')) $matrix[$m] = ['v' => 1, 'fieldsec' => hub_can($p, $m, 'fieldsec') ? 1 : 0];
        }
        // الملفُّ القانونيُّ يُفتح بإذنه: القراءةُ وحدَها، بلا كتابةٍ ولا خاصٍّ ولا اعتمادِ قواعد
        if (isset($matrix['companies']) && hub_can($p, 'companies', EntityScope::READ)) $matrix['companies'][EntityScope::READ] = 1;
        $role = new Role(['name' => 'موظف رقمي', 'scope' => $p->role?->scope, 'flags' => AskPolicy::canAsk($p) ? [AskPolicy::FLAG => 1] : [], 'matrix' => $matrix]);
        $role->field_rules = $p->role?->field_rules;
        $role->is_owner = false;

        $u = new User(['name' => 'موظف رقمي', 'email' => 'digital@service.invalid']);
        $u->forceFill(['id' => (string) $p->id, 'account_type' => 'internal', 'companies' => [$companyId], 'clients' => $p->clients, 'digital_office' => $officeId]);
        $u->setRelation('role', $role);
        // عضويّاتُه عند العملاء تُقرأ مرّةً لهذه الهويّة، لا مرّةً لكلِّ أداةٍ تسأل عنها (`hub_client_ids`)
        $u->setRelation('memberships', $p->relationLoaded('memberships') ? $p->memberships : $p->memberships()->get());

        return $u;
    }

    public static function of(AiDeploymentVersion $v, string $companyId): ?User
    {
        $p = User::query()->find($v->responsible_user_id);

        return $p === null ? null : self::identity($p, $companyId, (array) $v->skills, Offices::ready() ? AiDeployment::query()->whereKey($v->deployment_id)->value('office_id') : null);
    }

    /** ما يستطيع هذا الشخصُ أن يفوّضه من مهاراتٍ في هذه الشركة الآن @param list<string> $skills @param ?list<string> $stopped ما أُوقف فيها إن كان في اليد @return list<string> */
    public static function lends(User $p, string $companyId, array $skills, ?array $stopped = null): array
    {
        $skills = array_values(array_diff($skills, $stopped ?? SkillBook::stopped($companyId)));
        // كلُّ وحداتها لا بعضُها: مهارةٌ بنصف ما تقرؤه تكتب «غير معلوم» عمّا هو معلوم
        $skills = array_values(array_filter($skills, fn (string $s) => array_filter(Roles::modules([$s]), fn (string $m) => ! hub_can($p, $m, 'v')) === []));
        $as = self::identity($p, $companyId, $skills);

        return array_values(array_intersect($skills, array_keys(AskToolRegistry::current()->offered($as, AskTools::catalog($as), only: $skills))));
    }
}
