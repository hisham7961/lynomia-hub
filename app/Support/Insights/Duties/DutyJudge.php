<?php

namespace App\Support\Insights\Duties;

use Carbon\CarbonImmutable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Status/{ObligationJudge,EvidenceStanding}.php
 *
 * **حالةُ الالتزام تُحسب ولا تُكتب** — من دليله وسريانه وموعده:
 *
 * - دليلٌ له تاريخُ انتهاءٍ يغطّي حتى يومه.
 * - ودليلٌ بلا تاريخ انتهاءٍ يغطّي دورتَه وحدَها: يُقبل للموعد إن أُرّخ بعد بدء نافذته (`lead` يوماً قبله) لا قبلها، فإيصالُ
 *   العام الماضي لا يُثبت هذا العام.
 * - وما فات موعدُه ولا دليلَ يغطّيه متأخّر، وما لا موعدَ له ولا تاريخ فلا نعرف.
 */
final class DutyJudge
{
    public const OK = 'ok';

    public const SOON = 'soon';

    public const LATE = 'late';

    public const NONE = 'none';

    public const UNKNOWN = 'unknown';

    public const CLOSED = 'closed';

    public const STATES = [self::LATE => 'متأخر', self::SOON => 'ينتهي قريباً', self::NONE => 'بلا دليل', self::UNKNOWN => 'لا نعرف', self::OK => 'ملتزم', self::CLOSED => 'خارج المتابعة'];

    public const TONES = [self::LATE => 'bad', self::SOON => 'wn', self::NONE => 'wn', self::UNKNOWN => '', self::OK => 'ok', self::CLOSED => ''];

    /** ما كُتب قديماً يقول إنّه تمّ أو سليم */
    private const SAYS_FINE = ['ملتزم', 'مكتمل'];

    /** ما أخرجه صاحبُه من المتابعة بقوله */
    private const OUT = ['معفى', 'ملغي'];

    /**
     * @param  array{due: ?string, every: ?int, claim: ?string, lead: int}  $duty
     * @param  list<array{stands: bool, until: ?string, on: string, why: ?string}>  $proofs
     * @return array{state: string, deadline: ?string, days: ?int, why: string, notes: list<string>, claim: ?string}
     */
    public static function judge(array $duty, array $proofs, WorkDays $cal, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $claim = trim((string) $duty['claim']);
        $every = ($duty['every'] ?? 0) > 0 ? (int) $duty['every'] : null;
        $lead = self::lead($duty['lead'], $every);
        $notes = [];
        $say = fn (string $state, ?string $deadline, string $why) => ['state' => $state, 'deadline' => $deadline,
            'days' => $deadline === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($deadline), false), 'why' => $why, 'notes' => $notes,
            'claim' => in_array($claim, self::SAYS_FINE, true) && ! in_array($state, [self::OK, self::SOON], true) ? "مكتوبٌ «{$claim}» بلا دليلٍ يثبته" : null];

        if (in_array($claim, self::OUT, true)) return ['claim' => $proofs === [] ? "مكتوبٌ «{$claim}» بلا دليلٍ يثبته" : null] + $say(self::CLOSED, null, "كُتب «{$claim}»");

        $due = null;
        if ($duty['due'] !== null) {
            $m = $cal->move($duty['due']);
            $due = CarbonImmutable::parse($m['day']);
            if ($m['why'] !== null) $notes[] = $m['why'];
        }
        $standing = array_values(array_filter($proofs, fn (array $p) => $p['stands']));
        $until = max([null, ...array_column(array_filter($standing, fn (array $p) => $p['until'] !== null), 'until')]);
        $until = $until === null ? null : CarbonImmutable::parse($until);
        $open = array_column(array_filter($standing, fn (array $p) => $p['until'] === null), 'on');
        // ما كُتب «مكتمل» قبل الأدلّة ليس متأخّراً، بل قولٌ ينتظر دليلَه
        if ($claim === 'مكتمل' && $every === null) {
            return $standing !== [] ? $say(self::OK, null, 'أُنجز بدليله') : $say(self::NONE, null, $proofs === [] ? 'لم يُسند إليه دليل' : 'دليلُه لم يعد قائماً');
        }
        // أُرّخ في نافذة هذا الموعد أو بعدها؟
        $meets = fn (CarbonImmutable $at) => array_filter($open, fn (string $on) => $on >= $at->subDays($lead)->toDateString()) !== [];

