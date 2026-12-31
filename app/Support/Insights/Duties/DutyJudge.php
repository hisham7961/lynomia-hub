<?php

namespace App\Support\Insights\Duties;

use App\Support\Platform\Counted;
use Carbon\CarbonImmutable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Status/{ObligationJudge,EvidenceStanding}.php
 *
 * **حالةُ الالتزام تُحسب ولا تُكتب** — من دليله وسريانه وموعده:
 *
 * - دليلٌ له تاريخُ انتهاءٍ يغطّي حتى يومه.
 * - ودليلٌ بلا تاريخ انتهاءٍ يغطّي الموعدَ الذي أُرّخ في نافذته وحدَه: من `lead` يوماً قبله إلى نافذة الذي يليه. والدوريُّ
 *   يمشي دورةً دورةً بأدلّته، ودورةٌ ناقصةٌ في الوسط تُقال. وما أُرّخ خارج كلِّ نافذةٍ لا نعرف ماذا يغطّي.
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

    /** حُجب عن القارئ موعدُه، فلا يُقال له حكمٌ بُني عليه. يكتبها `DutyBook` لقارئها، ولا يقولها `judge` */
    public const WITHHELD = 'withheld';

    public const STATES = [self::LATE => 'متأخر', self::SOON => 'ينتهي قريباً', self::NONE => 'بلا دليل', self::UNKNOWN => 'لا نعرف', self::WITHHELD => 'لا يظهر لك', self::OK => 'ملتزم', self::CLOSED => 'خارج المتابعة'];

    public const TONES = [self::LATE => 'bad', self::SOON => 'wn', self::NONE => 'wn', self::UNKNOWN => '', self::WITHHELD => '', self::OK => 'ok', self::CLOSED => ''];

    /** ما كُتب قديماً يقول إنّه تمّ أو سليم */
    private const SAYS_FINE = ['ملتزم', 'مكتمل'];

    /** ما أخرجه صاحبُه من المتابعة بقوله */
    public const OUT = ['معفى', 'ملغي'];

    /** أبعدُ دورةٍ يُمشى إليها: خمسون سنةً شهريّة */
    private const WALK = 600;

    /**
     * `near`: موعدُه داخل مهلته. و`by`: مفتاحُ الدليل الذي جاء منه التاريخُ أو السبب، ليُحجب عمّن لا يراه.
     *
     * @param  array{due: ?string, every: ?int, claim: ?string, lead: int}  $duty
     * @param  list<array{stands: bool, until: ?string, on: ?string, why: ?string, key?: string}>  $proofs
     * @return array{state: string, deadline: ?string, days: ?int, why: string, notes: list<string>, claim: ?string, near: bool, by: ?string}
     */
    public static function judge(array $duty, array $proofs, WorkDays $cal, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $claim = trim((string) $duty['claim']);
        $every = ($duty['every'] ?? 0) > 0 ? (int) $duty['every'] : null;
        $lead = self::lead($duty['lead'], $every);
        $notes = [];
        $say = function (string $state, ?string $deadline, string $why, ?string $by = null) use (&$notes, $today, $lead, $claim) {
            $days = $deadline === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($deadline), false);

            return ['state' => $state, 'deadline' => $deadline, 'days' => $days, 'why' => $why, 'notes' => $notes,
                'claim' => in_array($claim, self::SAYS_FINE, true) && ! in_array($state, [self::OK, self::SOON], true) ? "مكتوبٌ «{$claim}» بلا دليلٍ يثبته" : null,
                'near' => $days !== null && $days <= $lead, 'by' => $by];
        };
        $ahead = fn (CarbonImmutable $at, string $why, ?string $by = null) => $say($at->lte($today->addDays($lead)) ? self::SOON : self::OK, $at->toDateString(), $why, $by);

        if (in_array($claim, self::OUT, true)) return ['claim' => $proofs === [] ? "مكتوبٌ «{$claim}» بلا دليلٍ يثبته" : null] + $say(self::CLOSED, null, "كُتب «{$claim}»");

        $standing = array_values(array_filter($proofs, fn (array $p) => $p['stands']));
        $last = self::latest($standing);
        $until = $last === null ? null : CarbonImmutable::parse((string) $last['until']);
        $by = $last['key'] ?? null;
        $open = array_values(array_filter(array_column(array_filter($standing, fn (array $p) => $p['until'] === null), 'on')));
        $dead = $standing === [] && $proofs !== [] ? $proofs[array_key_last($proofs)] : null;
        $fell = $dead === null ? 'لم يُسند إليه دليل' : (string) ($dead['why'] ?? 'دليلُه لم يعد قائماً');

        // الدورةُ `k` من الموعد المكتوب لا من المنقول، فلا يزحف الموعدُ شهراً بعد شهر
        $at = fn (int $k) => CarbonImmutable::parse($cal->move(CarbonImmutable::parse((string) $duty['due'])->addMonthsNoOverflow($k * (int) $every)->toDateString())['day']);
        $met = function (int $k) use ($at, $every, $lead, $open): bool {
            if ($open === []) return false;
            $from = $at($k)->subDays($lead)->toDateString();
            $to = $every === null ? null : $at($k + 1)->subDays($lead)->toDateString();
            foreach ($open as $on) if ($on >= $from && ($to === null || $on < $to)) return true;

            return false;
        };
        $due = $duty['due'] === null ? null : $at(0);
        if ($duty['due'] !== null && ($moved = $cal->move($duty['due'])['why']) !== null) $notes[] = $moved;

        // ما كُتب «مكتمل» قبل الأدلّة ليس متأخّراً، بل قولٌ ينتظر دليلَه
        if ($claim === 'مكتمل' && $every === null) {
            if ($standing === []) return $say(self::NONE, null, $fell, $dead['key'] ?? null);

            return $due === null || $until !== null || $met(0) ? $say(self::OK, null, 'أُنجز بدليله') : $say(self::UNKNOWN, null, 'دليلُه مؤرَّخٌ قبل وقت هذا الموعد');
        }
        if ($due === null) {
            if ($until !== null) return $ahead($until, 'دليلُه سارٍ حتى ' . $until->toDateString(), $by);
            if ($standing !== []) return $say(self::UNKNOWN, null, 'له دليلٌ بلا تاريخ انتهاء، ولا موعدَ مكتوباً له');
            $gone = self::latest($proofs);

            return $gone !== null && $gone['until'] < $today->toDateString() ? $say(self::LATE, $gone['until'], 'انتهى دليلُه ولم يُجدَّد', $gone['key'] ?? null)
                : $say(self::UNKNOWN, null, $proofs === [] ? 'لا موعدَ له ولا دليل' : $fell, $dead['key'] ?? null);
        }

        $past = $due->lt($today);
        if ($until !== null && ($past || $until->gte($due) || ! ($met(0) || ($every !== null && $met(-1))))) {
            if ($past) $notes[] = 'الموعدُ المكتوب مضى والدليلُ أحدثُ منه: صحّح الموعد';
            if ($past || $until->lt($due)) return $ahead($until, $past ? 'دليلُه سارٍ حتى ' . $until->toDateString() : 'دليلُه ينتهي في ' . $until->toDateString() . ' قبل موعده', $by);

            return $ahead($due, 'دليلُه سارٍ حتى ' . $until->toDateString(), $by);
        }

        if ($every === null) {
            if ($met(0)) return $say(self::OK, null, $past ? 'أُنجز بدليله، ولا موعدَ بعده' : 'أُنجز بدليله قبل موعده');
            if ($past) return $say(self::LATE, $due->toDateString(), $proofs === [] ? 'فات موعدُه ولا دليلَ عليه' : 'فات موعدُه ولا دليلَ سارٍ يغطّيه');

            return $open === [] ? $say(self::NONE, $due->toDateString(), $fell, $dead['key'] ?? null)
                : $say(self::UNKNOWN, $due->toDateString(), 'دليلُه مؤرَّخٌ قبل وقت هذا الموعد وبلا تاريخ انتهاء، فلا نعرف هل يغطّيه');
        }

        // آخرُ دورةٍ لها دليل، من التي فاتت إلى التي حان وقتُها
        [$done, $gaps] = [null, []];
        for ($k = 0; $k < self::WALK && $open !== []; $k++) {
            if ($met($k)) $done = $k;
            else $gaps[] = $k;
            if ($at($k)->gte($today)) break;
        }
        if ($done === null) {
            if ($past) return $say(self::LATE, $due->toDateString(), $proofs === [] ? 'فات موعدُه ولا دليلَ عليه' : 'فات موعدُه ولا دليلَ سارٍ يغطّيه');

            return $met(-1) ? $ahead($due, 'دليلُ الدورة الماضية قائم') : $say(self::NONE, $due->toDateString(), $open === [] ? $fell : 'دليلُه من دورةٍ أقدم', $open === [] ? ($dead['key'] ?? null) : null);
        }
        $gaps = array_values(array_filter($gaps, fn (int $k) => $k < $done));
        $next = $at($done + 1);
        if ($next->lt($today)) return $say(self::LATE, $at($gaps[0] ?? $done + 1)->toDateString(), 'فات موعدُ دورةٍ بعد التي لها دليل، ولا دليلَ عليها');
        if ($gaps !== []) return $say(self::UNKNOWN, $next->toDateString(), 'آخرُ دورةٍ لها دليل، ولا دليلَ على دورةِ ' . $at($gaps[0])->toDateString() . (count($gaps) > 1 ? ' وما بعدها' : '') . '. أسنِده أو صحّح الموعد');
        $notes[] = 'أُنجزت الدورةُ الماضية بدليلها، وهذا موعدُ التالية: ' . $next->toDateString();

        return $ahead($next, 'دليلُ الدورة الماضية قائم');
    }

    /**
     * موعدٌ لا دليلَ يُنتظر منه (نهايةُ ولاية، وجلسة، وردٌّ على خطاب): بعيدٌ، أو يقترب، أو فات ولم يُكتب ما بعده.
     *
     * @return array{state: string, deadline: string, days: int, near: bool}
     */
    public static function date(string $day, int $lead): array
    {
        $days = (int) CarbonImmutable::today()->diffInDays(CarbonImmutable::parse($day), false);

        return ['state' => $days < 0 ? self::LATE : ($days <= $lead ? self::SOON : self::OK), 'deadline' => $day, 'days' => $days, 'near' => $days <= $lead];
    }

    /** العددُ كبيراً ومعدودُه تحته: «3» ثم «أيّام تأخير»، و«يومان» كلمةً واحدة @return array{0: string, 1: string}|null */
    public static function when(?int $days): ?array
    {
        if ($days === null) return null;
        if ($days === 0) return ['اليوم', ''];
        $x = explode(' ', Counted::of(abs($days), 'day'), 2);
        $w = $days < 0 ? ' تأخير' : ' حتى الموعد';

        return is_numeric($x[0]) ? [$x[0], ($x[1] ?? '') . $w] : (abs($days) === 2 ? ['2', 'يومان' . $w] : ['1', 'يوم' . $w]);
    }

    /** الأبعدُ انتهاءً ممّا له انتهاء @param list<array<string, mixed>> $proofs @return array<string, mixed>|null */
    private static function latest(array $proofs): ?array
    {
        return array_reduce($proofs, fn (?array $best, array $p) => $p['until'] !== null && ($best === null || $p['until'] > $best['until']) ? $p : $best);
    }

    /** مهلةُ النوع، وللمتكرّر ربعُ دورته على الأكثر: شهريٌّ بمهلة شهرين ينتهي قريباً دائماً فلا يقول شيئاً */
    public static function lead(int $lead, ?int $every): int
    {
        return $every === null ? $lead : min($lead, max(3, intdiv($every * 30, 4)));
    }
}
