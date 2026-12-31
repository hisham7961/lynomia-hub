<?php

namespace App\Support\Platform\Approvals;

use App\Models\Approval;
use App\Models\ContractSigner;
use App\Models\SignRequest;
use App\Models\User;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **توقيعُ وثيقة الطلب: متى يُحسب حسماً؟** — ممّن يحقّ له الحسمُ من الشاشة وحدَه. وغيرُه يبقى توقيعُه على وثيقته
 * ويبقى الطلبُ على حاله.
 *
 * يُعرف الموقّعُ من بريده، وإليه يصل رمزُ الفتح. ومن لا حسابَ له يُحسب توقيعُه بحقّ من أنشأ الرابط: من يحسم
 * الطلبَ بنفسه له أن يرسله إلى خارجيٍّ يوقّعه، ومن لا يحسمه لا يفتح له الرابطُ باباً.
 */
final class SignedDecision
{
    /** لماذا لم يُحسب التوقيعُ حسماً */
    public const SAY = [
        'signer_no_right' => 'وقّع الوثيقةَ من لا يملك حسمَ هذا الطلب',
        'signer_unknown' => 'لا يُعرف من وقّع الوثيقة، ومن أنشأ رابطَها لا يملك حسمَ هذا الطلب',
        'signer_one_person' => 'الموقّعُ وصاحبُ الطلب، أو من وافق عليه قبله، لا يُعدّان شخصين: وضع أحدُهما كلمةَ مرور الآخر أو كتب بريدَه أو فتح حسابَه، أو فعل ذلك لهما شخصٌ ثالث. يعتمده غيرُه.',
    ];

    /**
     * أصحابُ التواقيع، الأخيرُ أوّلاً — وnull لمن لا حسابَ ببريده.
     *
     * @param  ?ContractSigner  $only  من رفض التوقيع؛ وعند الاكتمال كلُّ الموقّعين
     * @return Collection<int, User|null>
     */
    public static function signers(SignRequest $req, ?ContractSigner $only = null): Collection
    {
        $mails = ($only ? collect([$only]) : ContractSigner::where('request_id', $req->id)->where('role', 'موقّع')->orderByDesc('order')->orderBy('id')->get())
            ->map(fn (ContractSigner $s) => mb_strtolower(trim((string) $s->email)))->values();
        $people = User::query()->whereIn(DB::raw('LOWER(email)'), $mails->filter()->unique()->values()->all())->with('role')->orderBy('id')->get()
            ->keyBy(fn (User $u) => mb_strtolower((string) $u->email));

        return $mails->map(fn (string $m) => $m === '' ? null : $people->get($m));
    }

    /**
     * من يُحسب الحسمُ له، ومفتاحُ السبب إن لم يُحسب لأحد. وبلا شخصٍ ولا سبب: وقّعها من لا حسابَ له بحقّ من أنشأ الرابط،
     * فيُسأل عنه ما يُسأل عن الموقّع: من يعرف كلمةَ مرور صاحب الطلب لا يعتمده برابطٍ يرسله.
     *
     * @param  Collection<int, User|null>  $signers
     * @return array{?User, ?string}
     */
    public static function by(SignRequest $req, Approval $ap, Collection $signers, string $decision): array
    {
        if ($who = $signers->filter()->first(fn (User $u) => self::counts($u, $ap, $decision))) return [$who, null];
        $known = $signers->isNotEmpty() && ! $signers->contains(null);
        $sender = $known ? null : User::query()->with('role')->find($req->created_by);
        if (self::counts($sender, $ap, $decision)) return [null, null];
        if (collect([...$signers, $sender])->contains(fn (?User $u) => self::may($u, $ap))) return [null, 'signer_one_person'];

        return [null, $known ? 'signer_no_right' : 'signer_unknown'];
    }

    /** أيُحسب توقيعُه قراراً؟ له الحسمُ، وهو عند الاعتماد شخصٌ غيرُ صاحب الطلب وغيرُ من وافق قبله. والرفضُ لا يُجيز شيئاً فيُحسب */
    public static function counts(?User $u, Approval $ap, string $decision): bool
    {
        return self::may($u, $ap) && ($decision === 'reject' || (TwoPeople::oneOf($u, $ap) === null && ApprovalChain::apart($u, $ap)));
    }

    /** أيحسم هذا الشخصُ هذا الطلبَ؟ شروطُ الشاشة نفسُها: حسابٌ يدخل اليوم، وصلاحيةُ الاعتماد، والطلبُ في نطاقه وينتظره هو */
    public static function may(?User $u, Approval $ap): bool
    {
        return $u !== null && $u->status === User::STATUS_ACTIVE
            && ! ($u->expires_at && now()->toDateString() > substr((string) $u->expires_at, 0, 10))
            && hub_approval_waits_on($u, $ap)
            && hub_scope(DB::table('approvals')->whereNull('deleted_at')->where('id', $ap->id), 'approvals', $u)->exists();
    }
}
