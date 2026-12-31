<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectRunKeys;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Reads;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;

/**
 * كيف تنتهي قراءة، وما الذي يُعرف بعدها عن نوعها. لا يُعدّ مقروءاً إلا ما قُرئ كاملاً: ممّا انقطع تُحسب المُدَدُ التي
 * اكتملت قبله، ولا تُحسب التي كان فيها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Ending.php
 */
final readonly class Ending
{
    /** ما لا يستقيم بإعادة السؤال: يلزم أن يتغيّر السؤالُ أو الحقُّ أو البيانُ أوّلاً */
    private const STANDS_FOR = [Refused::NOT_ALLOWED, Refused::BAD_QUESTION, Refused::GONE];

    /** لا يُقرأ كلُّ شيءٍ ثانيةً لعلامةٍ جديدةٍ حيث فُعل ذلك منذ أقلَّ من كذا */
    private const FRESH_HOURS = 12;

    public function __construct(private Its $its) {}

    /** جاءت كلُّ صفحة. داخل معاملة، وممّن يحمل الإيجار */
    public function whole(ConnectRun $run, Reads $reads, ConnectSource $source, ?string $doubt = null): void
    {
        $stream = ConnectStream::query()->lockForUpdate()->findOrFail($run->connect_stream_id);
        $mark = isset($run->cursor['mark']) ? ['mark' => $run->cursor['mark']] : null;
        $began = $run->began_at ?? CarbonImmutable::now();
        $isNews = $run->lane === ConnectRun::NEWS;

        if ($run->mode !== Taking::REPLAY) {
            [$from, $to] = self::span($run, $reads, $source, $began);
            $stream->fill(['covers' => Covers::read($stream->covers)->with($from, $to)->kept(), 'whole_at' => now()]);

            // الجديدُ يبدأ حيث بدأت آخرُ قراءةٍ كاملةٍ منه. وقراءةُ ما مضى تضع ذلك حيث لم يضعه شيءٌ بعد
            if ($isNews || ($run->mode === Taking::FULL && $stream->mark_at === null)) {
                $stream->mark_at = $stream->mark_at === null || $stream->mark_at->lessThan($began) ? $began : $stream->mark_at;
                $stream->cursor = $mark ?? $stream->cursor;
            }

            // حيث تقول علامةٌ ما استجدّ، فالتي تأتي مع كلِّ شيءٍ تحلّ محلَّ ما قبلها
            $isAll = $run->mode === Taking::FULL && ($reads->by['kind'] ?? 'none') === 'cursor';
            if ($isAll && $mark !== null) $stream->cursor = $mark;
            if ($isNews || $isAll || $stream->state === ConnectStream::NEVER) $stream->fill(['state' => ConnectStream::WELL, 'why' => null]);
            if ($stream->late_since !== null && ! Rhythm::isLate($stream, Covers::read($stream->covers)->ends())) $stream->late_since = null;
        }

        $stream->save();
        self::tellWhatNoLongerComes($run);
        $this->end($run, ConnectRun::WHOLE, $doubt);
    }

    /**
     * حقلٌ كان المزوّدُ يرسله ولم تحمله هذه القراءة في أيِّ صفّ: القراءةُ كاملةٌ وفيها فراغٌ لا يراه أحد. يُكتب معها ما لم يعد
     * يأتي، ومنه ما قيل من قبلُ ولم يعد بعد. ويُقاس بما قرأه البيانُ نفسُه: حقلٌ زاده بيانٌ جديدٌ لم يكن يأتي ليغيب.
     */
    private static function tellWhatNoLongerComes(ConnectRun $run): void
    {
        $missing = $run->told['missing'] ?? null;
        if ($missing === null || $run->mode === Taking::REPLAY) return;
        $before = ConnectRun::lastThatTold($run->connect_stream_id, (string) $run->id);
        $gone = $before === null || $before->manifest_version !== $run->manifest_version ? []
            : array_values(array_filter($missing, static fn (string $one): bool => ! in_array($one, (array) $before->told['missing'], true) || in_array($one, (array) ($before->told['no_longer'] ?? []), true)));
        if ($gone !== []) $run->told = ['no_longer' => $gone] + (array) $run->told;
    }

    /** انقطعت، أو لا أحدَ يريد بقيّتَها. داخل معاملة */
    public function over(ConnectRun $run, string $why, ?string $detail = null): void
    {
        $stream = ConnectStream::query()->lockForUpdate()->findOrFail($run->connect_stream_id);
        $source = ConnectSource::query()->findOrFail($run->connect_source_id);
        $came = $run->pages > 0;

        // مصدرٌ يجيب عن كذا يوماً معاً قُرئ كاملاً حتى المدّة التي انقطع فيها
        $begins = $this->beganAt($run, $stream, $source);
        $reached = isset($run->cursor['from']) ? CarbonImmutable::parse((string) $run->cursor['from'])->subSecond() : null;
        if ($run->mode !== Taking::REPLAY && $begins !== null && $reached !== null && $begins->lessThan($reached)) {
            $stream->covers = Covers::read($stream->covers)->with($begins, $reached)->kept();
        }

        $stands = in_array($why, self::STANDS_FOR, true);

        // سُئل من مكانٍ حُفظ ولم يعد المزوّدُ يعرفه. وقد يكون السؤالُ نفسُه صحيحاً
        if (in_array($why, [Refused::GONE, Refused::BAD_QUESTION], true)) {
            if ($run->goes_on_from !== null && ! $came) $stands = false;
            elseif ($run->mode === Taking::INCREMENTAL && isset($run->cursor_before['mark'])) $stands = $this->forgets($stream, $run);
        }

        if ($why !== 'replaced' && $run->mode !== Taking::REPLAY && ($run->lane === ConnectRun::NEWS || $stream->state === ConnectStream::NEVER || $stands)) {
            $stream->fill(['state' => $stands ? ConnectStream::STANDS : ($came ? ConnectStream::PARTIAL : ConnectStream::FAILING), 'why' => $why]);
        }

        // لا يُسأل كلَّ بضع دقائق عمّا لا يستقيم وحده
        if ($stands) $stream->fill(['next_at' => now()->addDay()]);
        $stream->save();
        $this->end($run, $came ? ConnectRun::PARTIAL : ConnectRun::FAILED, $why, $detail);
    }

    /**
     * علامةٌ لا يقبلها المزوّدُ لا تنفع في المرّة القادمة أيضاً: يُقرأ كلُّ شيءٍ مرّةً ويأتي بجديدة. وحيث فُعل ذلك الآن
     * فالسؤالُ هو ما يلزم أن ينظر فيه شخص.
     *
     * @return bool هل يقف حتى ينظر شخص
     */
    private function forgets(ConnectStream $stream, ConnectRun $run): bool
    {
        // قد تكون قراءةٌ كاملةٌ بجانب هذه جاءت بعلامةٍ أخرى. وترتيبُ المفاتيح لا يعني شيئاً
        if ($stream->cursor != $run->cursor_before) return false;
        $stream->cursor = null;

        return ConnectRun::query()->where('connect_stream_id', $stream->id)->where('mode', Taking::FULL)->where('state', ConnectRun::WHOLE)->where('ended_at', '>', now()->subHours(self::FRESH_HOURS))->exists();
    }

    /**
     * من متى إلى متى كانت قراءةٌ بلغت آخرَها.
     *
     * @return array{0: ?CarbonImmutable, 1: CarbonImmutable}
     */
    private static function span(ConnectRun $run, Reads $reads, ConnectSource $source, CarbonImmutable $began): array
    {
        $zone = Rhythm::zone($reads, $source);

        // يعطي كلَّ ما عنده، أو كلَّ ما استجدّ منذ علامته؛ وأوّلُ مرّةٍ هي كلُّ شيء
        if (! Rhythm::goesByTime($reads)) return [$run->mode === Taking::INCREMENTAL && ($reads->by['kind'] ?? 'none') === 'cursor' ? $run->since_at : null, $began];

        if ($run->from_day !== null && $run->to_day !== null) {
            $to = Rhythm::day($run->to_day, $zone)->endOfDay();

            return [Rhythm::day($run->from_day, $zone), $to->greaterThan($began) ? $began : $to];
        }

        return [$run->since_at ?? $began->setTimezone($zone)->startOfDay()->subDays($reads->daysBack), $began];
    }

    private function beganAt(ConnectRun $run, ConnectStream $stream, ConnectSource $source): ?CarbonImmutable
    {
        if ($run->began_at === null) return null;

        try {
            $reads = $this->its->reads($this->its->account($source), $stream->dataset);
        } catch (Refused) {
            return null;
        }

        return Rhythm::goesByTime($reads) ? self::span($run, $reads, $source, $run->began_at)[0] : null;
    }

    private function end(ConnectRun $run, string $state, ?string $why, ?string $detail = null): void
    {
        $run->fill(['state' => $state, 'why' => $why, 'detail' => $detail === null ? null : Refusals::code($detail), 'ended_at' => now(), 'lease' => null, 'lease_until' => null])->save();
        ConnectRunKeys::query()->where('connect_run_id', $run->id)->delete();
    }
}
