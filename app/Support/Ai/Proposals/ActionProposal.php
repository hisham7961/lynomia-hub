<?php

namespace App\Support\Ai\Proposals;

use App\Models\AiProposal;
use App\Models\User;

/**
 * **اقتراحٌ يفعل شيئاً بعد اعتماده** (مهمّةُ متابعة مثلاً) بدل أن يغيّر حقلاً في سجلّ.
 *
 * الطابورُ والقفلُ والأثرُ والانتهاءُ والدقّةُ كلُّها في `ProposalService`، وهنا ما يخصّ الفعلَ وحدَه.
 * وعلى المستوى L3: لا شيءَ يقع قبل اعتماد إنسانٍ يملك صلاحيتَه، ولا شيءَ يغادر Hub.
 */
interface ActionProposal
{
    /** أيملك هذا الإنسانُ أن يعتمد أو يرفض؟ يُسأل عند العرض وعند القرار كليهما */
    public function canAct(User $u, AiProposal $p): bool;

    /** ما سيقع لو اعتُمد، بجملةٍ يفهمها قارئُ البطاقة */
    public function summary(AiProposal $p): string;

    /** أين يُقرأ الدليلُ كاملاً */
    public function url(AiProposal $p): ?string;

    /** لماذا لم يعد الاقتراحُ قائماً (زال شرطُه مثلاً)؟ null = قائم */
    public function stale(AiProposal $p): ?string;

    /**
     * التنفيذُ داخل معاملة الاعتماد. والرجوعُ نصٌّ يُحفظ أثراً لما وقع (معرّفُ المهمّة مثلاً).
     *
     * @param  array<string, mixed>  $input  ما عدّله المعتمِد
     * @return array{ok: bool, why?: string, value?: string}
     */
    public function apply(User $u, AiProposal $p, array $input): array;
}
