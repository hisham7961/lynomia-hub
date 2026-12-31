<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\Keepers;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Datasets\Words;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **ما يُقرأ من مصدر، وكم مرّة، ومنذ أيِّ يوم**: يختاره شخصٌ لكلِّ نوع، ولا يُقرأ شيءٌ حتى يفعل.
 *
 * ومن يناديه يسأل {@see Keepers} أوّلاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/StreamDesk.php
 */
final readonly class StreamDesk
{
    public const AUDIT = 'اختيار ما يُقرأ من مصدر';

    /** كلَّ كم يومٍ تُقارَن الأيّامُ الأخيرةُ بما عند المصدر */
    public const COMPARE_EVERY_DAYS = 7;

    public function __construct(private Its $its, private RunDesk $desk, private Ending $ending) {}

    /**
     * @param  ?int  $everyMinutes  فارغٌ = المعتادُ عند هذا المزوّد
     * @param  ?CarbonImmutable  $from  أوّلُ يومٍ يُراد؛ وفارغٌ = إلى أبعد ما يبلغه المزوّد
     *
     * @throws RunRefused
     */
    public function choose(ConnectSource $source, string $dataset, bool $isOn, ?int $everyMinutes, ?CarbonImmutable $from, User $by): ConnectStream
    {
        $account = $this->its->account($source);

        try {
            $reads = $this->its->reads($account, $dataset);
        } catch (Refused $refused) {
            // ما لم يعد موصلُه يقوله يُطفأ، ولا يُختار منه غيرُ ذلك
            $stands = ConnectStream::where('connect_source_id', $source->id)->firstWhere('dataset', $dataset);

            return $isOn || $stands === null ? throw new RunRefused('not_now', ['why' => $refused->detail ?? $refused->why]) : $this->turnOff($stands, $by);
        }

        if ($isOn && $source->state !== ConnectSource::GIVEN) throw new RunRefused('not_now', ['why' => 'source_of_no_company']);

        $every = $everyMinutes ?? $reads->everyUsual;
        if ($every < $reads->everyLeast) throw new RunRefused('too_often', ['minutes' => $reads->everyLeast]);
        if ($every > Rhythm::SELDOM) throw new RunRefused('too_seldom', ['minutes' => Rhythm::SELDOM]);

        $byTime = Rhythm::goesByTime($reads);
        $oldest = Rhythm::oldest($reads, $source);
        if ($from !== null && ! $byTime) throw new RunRefused('not_by_days');
        if ($from !== null && $from->toDateString() < $oldest->toDateString()) throw new RunRefused('before_its_history', ['day' => $oldest->toDateString()]);
        if ($from !== null && $from->toDateString() > now()->setTimezone(Rhythm::zone($reads, $source))->toDateString()) throw new RunRefused('days_to_come');

        // الصفُّ يُكتب أوّلاً ثم يُقفل: اثنان معاً يجدان الواحدَ نفسَه
        ConnectStream::query()->insertOrIgnore(['company_id' => $source->company_id, 'connect_source_id' => $source->id, 'dataset' => $dataset, 'every_minutes' => $every, 'created_at' => now(), 'updated_at' => now()]);

        [$stream, $begins] = DB::transaction(function () use ($source, $dataset, $isOn, $every, $from, $by, $byTime, $oldest): array {
            $stream = ConnectStream::where('connect_source_id', $source->id)->where('dataset', $dataset)->lockForUpdate()->firstOrFail();
            $before = self::chosen($stream);
            $begins = $isOn && $stream->mark_at === null && $stream->whole_at === null;
            $stream->fill([
                'is_on' => $isOn, 'every_minutes' => $every, 'from_day' => $byTime ? ($from ?? $stream->from_day ?? $oldest) : null, 'set_by' => (string) $by->id,
                'on_since' => $isOn ? ($stream->is_on ? $stream->on_since : now()) : null, 'late_since' => $isOn && $stream->is_on ? $stream->late_since : null,
                // من الآن يُقرأ ما مضى بجانب ما يستجدّ، ولا يؤخّر شيئاً منه
                'mark_at' => $begins && $byTime ? now() : $stream->mark_at,
                'compare_at' => $byTime && $isOn ? ($stream->compare_at ?? now()->addDays(self::COMPARE_EVERY_DAYS)) : $stream->compare_at,
            ]);
            $stream->fill(['next_at' => $isOn ? Rhythm::next($stream, CarbonImmutable::now()) : null])->save();
            self::audit($stream, $before, $by);
            if (! $isOn) $this->endWhatReads($stream);

            return [$stream, $begins];
        }, 3);

        if ($begins && $this->its->whyNot($source, $account) === null) $this->desk->ask($stream, ($reads->by['kind'] ?? 'none') === 'none' ? Taking::INCREMENTAL : Taking::FULL, null, $by);

        return $stream->refresh();
    }

    /**
     * ما يُختار دفعةً واحدة: كلٌّ بإيقاعه المعتاد، ومن اليوم المطلوب، أو من أقدم يومٍ يعطيه المزوّدُ منه.
     * يُنظر فيها كلِّها أوّلاً: ما لا يصحّ منها يردّ الاختيارَ كلَّه.
     *
     * @param  list<string>  $datasets
     *
     * @throws RunRefused
     */
    public function chooseThese(ConnectSource $source, array $datasets, ?CarbonImmutable $from, User $by): void
    {
        $account = $this->its->account($source);
        $firsts = [];

        foreach ($datasets as $dataset) {
            try {
                $reads = $this->its->reads($account, $dataset);
            } catch (Refused $refused) {
                throw new RunRefused('not_now', ['why' => $refused->detail ?? $refused->why]);
            }
            $first = $from === null || ! Rhythm::goesByTime($reads) ? null : $from;
            if ($first !== null && $first->toDateString() > now()->setTimezone(Rhythm::zone($reads, $source))->toDateString()) throw new RunRefused('days_to_come');
            $oldest = Rhythm::oldest($reads, $source);
            $firsts[$dataset] = $first !== null && $first->toDateString() < $oldest->toDateString() ? $oldest : $first;
        }

        foreach ($firsts as $dataset => $first) $this->choose($source, $dataset, true, null, $first, $by);
    }

    /** كما يقف، بلا كلمةٍ عن إيقاعه وأوّل يومه: لا أحدَ يستطيع أن يقولها الآن */
    private function turnOff(ConnectStream $stream, User $by): ConnectStream
    {
        return DB::transaction(function () use ($stream, $by): ConnectStream {
            $now = ConnectStream::query()->lockForUpdate()->findOrFail($stream->id);
            $before = self::chosen($now);
            $now->fill(['is_on' => false, 'set_by' => (string) $by->id, 'on_since' => null, 'late_since' => null, 'next_at' => null])->save();
            self::audit($now, $before, $by);
            $this->endWhatReads($now);

            return $now;
        }, 3);
    }

    /**
     * صار المصدرُ يُحسب بساعةٍ أو بعملةٍ أخرى: يُنسى إلى أين بلغت كلُّ قراءةٍ منه، ويختار شخصٌ ثانيةً ما يُقرأ. ولا تُكمَل
     * قراءةٌ قائمةٌ ولا منقطعة: أوّلُها قيل بغير ما يُقال به آخرُها. داخل معاملةٍ من {@see \App\Support\Connect\Life\SourceDesk}.
     */
    public function startAnew(ConnectSource $source): void
    {
        foreach (ConnectStream::where('connect_source_id', $source->id)->orderBy('id')->lockForUpdate()->get() as $stream) {
            foreach (ConnectRun::where('connect_stream_id', $stream->id)->where('live_lane', '<>', null)->orderBy('id')->lockForUpdate()->get() as $run) $this->ending->over($run, 'replaced');
            ConnectRun::query()->where('connect_stream_id', $stream->id)->where('cursor', '<>', null)->update(['cursor' => null]);
            ConnectStream::query()->whereKey($stream->id)->update(['is_on' => false, 'next_at' => null, 'mark_at' => null, 'cursor' => null, 'covers' => null, 'whole_at' => null]);
        }
    }

    /** ما جاء من قراءةٍ جاريةٍ يبقى، وما نقصها يُقرأ حين يُفتح هذا ثانية */
    private function endWhatReads(ConnectStream $stream): void
    {
        foreach (ConnectRun::where('connect_stream_id', $stream->id)->where('live_lane', '<>', null)->lockForUpdate()->get() as $run) $this->ending->over($run, 'turned_off');
    }

    /** @return array{is_on: bool, every: string, from: ?string} */
    private static function chosen(ConnectStream $stream): array
    {
        return ['is_on' => $stream->is_on, 'every' => Rhythm::told($stream->every_minutes), 'from' => $stream->from_day?->toDateString()];
    }

    /** @param  array{is_on: bool, every: string, from: ?string}  $before */
    private static function audit(ConnectStream $stream, array $before, User $by): void
    {
        hub_audit(self::AUDIT, Keepers::MODULE, null, Words::dataset($stream->dataset), [
            'user_id' => (string) $by->id, 'company_id' => $stream->company_id, 'before' => $before, 'after' => self::chosen($stream) + ['source' => $stream->connect_source_id],
        ]);
    }
}
