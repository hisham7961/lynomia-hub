<?php

namespace App\Support\Law;

use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Law\Facts\FactKey;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\Facts\FactSource;
use App\Support\Law\Facts\Ownership;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Profile/{Completeness,MinimumEvidence,Gap,ActivityComparison}.php
 *
 * ما ينقص الملفَّ، بنداً بنداً. الغيابُ «لا نعرف» لا «ليس له». ولا نسبةَ مئوية: تسعةٌ من عشرةٍ لا تقول شيئاً عن العاشر، وقد يكون
 * هو المالك. وهذا ما يُنتظر من ملفٍّ مكتوب، لا ما يلزم في قانونِ دولة.
 */
final class Gaps
{
    /** الأسوأُ أولاً */
    public const STATES = ['short' => 'فيه ما لا يستقيم', 'unknown' => 'لا نعرف', 'check' => 'يحتاج مراجعة', 'ok' => 'مكتوبٌ بما يُسنده'];

    /** أعمدةُ الملفّ التي يُسأل عنها ⇒ أيُسأل عنها المخطَّطُ له */
    private const IDENTITY = ['form' => true, 'currency' => true, 'registration_no' => false, 'formed_on' => false];

    private const ASKED = ['shareholder' => true, 'share_capital' => false, 'beneficial_owner' => false, 'director' => false, 'registered_address' => false, 'branch' => false,
        'employee_count' => false, 'licensed_activity' => false, 'actual_activity' => false, 'bank_account' => false, 'fiscal_year' => false];

    /**
     * @param  Collection<int, LegalEntityFact>  $facts  ما كان قائماً ذلك اليوم، ممّا يقرؤه هذا الحساب
     * @param  Collection<int, LegalEntityFact>  $proposed
     * @param  ?list<array<string, mixed>>  $licences  رخصُ شركاته من سجل الامتثال، أو null لمن لا يقرؤه
     * @return list<array{key: string, label: string, state: string, why: string}>
     */
    public static function of(?User $u, LegalEntity $then, Collection $facts, Collection $proposed, bool $private, ?array $licences): array
    {
        $planned = $then->kind === 'planned';
        $out = [];
        $add = function (string $key, string $label, string $state, string $why) use (&$out) {
            $out[] = ['key' => $key, 'label' => $label, 'state' => $state, 'why' => $why];
        };
        foreach (array_diff(array_keys($planned ? array_filter(self::IDENTITY) : self::IDENTITY), EntityScope::hidden($u)) as $f) $add($f, EntityDesk::SAYS[$f], $then->$f === null ? 'unknown' : 'ok', $then->$f === null ? 'غيرُ مكتوب.' : '');

        $none = $facts->whereIn('fact_key', FactKey::NONE)->filter(fn (LegalEntityFact $f) => ! isset($f->said()['where']))->keyBy(fn (LegalEntityFact $f) => $f->said()['what'] ?? '');
        $kept = $facts->reject(fn (LegalEntityFact $f) => in_array($f->fact_key, FactKey::NONE, true))->groupBy('fact_key');
        $asked = array_keys($planned ? array_filter(self::ASKED) : self::ASKED);
        // من لم يعد قائماً يُسأل عن الورقة التي قالت ذلك
        if (in_array($then->status, ['suspended', 'liquidating', 'dissolved'], true)) $asked[] = 'life_stage';
        foreach (array_unique([...$asked, ...$kept->keys()->all()]) as $key) {
            if (FactKey::isPrivate($key) && ! $private) continue;
            $rows = $kept->get($key) ?? collect();
            [$state, $why] = match (true) {
                $key === 'life_stage' && ($off = self::offStage($then, $rows)) !== null => ['short', $off],
                $rows->isNotEmpty() => self::recorded($key, $rows, $facts),
                $none->has($key) => ['ok', 'ليس له، كُتب بيوم ' . $none[$key]->from() . '.'],
                $proposed->contains('fact_key', $key) => ['unknown', 'اقترحه الذكاءُ من وثيقة، ولم يكتبه أحدٌ بعد.'],
                default => ['unknown', 'لم يكتبه أحد.'],
            };
            $add($key, FactKey::many($key), $state, $why);
        }
        if (! $planned && $licences !== null) {
            [$state, $why] = self::licences($licences, $none->get('licence'));
            $add('licence', FactKey::many('licence'), $state, $why);
        }
        $rank = array_flip(array_keys(self::STATES));
        usort($out, fn (array $a, array $b) => $rank[$a['state']] <=> $rank[$b['state']]);

        return $out;
    }

    /** @param list<array{state: string}> $gaps @return array<string, int> */
    public static function counts(array $gaps): array
    {
        return array_merge(array_fill_keys(array_keys(self::STATES), 0), array_count_values(array_column($gaps, 'state')));
    }

