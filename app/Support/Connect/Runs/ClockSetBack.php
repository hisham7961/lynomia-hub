<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectStream;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * **ساعةُ الخادم تقدّمت ثم صُحِّحت.** ما كُتب فيها يقول إنّ كلَّ شيءٍ قُرئ حتى لحظةٍ لم تأتِ، وإنّ موعدَ القراءة القادمة بعدها:
 * فيسكت المصدرُ شهراً ويُقال إنّه كامل. لا يكتب هنا أحدٌ لحظةً لم تأتِ إلا موعداً، والموعدُ لا يبعد أكثرَ من إيقاعه؛ فما
 * خالف ذلك كُتب بساعةٍ خاطئة.
 *
 * يعود النوعُ إلى آخر علامةٍ صحيحةٍ قبلها، ويُنسى ما قيل بعدها إنّه قُرئ، ويُسأل عنه الآن. وما يُقرأ ثانيةً لا يُعدّ مرّتين.
 */
final class ClockSetBack
{
    /** تصحيحٌ بهذا القدر يغطّيه تداخلُ القراءات، ولا يُعاد له شيء */
    private const SLACK_MINUTES = 5;

    private const AT_ONCE = 200;

    /** كلُّ لحظةٍ في الصفّ تقول ما كان، لا ما سيكون */
    private const PAST = ['asked_at', 'whole_at', 'told_at', 'holes_looked_at', 'on_since', 'late_since'];

    /**
     * @param  list<string>  $companies
     * @return int كم نوعاً أُعيد إلى ما يصحّ
     */
    public function mend(array $companies): int
    {
        $now = CarbonImmutable::now();
        $edge = $now->addMinutes(self::SLACK_MINUTES);
        $ofThese = static fn (Builder $of): Builder => $of->where(static fn ($its) => $its->whereIn('company_id', $companies));

        // من يحملها يسأل عن إيجاره باسمه لا بوقته: تقصيرُه لا يقطعه، وتركُه يقف به الحسابُ كلُّه حتى يأتي ذلك اليوم
        $longest = $now->addSeconds(Runner::LEASE_SECONDS);
        $ofThese(ConnectRun::query())->where('state', ConnectRun::RUNNING)->where('lease_until', '>', $edge)->update(['lease_until' => $longest]);
        // أطولُ ما تنتظره قراءةٌ حصّةُ الغد (`Runner::quotaOfThePast`)، ومن طلب منه المزوّدُ أن ينتظر لا يُنتظر له أطولَ من هذا
        $ofThese(ConnectRun::query())->where('state', ConnectRun::QUEUED)->where('due_at', '>', $now->addHours(Runner::WAIT_HOURS))->update(['due_at' => $now]);

        $did = 0;
        foreach ($this->wrong($ofThese(ConnectStream::query()), $now, $edge) as $id) {
            $did += rescue(fn (): int => DB::transaction(fn (): int => $this->backToWhatHolds($id, $now, $edge), 3), 0);
        }
        if ($did > 0) Log::warning('connect.clock_set_back', ['streams' => $did]);

        return $did;
    }

    /**
     * @param  Builder<ConnectStream>  $streams
     * @return list<int>
     */
    private function wrong(Builder $streams, CarbonImmutable $now, CarbonImmutable $edge): array
    {
        $said = $streams->clone()->where(static fn ($either) => $either->where('mark_at', '>', $edge)->orWhere('asked_at', '>', $edge)->orWhere('whole_at', '>', $edge)->orWhere('holes_looked_at', '>', $edge))->orderBy('id')->limit(self::AT_ONCE)->pluck('id');
        // موعدٌ لم يُسأل بعده أحد. وما يقف ينتظر يوماً (`Ending::over`)
        $waits = $streams->clone()->where('is_on', true)->where('next_at', '>', $edge->addDay())->orderBy('id')->get(['id', 'every_minutes', 'next_at'])
            ->filter(static fn (ConnectStream $one): bool => $one->next_at?->greaterThan($edge->addMinutes(max(1_440, $one->every_minutes))) === true)->pluck('id');

        return array_values($said->concat($waits)->unique()->map(intval(...))->all());
    }

    private function backToWhatHolds(int $id, CarbonImmutable $now, CarbonImmutable $edge): int
    {
        $stream = ConnectStream::query()->lockForUpdate()->find($id);
        if ($stream === null) return 0;

        if ($stream->mark_at?->greaterThan($edge) === true || collect((array) $stream->covers)->contains(static fn (array $one): bool => CarbonImmutable::parse($one[1])->greaterThan($edge))) {
            $holds = $this->lastTrueMark($stream, $edge);
            $stream->covers = Covers::read($stream->covers)->withoutAfter($edge, $holds)->kept() ?: null;
            // حيث لا علامةَ صحيحةَ قبلها يبدأ الجديدُ من الآن، وما قبله فراغٌ يُقرأ كما تُقرأ الفراغات
            if ($stream->mark_at?->greaterThan($edge) === true) $stream->mark_at = $holds ?? $now;
        }

        foreach (self::PAST as $at) if ($stream->{$at}?->greaterThan($now) === true) $stream->{$at} = $at === 'late_since' ? null : $now;
        if ($stream->compare_at?->greaterThan($now->addDays(StreamDesk::COMPARE_EVERY_DAYS)) === true) $stream->compare_at = $now;
        if ($stream->is_on) $stream->next_at = $now;
        $stream->save();

        // ما كُتب فيها عن القراءات: متى بدأت وانتهت. وإلا بقيت «آخرَ ما قُرئ» حتى يأتي ذلك اليوم
        foreach (['began_at', 'beat_at', 'read_at', 'ended_at'] as $at) ConnectRun::query()->where('connect_stream_id', $id)->where($at, '>', $edge)->update([$at => $now]);

        return 1;
    }

    /** آخرُ لحظةٍ قُرئ الجديدُ حتى قبل أن تخطئ الساعة: ما بدأت منه أوّلُ قراءةٍ فيها، أو ما بدأت فيه آخرُ قراءةٍ قبلها */
    private function lastTrueMark(ConnectStream $stream, CarbonImmutable $edge): ?CarbonImmutable
    {
        $news = static fn (): Builder => ConnectRun::query()->where('connect_stream_id', $stream->id)->where('lane', ConnectRun::NEWS);
        $from = $news()->where('began_at', '>', $edge)->where('since_at', '<=', $edge)->orderBy('since_at')->first()?->since_at;

        return $from ?? $news()->where('state', ConnectRun::WHOLE)->where('began_at', '<=', $edge)->orderByDesc('began_at')->first()?->began_at;
    }
}
