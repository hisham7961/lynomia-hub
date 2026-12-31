<?php

namespace App\Support\Law;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\Document;
use App\Models\GovernanceAct;
use App\Models\LegalCase;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Documents\Privilege;
use App\Support\Law\Facts\FactBook;

/**
 * ما يُفعل من صفحات الملف القانوني، في الويب والجوال معاً: الفعلُ بحقوله، وما يُقال بعده، وأيُّها يسبقه تأكيدُ الهوية.
 * والحقُّ والمنطقُ في مكاتبها (`EntityDesk` و`LinkDesk` و`GrantDesk` و`FactBook` و`CaseCosts` و`ActDesk` و`Dividends` و`Documents\Privilege`).
 */
final class LawActions
{
    private const SAID = [
        'save' => 'حُفظ', 'propose' => 'اقتُرح الربط. لا يفتح الملفَّ لأحدٍ حتى يتحقّق منه غيرُك.', 'verify' => 'تُحقِّق من الربط، وفُتح الملفُّ لمن يقرأ ملفَّ هذه الشركة', 'unlink' => 'انتهى الربط، وبقي سببُه في السجل',
        'give' => 'مُنح الوصول', 'discard' => 'حُذفت المسودة',
        'ask' => 'طُلب الاعتماد. يحسمه من هذه الصفحة من لم يكتب المحضر.', 'cancel' => 'طُلب الإلغاء. يبقى المحضرُ معتمداً حتى يُحسم.', 'pay' => 'كُتبت الدفعة', 'unpay' => 'أُزيلت الدفعة، وبقي سببُها في السجل',
        'new' => 'كُتبت الحقيقة', 'change' => 'كُتب التغيير، وانتهت التي قبلها ليلةَ بدايته', 'correct' => 'صُحِّحت، والقديمةُ باقيةٌ في السجل', 'end' => 'انتهت في يومها', 'withdraw' => 'سُحبت، وبقي سببُها في السجل', 'check' => 'تُحقِّق منها',
        'mark' => 'صارت الورقةُ سريةً مهنياً، فلا يعرف بها إلا حاملُ إذنها', 'lift' => 'رُفعت السريةُ المهنية، فيرى الورقةَ كلُّ من يرى سجلَّها',
        'add' => 'كُتبت الكلفة', 'remove' => 'خرج السطرُ من الكلفة، وبقي سببُه في السجل',
    ];

    // ── ما يسبقه تأكيدُ الهوية ──

