<?php

namespace App\Support\Ai\Benchmark;

use App\Models\AiBenchmarkCase;
use App\Models\AiBenchmarkRun;
use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\AiProfileModel;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Ai\Routing\AiPurposes;
use App\Support\Platform\Counted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **أيعرف القياسُ نموذجاً أولى من الأوّلِ في سلسلةِ «اسأل Hub»؟** يقترح ولا يغيّر: الترتيبُ يبقى حتى يقبل المالكُ ما رآه.
 * الأولى من أصاب أكثر بما يتجاوز الصدفة، أو أصاب مثلَه بكلفةٍ أقلَّ بوضوح. ويُقارَنان على ما أجابا عنه معاً من الأسئلةِ نفسِها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Routing/ModelAdvice.php
 */
final class Advice
{
    public const ACCEPTED = 'قبولُ اقتراحِ قياسِ النماذج';

    /** دونها لا يُفرَّق بين نسبتين */
    public const LEAST = 30;

    public const MOST_DAYS = 180;

    /** ينقص عن الآخرِ بهذه النقاطِ من مئة ويُعدّ مثلَه */
    private const A_HAIR = 2.0;

    /**
     * @return array{keeps: ?string, beside: ?string, first: ?AiModel, better: ?AiModel, why: list<string>, order: list<string>, digest: ?string}
     *   `keeps` لماذا لا اقتراح، و`beside` نموذجٌ أفضلُ ليس في السلسلة، و`order` حلقاتُ السلسلةِ كما ستصير
     */
    public static function of(AiBenchmarkRun $run): array
    {
        $none = ['keeps' => null, 'beside' => null, 'first' => null, 'better' => null, 'why' => [], 'order' => [], 'digest' => null];
        if ($run->questions_version !== Questions::version()) return ['keeps' => 'تغيّرت أسئلة القياس أو تعليمات المساعد بعد هذه الجولة، فلا يُبنى عليها اقتراح.'] + $none;
        if ($run->created_at === null || $run->created_at->lt(now()->subDays(self::MOST_DAYS))) return ['keeps' => 'مضى على هذا القياس أكثر من ستة أشهر. قِس من جديد.'] + $none;
        if (($profile = AskPolicy::profile()) === null) return ['keeps' => 'لا نموذج صالحاً في سلسلة «اسأل Hub» الآن.'] + $none;

        $chain = AiProfiles::chain($profile, AiPurposes::ASK)->values();
        $first = $chain->first();
        if (! $first instanceof AiModel) return ['keeps' => 'لا نموذج صالحاً في سلسلة «اسأل Hub» الآن.'] + $none;
        $none['first'] = $first;

        // نتيجةُ نموذجٍ تغيّر ما وراء اسمِه ليست نتيجتَه
        $asked = $run->cases()->where('state', 'asked')->with('model.provider')->get()
            ->filter(fn (AiBenchmarkCase $c) => $c->model !== null && Runs::printOf($c->model) === $c->model_print)->toBase()
            ->groupBy('model_id')->map(fn (Collection $of) => $of->keyBy('question'));
        $now = $asked->get($first->id);
        if ($now === null) return ['keeps' => 'النموذج الأول في السلسلة (' . $first->display_name . ') لم يُقَس في هذه الجولة.'] + $none;

        $compared = $better = [];
        foreach ($asked->forget($first->id) as $id => $theirs) {
            $both = $theirs->intersectByKeys($now);
            if ($both->count() < self::LEAST) continue;
            $compared[] = $id;
            if (($why = self::better($both, $now->intersectByKeys($both))) !== []) $better[$id] = ['why' => $why, 'passed' => $both->where('passed', true)->count() / $both->count(), 'cost' => intdiv((int) $both->sum('cost_micro'), $both->count())];
        }
        if ($compared === []) return ['keeps' => $asked->isEmpty() ? 'لم يُقَس معه نموذج آخر في هذه الجولة.' : 'لم يجب نموذجان بعد عن ' . Counted::of(self::LEAST, 'question') . ' مشتركاً، ولا يُقارَن بأقل منها.'] + $none;
        uasort($better, fn (array $a, array $b) => [$b['passed'], $a['cost']] <=> [$a['passed'], $b['cost']]);

        $in = array_intersect_key($better, $chain->keyBy('id')->all());
        $out = array_key_first(array_diff_key($better, $in));
        if ($out !== null) $none['beside'] = (string) AiModel::query()->whereKey($out)->value('display_name');
        if ($in === []) return ['keeps' => $better === [] ? $first->display_name . ' في مكانه: لم يُصب غيره أكثر منه بما يتجاوز الصدفة، ولا مثله بكلفة أقل بوضوح.' : 'لا اقتراح داخل السلسلة.'] + $none;

        $id = (string) array_key_first($in);
        $links = AiProfileModel::query()->where('profile_id', $profile->id)->orderBy('rank')->orderBy('id')->get();
        $lead = $links->where('model_id', $id)->pluck('id')->all();
        $order = [...$lead, ...array_values(array_diff($links->pluck('id')->all(), $lead))];

        return ['better' => $chain->firstWhere('id', $id), 'why' => $in[$id]['why'], 'order' => $order,
            'digest' => hash('sha256', implode('|', [$run->id, $profile->id, ...$links->pluck('id')->all(), '>', ...$order, ...$in[$id]['why']]))] + $none;
    }

