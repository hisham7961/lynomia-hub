<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectRun;
use App\Support\Connect\Hooks\MessageWork;
use App\Support\Connect\Life\EndingRights;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Str;
use Throwable;

/**
 * **دقيقةٌ من القراءة**: يُعمل بما وصل من رسائل، ويُطلب ما حان، ثم تُحمل القراءاتُ شريحةً شريحةً حتى ينقضي الوقتُ أو لا
 * يبقى ما حان دورُه. وما لم ينتهِ تحمله الدقيقةُ التالية من مؤشّره.
 *
 * لكلِّ شركةٍ دور: سجلُّ عشر سنينَ لواحدةٍ لا يقف أمام صباح الأخرى.
 */
final readonly class Shift
{
    /** لا تبدأ شريحةٌ بعد هذه الثانية. وآخرُها قد تطول بقدر جوابٍ واحد (`Line::SECONDS`) */
    public const SECONDS = 35;

    /** أكثرُ ما تأخذه الرسائلُ قبل القراءات، من كلِّ ثلاثة: من أرسل إلينا ينتظر، وسيلٌ من رسائله لا يوقف القراءة */
    private const FOR_MESSAGES = 3;

    /** ما انتظر أطولَ من هذا يُحمل كما يُحمل الجديد، ولو كان ممّا مضى */
    private const PATIENCE_MINUTES = 15;

    private const AT_ONCE = 300;

    public function __construct(private Due $due, private Runner $runner, private EndingRights $rights, private MessageWork $messages) {}

    /** @return array{companies: int, asked: int, slices: int, broke: int, messages: int} */
    public function work(float $seconds = self::SECONDS): array
    {
        $companies = CompanyFeatures::onlyEnabled(FactScope::FEATURE);
        $told = ['companies' => count($companies), 'asked' => 0, 'slices' => 0, 'broke' => 0, 'messages' => 0];
        if ($companies === []) return $told;

        $until = microtime(true) + $seconds;
        $this->rights->work();
        $told['messages'] = $this->messages->work($companies, $seconds / self::FOR_MESSAGES);
        $told['asked'] = $this->due->work($companies)['asked'];
        [$had, $broke] = [[], []];

        while (($line = $this->line($companies, $had, $broke)) !== []) {
            foreach ($line as $run) {
                $left = $until - microtime(true);
                if ($left <= 0) return $told;
                $had[$run->company_id] = ($had[$run->company_id] ?? 0) + 1;
                $told['slices']++;
                $lease = (string) Str::uuid();

                try {
                    $this->runner->take((string) $run->id, $lease, seconds: min(Runner::SLICE_SECONDS, $left));
                } catch (Throwable $e) {
                    // انكسر شيءٌ عندنا: لا تُحمل ثانيةً في هذه الدقيقة، والبقيّةُ لا تنتظرها
                    report($e);
                    $told['broke']++;
                    $broke[] = (string) $run->id;
                    $this->runner->brokeOff((string) $run->id, $lease);
                }
            }
        }
        // ما وصل ونحن نقرأ لا ينتظر دقيقةً أخرى ما دام في هذه وقت
        $told['messages'] += $this->messages->work($companies, $until - microtime(true));

        return $told;
    }

    /**
     * من حان دورُه الآن، ومن انقطع حاملُه: الأوّلُ من كلِّ شركةٍ قبل الثاني من أيٍّ منها، وما استجدّ قبل ما مضى.
     *
     * @param  list<string>  $companies
     * @param  array<string, int>  $had  كم شريحةً أخذت كلُّ شركةٍ في هذه الدقيقة
     * @param  list<string>  $broke  ما انكسر فيها
     * @return list<ConnectRun>
     */
    private function line(array $companies, array $had, array $broke): array
    {
        $patience = now()->subMinutes(self::PATIENCE_MINUTES);
        $due = ConnectRun::query()->where(static fn ($its) => $its->whereIn('company_id', $companies))->where(static fn ($its) => $its->whereNotIn('id', $broke))
            ->where(static fn ($either) => $either->where(static fn ($its) => $its->where('state', ConnectRun::QUEUED)->where('due_at', '<=', now()))
                ->orWhere(static fn ($its) => $its->where('state', ConnectRun::RUNNING)->where('lease_until', '<', now())))
            ->oldest('due_at')->oldest('id');
        $due->limit(self::AT_ONCE);
        $isPatient = static fn (ConnectRun $run): int => $run->lane === ConnectRun::NEWS || $run->due_at?->lessThan($patience) === true ? 0 : 1;
        $turns = [];

        foreach ($due->get(['id', 'company_id', 'lane', 'due_at'])->sortBy($isPatient) as $run) {
            $nth = $had[$run->company_id] = ($had[$run->company_id] ?? 0) + 1;
            $turns[] = [$nth, $isPatient($run), $run];
        }
        usort($turns, static fn (array $one, array $other): int => [$one[0], $one[1]] <=> [$other[0], $other[1]]);

        return array_column($turns, 2);
    }
}