    /**
     * ما يفتح الملفَّ لغيره أو يغلقه عنه. يُسأل بعد الحقّ وقبل الكتابة: من لا يحمله يُردّ هنا، ومن سيُردّ لغير ذلك لا يُطلب منه رمز،
     * وردُّ اقتراحٍ لا يسأل.
     *
     * @param  array<string, mixed>  $in
     */
    public static function entityAsksWho(User $u, LegalEntity $e, string $do, array $in): bool
    {
        if (in_array($do, ['give', 'take'], true)) {
            abort_unless(EntityScope::mayGrant($u, $e), 403, 'منحُ الوصول وسحبُه لحامل إذنه');

            return true;
        }
        if (! in_array($do, ['propose', 'verify', 'unlink'], true)) return false;
        abort_unless(EntityScope::mayWrite($u, $e), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');
        if ($do === 'propose') return EntityScope::onCompany($u, hub_str($in['company'] ?? null), EntityScope::WRITE);
        $l = $e->links()->whereKey(hub_str($in['link'] ?? null))->firstOrFail();

        return $do === 'verify' ? LinkDesk::unverifiable($u, $l) === null : $l->state === 'verified';
    }

    /** واعتمادُ محضرٍ أو إلغاؤه. والطلبُ والردُّ لا يسألان، ولا ما تغيّر بعد طلبه: يُطوى ولا يُعتمد */
    public static function actAsksWho(User $u, GovernanceAct $a, string $do): bool
    {
        $now = $do === 'approve' ? ActDesk::pending($a) : null;
        if ($now === null) return false;
        $why = ActDesk::whyNotApprove($u, $a, $now['ap']);
        abort_if($why !== null, 403, (string) $why);

        return ! $now['stale'];
    }

    /** ورفعُ السرية المهنية: من بعده يرى الورقةَ كلُّ من يرى سجلَّها. ووضعُها لا يسأل */
    public static function paperAsksWho(User $u, Document|Attachment $paper, string $do): bool
    {
        if ($do !== 'lift') return false;
        abort_unless(Privilege::mayLift($u, ...Privilege::on($paper)), 403, 'رفعُ السرية المهنية لحامل إذنها على ما يعدّله');

        return true;
    }

    // ── الفعل ──

    /** @param array<string, mixed> $in @return array{0: LegalEntity, 1: string} */
    public static function start(User $u, array $in): array
    {
        $company = hub_str($in['company'] ?? null);
        $for = $company === '' ? null : (EntityScope::onCompany($u, $company, EntityScope::WRITE) ? EntityScope::company($u, $company) : abort(404, EntityScope::GONE));

        return [EntityDesk::create($u, $in, $for), $for === null ? 'بدأ الملفّ. اكتب من يملك الكيان، ثم اربطه بشركته.' : 'بدأ الملفّ، واقتُرح ربطُه بالشركة. يفتحه لأهلها من يتحقّق من الربط.'];
    }

    /** @param array<string, mixed> $in */
    public static function onEntity(User $u, LegalEntity $e, string $do, array $in): string
    {
        $s = self::words($in);
        if ($do === 'take') {
            $left = GrantDesk::takeBack($u, $e, $s('grant'), $s('reason'));

            return 'سُحب الوصول.' . ($left === [] ? '' : ' وما أعطاه هو باقٍ، فراجعه: ' . implode('، ', $left) . '.');
        }

        return self::tell($do, match ($do) {
            'save' => fn () => EntityDesk::update($u, $e, $in, $s('how') === 'change' ? $s('from') : null, $s('reason')),
            'propose' => fn () => LinkDesk::propose($u, $e, $s('company'), $s('basis')),
            'verify' => fn () => LinkDesk::verify($u, $e, $s('link'), $s('seen')),
            'unlink' => fn () => LinkDesk::end($u, $e, $s('link'), $s('reason')),
            'give' => fn () => GrantDesk::give($u, $e, ['user' => $s('user'), 'purpose' => $s('purpose'), 'from' => $s('from'), 'until' => $s('until'), 'areas' => array_values(array_filter(array_map(hub_str(...), (array) ($in['areas'] ?? []))))]),
            'discard' => fn () => EntityDesk::discard($u, $e),
            default => null,
        });
    }

    /** @param array<string, mixed> $in @return array{0: LegalEntityFact, 1: string} */
    public static function onFact(User $u, LegalEntity|Company $x, string $do, array $in): array
    {
        $s = self::words($in);
        $said = ['from' => $s('from'), 'to' => $s('to'), 'source' => $s('source'), 'note' => $s('note')];
        $value = (array) ($in['value'] ?? []);
        $f = match ($do) {
            // مقترحُ الذكاء يُكتب من صفِّه، فيُطوى الاقتراحُ به
            'new' => FactBook::record($u, $x, $s('key'), $value, $said, $s('fact') ?: null),
            'change' => FactBook::record($u, $x, $s('key'), $value, $said, $s('fact')),
            'correct' => FactBook::record($u, $x, $s('key'), $value, $said, $s('fact'), true, $s('reason')),
            'end' => FactBook::end($u, $x, $s('fact'), $s('last_day'), $s('note') ?: null),
            'withdraw' => FactBook::withdraw($u, $x, $s('fact'), $s('reason')),
            'verify' => FactBook::verify($u, $x, $s('fact')),
            default => abort(422),
        };

        return [$f, self::SAID[$do === 'verify' ? 'check' : $do]];
    }

    /** @param array<string, mixed> $in */
    public static function onCase(User $u, LegalCase $c, string $do, array $in): string
    {
        $s = self::words($in);

        return self::tell($do, match ($do) {
            'add' => fn () => CaseCosts::add($u, $c, array_intersect_key($in, array_flip(['kind', 'document', 'amount', 'currency', 'spent_on', 'note', 'replaces', 'apart']))),
            'remove' => fn () => CaseCosts::remove($u, $c, $s('line'), $s('reason')),
            default => null,
        });
    }

    /** @param array<string, mixed> $in */
    public static function onAct(User $u, GovernanceAct $a, string $do, array $in): string
    {
        $s = self::words($in);
        if ($do === 'approve' || $do === 'reject') return ActDesk::decide($u, $a, $do === 'approve', $do === 'approve' ? $s('seen') : '', $do === 'reject' ? $s('note') : '');

        return self::tell($do, match ($do) {
            'ask' => fn () => ActDesk::ask($u, $a, GovernanceAct::APPROVED),
            'cancel' => fn () => ActDesk::ask($u, $a, GovernanceAct::CANCELLED, $s('reason')),
            'pay' => fn () => Dividends::pay($u, $a, array_intersect_key($in, array_flip(['owner', 'document', 'amount', 'paid_on', 'reference']))),
            'unpay' => fn () => Dividends::remove($u, $a, $s('line'), $s('reason')),
            default => null,
        });
    }

    /** @param array<string, mixed> $in */
    public static function onPaper(User $u, Document|Attachment $paper, string $do, array $in): string
    {
        $s = self::words($in);

        return self::tell($do, match ($do) {
            'mark' => fn () => Privilege::mark($u, $paper, $s('reason'), $s('case') ?: null),
            'lift' => fn () => Privilege::lift($u, $paper, $s('reason')),
            default => null,
        });
    }

    private static function tell(string $do, ?\Closure $act): string
    {
        abort_if($act === null, 422, 'لا فعلَ بهذا الاسم هنا');
        $act();

        return self::SAID[$do];
    }

    /** @param array<string, mixed> $in @return \Closure(string): string */
    private static function words(array $in): \Closure
    {
        return fn (string $f): string => hub_str($in[$f] ?? null);
    }
}