        if ($due !== null && $due->lt($today)) {
            if ($until !== null) {
                $notes[] = 'الموعدُ المكتوب مضى والدليلُ أحدثُ منه: صحّح الموعد';

                return self::ahead($say, $until, $today, $lead, 'دليلُه سارٍ حتى ' . $until->toDateString());
            }
            if (! $meets($due)) return $say(self::LATE, $due->toDateString(), $proofs === [] ? 'فات موعدُه ولا دليلَ عليه' : 'فات موعدُه ولا دليلَ سارٍ يغطّيه');
            if ($every === null) return $say(self::OK, null, 'أُنجز بدليله، ولا موعدَ بعده');
            $next = CarbonImmutable::parse($duty['due'])->addMonthsNoOverflow($every);
            $moved = $cal->move($next->toDateString());
            $notes[] = 'أُنجزت الدورةُ الماضية بدليلها، وهذا موعدُ التالية: ' . $moved['day'];
            $next = CarbonImmutable::parse($moved['day']);

            return $next->lt($today) ? $say(self::LATE, $next->toDateString(), 'فات موعدُ الدورة التالية ولا دليلَ عليها') : self::ahead($say, $next, $today, $lead, 'دليلُ الدورة الماضية قائم');
        }

        if ($due === null) {
            if ($until !== null) return self::ahead($say, $until, $today, $lead, 'دليلُه سارٍ حتى ' . $until->toDateString());
            $gone = max([null, ...array_column($proofs, 'until')]);
            if ($standing !== []) return $say(self::UNKNOWN, null, 'له دليلٌ بلا تاريخ انتهاء، ولا موعدَ مكتوباً له');

            return $gone !== null && $gone < $today->toDateString() ? $say(self::LATE, $gone, 'انتهى دليلُه ولم يُجدَّد') : $say(self::UNKNOWN, null, 'لا موعدَ له ولا دليل');
        }

        // الموعدُ قادم
        $covers = $until !== null || ($every === null ? $open !== [] : $meets($due->subMonthsNoOverflow($every)));
        if (! $covers) {
            return $say(self::NONE, $due->toDateString(), match (true) {
                $proofs === [] => 'لم يُسند إليه دليل',
                $standing === [] => (string) ($proofs[array_key_last($proofs)]['why'] ?? 'دليلُه لم يعد قائماً'),
                default => 'دليلُه من دورةٍ أقدم',
            });
        }

        return $until !== null && $until->lt($due)
            ? self::ahead($say, $until, $today, $lead, 'دليلُه ينتهي في ' . $until->toDateString() . ' قبل موعده')
            : self::ahead($say, $due, $today, $lead, $until !== null ? 'دليلُه سارٍ حتى ' . $until->toDateString() : 'له دليلٌ لهذه الدورة');
    }

    /** مهلةُ النوع، وللمتكرّر ربعُ دورته على الأكثر: شهريٌّ بمهلة شهرين ينتهي قريباً دائماً فلا يقول شيئاً */
    public static function lead(int $lead, ?int $every): int
    {
        return $every === null ? $lead : min($lead, max(3, intdiv($every * 30, 4)));
    }

    /** @return array{state: string, deadline: ?string, days: ?int, why: string, notes: list<string>, claim: ?string} */
    private static function ahead(\Closure $say, CarbonImmutable $at, CarbonImmutable $today, int $lead, string $why): array
    {
        return $say($at->lte($today->addDays($lead)) ? self::SOON : self::OK, $at->toDateString(), $why);
    }
}