    /** @param Collection<int, LegalEntityFact> $rows @param Collection<int, LegalEntityFact> $facts @return array{0: string, 1: string} */
    private static function recorded(string $key, Collection $rows, Collection $facts): array
    {
        $by = FactKey::KEYS[$key]['by'] ?? FactKey::PAPER;
        $short = $check = [];
        $all = $rows->count();
        $some = fn (int $n) => self::some($n, $all);
        if ($n = $rows->reject(fn (LegalEntityFact $f) => $f->isReadable())->count()) $short[] = $some($n) . 'لا تُقرأ قيمتُه بمفتاح التطبيق القائم';
        if ($key === 'shareholder') {
            $state = Ownership::of($rows)['state'];
            if ($state === 'incomplete') $short[] = 'مجموعُ الحصص أقلُّ من المئة، فبعضُ الملكية غيرُ معروف';
            if ($state === 'over') $short[] = 'مجموعُ الحصص فوق المئة';
        }
        if ($key === 'actual_activity') {
            [$off, $loose] = self::activities($rows, $facts->where('fact_key', 'licensed_activity'));
            if ($off > 0) $short[] = $some($off) . 'رمزُه ليس في الأنشطة المرخَّصة';
            if ($loose > 0) $check[] = $some($loose) . 'لا يطابق نشاطاً مرخَّصاً باسمه';
        }
        if ($by === FactKey::PAPER && ($n = $rows->reject(fn (LegalEntityFact $f) => in_array($f->source_module, FactSource::PAPERS, true))->count())) $check[] = $some($n) . 'بلا وثيقة';
        if ($by === FactKey::SOURCE && ($n = $rows->filter(fn (LegalEntityFact $f) => $f->source_module === null && blank($f->source_note))->count())) $check[] = $some($n) . 'بلا مصدر';
        if ($by !== FactKey::WORD && ($n = $rows->reject(fn (LegalEntityFact $f) => $f->provenance === 'verified')->count())) $check[] = $some($n) . 'لم يتحقّق منه شخصٌ ثانٍ';

        return [$short !== [] ? 'short' : ($check !== [] ? 'check' : 'ok'), ($said = [...$short, ...$check]) === [] ? '' : implode('، و', $said) . '.'];
    }

    /** حالُ الملفّ وآخرُ مرحلةٍ بوثيقتها لا يتّفقان. يُقال ولا يُغيَّر واحدٌ منهما بالآخر @param Collection<int, LegalEntityFact> $rows */
    private static function offStage(LegalEntity $then, Collection $rows): ?string
    {
        $v = $rows->last()?->said() ?? [];
        $fits = FactKey::STAGES[$v['stage'] ?? ''] ?? null;

        return $fits === null || $then->kind === 'planned' || in_array($then->status, $fits, true) ? null
            : 'حالُه في الملفّ «' . (LegalEntity::STATUSES[$then->status] ?? $then->status) . '»، وآخرُ ما تقوله وثائقُه «' . FactShape::say('life_stage', 'stage', $v) . '».';
    }

    /** «واحدٌ منها»، و«كلُّها»، ولا شيءَ حيث البندُ سطرٌ واحد */
    private static function some(int $n, int $all): string
    {
        return $all === 1 ? '' : ($n === $all ? 'كلُّها ' : ($n === 1 ? 'واحدٌ' : $n) . ' منها ');
    }

    /** نشاطٌ يُعمل به: رمزُه ليس على رخصة، أو لا يطابق شيئاً ولا رمزَ يحسم @param Collection<int, LegalEntityFact> $doing @param Collection<int, LegalEntityFact> $may @return array{0: int, 1: int} */
    private static function activities(Collection $doing, Collection $may): array
    {
        if ($may->isEmpty()) return [0, 0];
        $word = fn (LegalEntityFact $f, string $x) => mb_strtolower(trim($f->said()[$x] ?? ''));
        $codes = $may->map(fn (LegalEntityFact $f) => $word($f, 'code'))->filter()->all();
        $names = $may->map(fn (LegalEntityFact $f) => $word($f, 'label'))->all();
        $off = $loose = 0;
        foreach ($doing as $f) {
            if ($word($f, 'code') !== '' && $codes !== []) in_array($word($f, 'code'), $codes, true) || $off++;
            elseif (! in_array($word($f, 'label'), $names, true)) $loose++;
        }

        return [$off, $loose];
    }

    /** @param list<array<string, mixed>> $rows @return array{0: string, 1: string} */
    private static function licences(array $rows, ?LegalEntityFact $none): array
    {
        if ($rows === []) return $none !== null ? ['ok', 'ليس له رخصةٌ سارية، كُتب بيوم ' . $none->from() . '.'] : ['unknown', 'لا رخصةَ لشركاته في سجل الامتثال.'];
        $of = fn (array $states) => count(array_filter($rows, fn (array $r) => in_array($r['state'], $states, true)));

        return match (true) {
            ($n = $of([DutyJudge::LATE])) > 0 => ['short', self::some($n, count($rows)) . 'انتهى موعدُه ولم يُجدَّد.'],
            ($n = $of([DutyJudge::NONE, DutyJudge::UNKNOWN])) > 0 => ['check', self::some($n, count($rows)) . 'بلا موعدٍ أو بلا دليلٍ سارٍ.'],
            default => ['ok', ''],
        };
    }
}
