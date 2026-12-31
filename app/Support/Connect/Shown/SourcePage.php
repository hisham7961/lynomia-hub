<?php

namespace App\Support\Connect\Shown;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Manifest\Reads;
use App\Support\Connect\Runs\Coverage;
use App\Support\Connect\Runs\Its;
use App\Support\Connect\Runs\Rhythm;
use App\Support\Connect\Said;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Datasets\Words;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * ما يستطيع مصدرٌ أن يقوله، وما يُقرأ منه، وإلى أين بلغ، وما جاء في كلِّ قراءة، وما لم يُدخَل ولماذا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Http/Controllers/Api/V1/Enterprise/Runs/{StreamsController,RunsController,RefusedController}.php
 */
final readonly class SourcePage
{
    public const RUNS = 15;

    public const REFUSED = 50;

    public function __construct(private Its $its, private Coverage $coverage, private MessagesPart $messages) {}

    /** @return array<string, mixed> */
    public function of(ConnectSource $source, User $reader): array
    {
        $account = $this->its->account($source);
        $mayManage = Keepers::holds($reader, (string) $source->company_id);
        $streams = ConnectStream::where('connect_source_id', $source->id)->get()->keyBy('id');
        $isGiven = $source->state === ConnectSource::GIVEN;
        try {
            [$offered, $whyNot] = [$isGiven ? $this->its->datasets($account) : [], $isGiven ? $this->its->whyNot($source, $account) : 'source_of_no_company'];
        } catch (Refused $refused) {
            [$offered, $whyNot] = [[], $refused->detail ?? $refused->why];
        }
        $covered = $this->coverage->ofStreams(new Collection([(string) $account->id => $account]), new Collection([(string) $source->id => $source]), $streams);
        $runs = ConnectRun::where('connect_source_id', $source->id)->latest('id')->limit(self::RUNS)->get();
        // ما ينتظر أو يقف يظهر مهما كان قديماً: هو ما يُفعل به شيء
        $live = ConnectRun::where('connect_source_id', $source->id)->whereIn('state', ConnectRun::LIVE)->latest('id')->limit(self::RUNS)->get();
        $runs = $live->concat($runs)->unique('id')->sortByDesc('id')->values();
        $aside = ConnectRefused::where('connect_source_id', $source->id)->where('state', ConnectRefused::OPEN);
        $open = $aside->clone()->latest('last_at')->latest('id')->limit(self::REFUSED)->get();
        $people = People::of([...$runs->pluck('asked_by'), ...$runs->pluck('stopped_by'), $source->given_by]);
        $byDataset = $streams->keyBy('dataset');
        // ما تركته نسخةٌ أحدثُ من الموصل يبقى ليُرى بما جاء به
        $datasets = array_values(array_unique([...$offered, ...$streams->pluck('dataset')->all()]));

        return [
            'source' => $source, 'kind' => Said::of('kind', $source->kind), 'state' => Said::of('source', $source->state), 'company' => (string) Company::query()->whereKey($source->company_id)->value('name_ar'),
            // حسابٌ لشركةٍ لا يراها القارئ لا يُسمّى له
            'account' => Keepers::readers($reader, [(string) $account->company_id]) === [] ? null : $account, 'held_back' => $source->held_back_at === null ? null : Said::of('held_back', $source->held_back_why),
            'why_not' => $whyNot === null ? null : Said::why($whyNot), 'may_manage' => $mayManage, 'is_given' => $isGiven, 'given_by' => $people[(string) $source->given_by] ?? null,
            'streams' => array_map(fn (string $dataset): array => $this->stream($source, $account, $dataset, $byDataset->get($dataset), $covered, $mayManage, $whyNot === null), $datasets),
            'messages' => $this->messages->of($source, $mayManage),
            'runs' => array_values($runs->map(fn (ConnectRun $run): array => $this->run($run, $streams, $people, $mayManage))->all()),
            'refused' => array_values($open->map(static fn (ConnectRefused $one): array => ['id' => $one->id, 'dataset' => Words::dataset($one->dataset), 'key' => $one->key, 'field' => $one->field === null ? null : Words::field($one->field), 'why' => Said::why($one->why), 'times' => $one->times, 'first_at' => $one->first_at, 'last_at' => $one->last_at, 'may_ask' => $mayManage && $one->key !== null])->all()),
            'refused_all' => $open->count() < self::REFUSED ? $open->count() : $aside->clone()->count(),
        ];
    }

    /**
     * @param  array<int, Covered>  $covered  برقم النوع
     * @return array<string, mixed>
     */
    private function stream(ConnectSource $source, ConnectAccount $account, string $dataset, ?ConnectStream $stream, array $covered, bool $mayManage, bool $mayRead): array
    {
        $its = $stream === null ? null : $covered[$stream->id];
        $reads = $this->reads($account, $dataset);
        $byTime = $reads !== null && Rhythm::goesByTime($reads);
        $isOn = $stream !== null && $stream->is_on;
        $isReady = $mayManage && $isOn && $mayRead && $reads !== null;
        // الأيّامُ كما يعدّها المصدر: هكذا تُطلب وهكذا تُقال
        $there = static fn (?CarbonImmutable $at): ?CarbonImmutable => $at?->setTimezone($source->zone ?: 'UTC');

        return [
            'dataset' => $dataset, 'name' => Words::dataset($dataset), 'is_on' => $isOn, 'every' => $stream === null ? null : Rhythm::told($stream->every_minutes), 'every_minutes' => $stream?->every_minutes, 'from_day' => $stream?->from_day,
            'offers' => $reads === null ? null : ['every' => self::rhythms($reads, $stream?->every_minutes), 'usual' => $reads->everyUsual, 'oldest' => $byTime ? Rhythm::oldest($reads, $source)->toDateString() : null, 'is_by_days' => $byTime, 'new_by' => Said::of('new_by', (string) ($reads->by['kind'] ?? 'none')), 'untold' => array_map(Words::field(...), $reads->untold())],
            'last' => $stream === null ? null : Said::of('stream', $stream->state), 'last_tone' => $stream === null ? '' : Tone::ofStream($stream->state), 'next_at' => $isOn ? $stream->next_at : null, 'why' => $its?->why === null ? null : Said::why($its->why), 'doubts' => $its?->why === 'missing_not_believed',
            'no_longer' => $stream === null ? [] : array_values(array_unique(array_map(Said::place(...), (array) (ConnectRun::lastThatTold($stream->id)->told['no_longer'] ?? [])))),
            'covered' => $its === null ? null : [
                'state' => $its->state, 'said' => Said::of('covered', $its->state), 'tone' => Tone::ofCovered($its->state), 'from' => $there($its->from), 'to' => $there($its->to), 'is_from_the_beginning' => $its->from === null && $its->to !== null,
                'holes' => array_map(static fn (array $hole): array => ['from' => $there($hole['from'])?->toDateString(), 'to' => $there($hole['to'])?->toDateString()], $its->holes), 'asked_at' => $its->askedAt, 'whole_at' => $its->wholeAt, 'kept_aside' => $its->keptAside,
            ],
            'may' => array_keys(array_filter(['choose' => $mayManage && (($reads !== null && $source->state === ConnectSource::GIVEN) || $isOn), 'read_now' => $isReady, 'read_days' => $isReady && $byTime, 'compare' => $isReady && $byTime && ! $reads->isWhole])),
        ];
    }

    /**
     * @param  Collection<array-key, ConnectStream>  $streams  برقمها
     * @param  array<string, string>  $people
     * @return array<string, mixed>
     */
    private function run(ConnectRun $run, Collection $streams, array $people, bool $mayManage): array
    {
        return [
            'id' => $run->id, 'dataset' => Words::dataset((string) $streams->get($run->connect_stream_id)?->dataset), 'mode' => Said::of('mode', $run->mode), 'from' => $run->from_day, 'to' => $run->to_day,
            'code' => $run->state, 'state' => Said::of('run', $run->state), 'tone' => Tone::ofRun($run->state), 'why' => $run->why === null ? null : Said::why($run->why, $run->detail),
            // لم يطلبها أحد: طلبتها الساعة
            'by' => $people[(string) $run->asked_by] ?? null, 'stopped_by' => $people[(string) $run->stopped_by] ?? null, 'at' => $run->began_at ?? $run->created_at, 'ended_at' => $run->ended_at, 'due_at' => $run->state === ConnectRun::QUEUED ? $run->due_at : null,
            'pages' => $run->pages, 'seen' => $run->rows_seen, 'fresh' => $run->rows_fresh, 'changed' => $run->rows_changed, 'gone' => $run->rows_gone, 'refused' => $run->rows_refused,
            // كلماتٌ قالها المزوّدُ ولا يعرفها الموصل، كما وردت. دخلت صفوفُها وبقي مكانُ الكلمة مجهولاً
            'unknown' => array_slice(array_map(static fn (int|string $word): string => Said::theirWord((string) $word), array_keys((array) ($run->told['words'] ?? []))), 0, 8),
            'may' => $mayManage && $run->isLive() ? ($run->state === ConnectRun::STOPPED ? 'go_on' : 'stop') : null,
        ];
    }

    /**
     * ما يُختار منه كلَّ كم يُقرأ: لا أكثرَ ممّا يسمح به المزوّد، ولا أندرَ ممّا يصحّ.
     *
     * @return array<int, string> بالدقائق
     */
    private static function rhythms(Reads $reads, ?int $now): array
    {
        $all = array_filter([5, 10, 15, 30, 60, 120, 180, 360, 720, 1_440, 2_880, 10_080, $reads->everyLeast, $reads->everyUsual, (int) $now], static fn (int $one): bool => $one >= max(1, $reads->everyLeast) && $one <= Rhythm::SELDOM);
        sort($all);
        $said = [];
        foreach (array_unique($all) as $one) $said[$one] = Rhythm::told($one);

        return $said;
    }

    private function reads(ConnectAccount $account, string $dataset): ?Reads
    {
        try {
            return $account->origin === ConnectAccount::FILE ? null : $this->its->reads($account, $dataset);
        } catch (Refused) {
            return null;
        }
    }
}