    /** يقبل المالكُ ما رآه بعينِه: تغيّر شيءٌ منه فلا يُنفَّذ @return ?string ما منع القبول */
    public static function accept(AiBenchmarkRun $run, string $digest): ?string
    {
        return DB::transaction(function () use ($run, $digest): ?string {
            $profile = AiProfile::query()->whereKey(AskPolicy::profile()?->id)->tap(fn ($q) => $q->lockForUpdate())->first();
            $advice = self::of($run);
            if ($profile === null || $advice['digest'] === null || ! hash_equals($advice['digest'], $digest)) return 'تغيّر القياس أو ترتيب السلسلة منذ عُرض هذا الاقتراح. راجعه كما هو الآن.';
            $done = AiProfiles::reorder($profile, $advice['order']);
            if (! $done['ok']) return (string) $done['error'];
            hub_audit(self::ACCEPTED, AiProfile::MODULE, (string) $profile->id, (string) $profile->label, ['after' => ['run' => $run->id,
                'first' => (string) $advice['better']?->litellm_model_name, 'was' => (string) $advice['first']?->litellm_model_name, 'why' => $advice['why']]]);

            return null;
        });
    }

    /**
     * بمَ يفضُل الأوّلُ الثاني على الأسئلةِ نفسِها؟ ومن أصاب أقلَّ لا يفضُل بشيء.
     *
     * @param  Collection<string, AiBenchmarkCase>  $one
     * @param  Collection<string, AiBenchmarkCase>  $now
     * @return list<string>
     */
    private static function better(Collection $one, Collection $now): array
    {
        [$a, $b] = array_map(fn (Collection $of) => Score::share($of->count(), $of->where('passed', true)->count()), [$one, $now]);
        if ($a['share'] < $b['share'] - self::A_HAIR) return [];
        [$ca, $cb] = [(int) $one->sum('cost_micro'), (int) $now->sum('cost_micro')];   // على العددِ نفسِه من الأسئلة
        $ahead = $a['share'] - $b['share'] > hypot((float) $a['margin'], (float) $b['margin']);
        if (! $ahead && $ca * 10 >= $cb * 9) return [];

        // الكلفةُ تُقال ولو زادت: يقبل المالكُ وهو يعرفها
        return ['من ' . Counted::of($a['of'], 'question') . ' أجابا عنها معاً أصاب في ' . $a['passed'] . '، والأول الآن في ' . $b['passed'] . '.',
            'كلفة ألف سؤال عليه ' . Runs::perThousand($ca, $a['of']) . '، وعلى الأول ' . Runs::perThousand($cb, $b['of']) . '.'];
    }
}
