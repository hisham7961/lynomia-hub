<?php

namespace App\Support\Ai\Research\Law;

use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Assist\DraftAssistant;
use App\Support\Ai\FollowUp\FollowUp;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Privacy\Classification;
use App\Support\Ai\Routing\AiPurposes;
use App\Support\Law\EntityScope;
use App\Support\Law\Rules\RuleScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Str;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Research/{RuleDrafter,ClauseWriter,ChangeExplainer}.php
 *
 * بابُ المساعدة في الصياغة: لمن يكتب القواعد، في شركةٍ شغّلتها، وبالنداء المحكوم نفسِه (سياستُه وميزانيتُه ومفتاحُ إيقافه). لا يعرف
 * النموذجُ عن الشركة شيئاً: يصله نصُّ صفحةٍ معلنة، أو طلبُ بندٍ كتبه إنسان. ولا يوقّع ولا يعتمد ولا يعدّل قاعدة.
 */
final class LawDrafting
{
    public const FEATURE = 'law.drafting';

    public static function denied(?User $u): ?string
    {
        return match (true) {
            ! RuleScope::writes($u) => 'المساعدةُ في الصياغة لمن يكتب القواعد القانونية',
            ! SchemaCache::hasColumn('law_rule_versions', 'drafted') => 'لم تكتمل ترقيةُ النظام بعد',
            self::company($u) === null => 'المساعدةُ في الصياغة غيرُ مفعَّلةٍ لشركاتك',
            ! DraftAssistant::ready($u) => 'المساعدُ غيرُ متاحٍ لحسابك الآن',
            default => null,
        };
    }

    public static function may(?User $u): bool
    {
        return self::denied($u) === null;
    }

    /** الشركةُ التي يُحسب عليها الاستهلاك: أولى شركاته المفعَّلة */
    private static function company(?User $u): ?string
    {
        return CompanyFeatures::onlyEnabled(self::FEATURE, EntityScope::companyIds($u))[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: true, json: array<array-key, mixed>}|array{ok: false, message: string}
     */
    public static function ask(User $u, string $system, array $payload, int $out, string $what): array
    {
        if (($no = self::denied($u)) !== null) return ['ok' => false, 'message' => $no];
        $profile = DraftAssistant::profile();
        if ($profile === null) return ['ok' => false, 'message' => AskFailures::message(AskFailures::MODEL_UNAVAILABLE)];
        $auth = GovernedCompletion::authorize($u, $profile, AiPurposes::ASSIST, "law-{$what}:" . Str::uuid());
        if (! $auth['ok']) return ['ok' => false, 'message' => AskFailures::message((string) $auth['code'])];
        $gc = GovernedCompletion::open($profile, $auth['gov'], ['feature' => AiPurposes::ASSIST, 'max_calls' => 1, 'max_output' => $out, 'in_tokens' => 7000])->forCompany(self::company($u));
        $res = FollowUp::call($gc->carrying(Classification::CONFIDENTIAL), $system, $payload);
        if (! $res['ok']) return ['ok' => false, 'message' => AskFailures::message($res['code'])];
        // سُحب حقُّه والنموذجُ يكتب: لا يصله شيء
        $now = User::find($u->id);

        return self::may($now) ? ['ok' => true, 'json' => $res['json']] : ['ok' => false, 'message' => 'تغيّرت صلاحياتُك أثناء القراءة'];
    }

    /** ما أُسقط من سطورٍ تخاطب مساعداً، وما أُسقط ممّا قاله النموذج */
    public static function dropped(int $orders, int $unproven): string
    {
        return ($unproven > 0 ? " وأُسقط {$unproven} ممّا اقترحه لأنّ مقطعَه أو رقمَه ليس في النصّ." : '') . ($orders > 0 ? " ولم يُرسل {$orders} من أسطر الصفحة لأنّها تخاطب مساعداً لا قارئ: انظر الصفحةَ بنفسك." : '');
    }
}
