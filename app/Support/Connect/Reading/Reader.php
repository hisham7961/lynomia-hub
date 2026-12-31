<?php

namespace App\Support\Connect\Reading;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Adapters\Known;
use App\Support\Connect\Contracts\AsksAProvider;
use App\Support\Connect\Contracts\FetchesWhatWasMade;
use App\Support\Connect\Contracts\KnowsTheNumbers;
use App\Support\Connect\Contracts\LaidAside;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\ReadsASource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Reply;
use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Connect\Contracts\Wanted;
use App\Support\Connect\Contracts\WhichNumbers;
use App\Support\Connect\Manifest\Asked;
use App\Support\Connect\Manifest\Blanks;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\Place;
use App\Support\Connect\Manifest\Reads;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Intake\Persons;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Support\Arr;
use LogicException;
use Throwable;

/**
 * يقرأ أيَّ نوعٍ من أيِّ مصدرٍ ببيانه. لا يعرف مزوّداً: ما يختلفون فيه يقف في البيان، وما لا يقوله بيانٌ في أحد الأصناف
 * الأربعة الصغيرة التي يجوز أن يسمّيها.
 *
 * ولا ينتهي حسناً إلا حيث قال المزوّدُ إنّه لا مزيدَ ووافق ما قاله ما جاء. وكلُّ نهايةٍ أخرى `Refused` بعد الصفحات التي
 * جاءت، فيعرف من يشغّله أنّ جزءاً ناقص.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/Reader.php
 */
final class Reader implements ReadsASource
{
    public const MOST_PAGES = 10_000;

    /** بعد كذا سؤالاً تابعاً تُسلَّم الصفوفُ المنجزة، ويمكن أن تكمل القراءةُ من هناك. */
    public const THEN_A_PART = 50;

    /** كم صفحةً لسؤالٍ تابعٍ واحد. */
    public const MOST_THEN_PAGES = 200;

    /** كم مرّةً تُبدأ من جديدٍ قائمةٌ فقدت أحدَ أشيائها أثناء القراءة قبل أن تُترك لاحقاً. */
    private const MOST_AGAIN = 3;

    /** كذا رقماً مردوداً واحداً بعد واحدٍ وبلا جوابٍ قبلها: يُصدَّق أنّها كلُّها. */
    private const MOST_TURNED_DOWN = 5;

    /** صفوفُ صفحةٍ واحدةٍ حيث يعطي المزوّدُ كلَّ شيءٍ دفعة. */
    private const SLICE = 1_000;

    /** كم يُترك تقريرٌ لم يجهز. */
    private const REPORT_WAIT = 60;

    public function __construct(
        private readonly AsksAProvider $gate,
        private readonly Manifests $manifests,
        private readonly SaysWhetherToRead $switch,
        private readonly Persons $persons,
        private readonly KnowsTheNumbers $numbers,
    ) {}

    public function pages(ConnectSource $source, string $dataset, Wanted $wanted): Generator
    {
        [$source, $account] = $this->standing($source);
        $manifest = $this->manifests->of($account);
        $reads = $manifest->dataset($dataset);
        $asking = Asking::for($account, $manifest);
        $zone = $reads->zone === 'source' ? ($source->zone ?: 'UTC') : $reads->zone;
        $readAt = $wanted->readAt ?? CarbonImmutable::now();
        $one = new ReadingOfOne($this->gate, $account, $asking, $reads, $source->source_key, $source->currency, $readAt);

        if ($wanted->key !== null) {
            $page = $this->oneThing($one, $source, $reads, $wanted->key);
            $this->standing($source);
            yield $page;

            return;
        }

        if (($reads->by['kind'] ?? null) === 'numbers') {
            foreach ($this->byNumbers($one, $source, $reads, $wanted, $manifest->ask('probe')) as $page) {
                $this->standing($source);
                yield $page;
                $this->standing($source);
            }

            return;
        }

        $taken = 0;
        // ما تخصّه أسئلةُ قائمةٍ كلُّها، يُحفظ ليسأل ما يأتي في شريحةٍ لاحقةٍ عن الشيء نفسِه.
        $span = $wanted->cursor['span'] ?? null;

        // قائمةٌ تقولها أسئلةٌ عدّةٌ لا تكتمل إلا مع آخرها.
        foreach ([$reads, ...$reads->parts] as $part => $reads) {
            if ($part < (int) ($wanted->cursor['part'] ?? 0)) {
                continue;
            }

            $isLastPart = $part === count($manifest->dataset($dataset)->parts);
            $here = match (true) {
                $part === (int) ($wanted->cursor['part'] ?? 0) && array_diff_key($wanted->cursor ?? [], ['part' => 1, 'span' => 1]) !== [] => $wanted,
                $part === 0 => $wanted,
                $span !== null => self::ofPart($wanted, $span, $reads, $zone),
                default => new Wanted($wanted->mode, $wanted->since, $wanted->days, mostRows: $wanted->mostRows),
            };
            $one = $part === 0 ? $one : new ReadingOfOne($this->gate, $account, $asking, $reads, $source->source_key, $source->currency, $readAt);
            $spans = new Spans($reads, $here, $zone);
            $all = $spans->all();
            $asked = 0;

            // الأيّامُ التي سُمّيت، أو اللحظةُ التي قُرئ إليها آخرَ مرّةٍ وأين تنتهي هذه القراءة.
            if ($manifest->dataset($dataset)->parts !== [] && $span === null && $all[0]->from !== null) {
                $begins = $wanted->days !== null ? ['from' => $all[0]->cursor()['from']] : array_filter(['since' => $wanted->since?->utc()->toIso8601ZuluString()]);
                $span = $begins + ['until' => $all[0]->cursor()['until']];
            }

            for ($nth = 0; $nth < count($all); $nth++) {
                $now = $all[$nth];
                $one->anotherSpan();
                $pages = match (true) {
                    $reads->made !== null => $this->made($one, $account, $source, $reads, $now, $zone),
                    $reads->report !== null => $this->report($one, $source, $reads, $now),
                    default => $this->span($one, $source, $reads, $now, $wanted, $spans),
                };

                foreach ($pages as [$page, $mark]) {
                    // وهي في الطريق قد يُوجَّه الحسابُ إلى غيره. وحينها لا يعرف أحدٌ لمن هذه الصفحة.
                    $this->standing($source);
                    $asked++;

                    if ($page->isLast && ! isset($all[$nth + 1]) && ($meanwhile = $spans->meanwhile($now, $asked)) !== null) {
                        $all[] = $meanwhile;
                        $asked = 0;
                    }

                    $isLastSpan = ! isset($all[$nth + 1]);
                    $isLast = $page->isLast && $isLastSpan && $isLastPart;
                    $after = match (true) {
                        ! $page->isLast => $page->cursor,
                        ! $isLastSpan => $all[$nth + 1]->cursor(),
                        default => $isLastPart ? null : ['part' => $part + 1],
                    };
                    $after = $after === null || $part === 0 ? $after : $after + ['part' => $part];
                    $after = $after === null || $span === null ? $after : $after + ['span' => $span];
                    $page = new Page($page->rows, $page->refused, $isLast ? ($mark === null ? null : ['mark' => $mark]) : $after, $isLast, $page->toldTotal, $page->unknownWords, $page->missing, $page->isWaiting);
                    $taken += count($page->rows);

                    if ($wanted->mostRows !== null && $taken >= $wanted->mostRows) {
                        yield new Page(array_slice($page->rows, 0, count($page->rows) - ($taken - $wanted->mostRows)), $page->refused, $page->cursor, false, $page->toldTotal, $page->unknownWords, $page->missing);

                        return;
                    }

                    yield $page;
                    $this->standing($source);
                }
            }
        }
    }

    /**
     * الزمنُ نفسُه يسأل عنه سؤالٌ آخرُ من القائمة بقدر ما يبلغ. أيّامٌ مسمّاةٌ لا يبلغها تُرفض هناك؛ وحيث يُراد الجديدُ وحده
     * يبدأ حيث يبدأ مزوّدُه.
     *
     * @param  array<string, string>  $span
     */
    private static function ofPart(Wanted $wanted, array $span, Reads $reads, string $zone): Wanted
    {
        if (isset($span['from'])) {
            $day = static fn (string $at): CarbonImmutable => CarbonImmutable::parse($at)->setTimezone($zone);

            return new Wanted($wanted->mode, days: new Span($day($span['from']), $day($span['until'])), mostRows: $wanted->mostRows);
        }

        $since = isset($span['since']) ? CarbonImmutable::parse($span['since']) : null;
        $isReached = $since?->greaterThanOrEqualTo(CarbonImmutable::now($zone)->startOfDay()->subDays($reads->daysBack));

        return new Wanted($wanted->mode, $isReached === true ? $since : null, cursor: ['until' => $span['until']], mostRows: $wanted->mostRows);
    }

    /**
     * المصدرُ وحسابُه كما هما الآن، كلٌّ في شركته. بين صفحتين قد يُسحب حقٌّ أو يُبدَّل، أو يُسند المصدرُ إلى شركةٍ أخرى، أو
     * تُطفأ القدرة.
     *
     * @return array{0: ConnectSource, 1: ConnectAccount}
     */
    private function standing(ConnectSource $source): array
    {
        $now = ConnectSource::query()->where('company_id', $source->company_id)->find($source->id);

        if ($now === null || $now->state !== ConnectSource::GIVEN) {
            throw new Refused(Refused::NOT_ASKED, 'source_of_no_company');
        }

        if ($now->held_back_at !== null) {
            throw new Refused(Refused::NOT_ASKED, 'source_held_back');
        }

        $off = $this->switch->whyNot((string) $now->company_id);

        if ($off !== null) {
            throw new Refused(Refused::NOT_ASKED, $off);
        }

        $account = ConnectAccount::query()->where('company_id', $now->held_by)->find($now->connect_account_id);

        return [$now, $account ?? throw new Refused(Refused::NOT_ASKED, 'account_gone')];
    }

    /** @return Generator<int, array{0: Page, 1: mixed}> كلُّ صفحة، والعلامةُ التي يُبدأ بها المرّةَ التالية حيث يعطيها المزوّد */
    private function span(ReadingOfOne $one, ConnectSource $source, Reads $reads, OneSpan $span, Wanted $wanted, Spans $spans): Generator
    {
        $pages = new Pages($reads->pages, $reads->size);
        [$at, $number, $soFar, $before, $of, $left] = [$span->at ?? $pages->begins(), $span->pages, $span->rows, $span->before, $span->of, $span->after];
        $isByNumber = in_array($reads->pages['kind'], ['number', 'offset'], true);
        $isSorted = $isByNumber && isset($reads->pages['sorted_by']);
        [$again, $known] = [0, []];

        while (true) {
            if (++$number > self::MOST_PAGES) {
                throw new Refused(Refused::NOT_AN_ANSWER, 'too_many_pages');
            }

            $put = $pages->put($at);

            if (($reads->by['kind'] ?? null) === 'cursor' && ($put['words']['cursor'] ?? null) === null) {
                $put['words']['cursor'] = $spans->mark;
            }

            [$call, $reply] = $one->ask($reads->ask, [...$span->words, ...$put['words'], 'size' => $reads->size], $put['turned'], $put['more']);
            $raws = self::raws($reads->ask, $reply);
            $these = $raws === [] ? null : hash('sha256', serialize($raws));
            $now = $isByNumber ? $pages->toldNumber($reply) : null;

            // خرج أحدُها من القائمة فصعد كلُّ ما بعده واحداً: ما في هذه الصفحة الآن ليس كلَّ ما بعد السابقة.
            if ($of !== null && $now !== null && $now < $of) {
                if (++$again > self::MOST_AGAIN) {
                    throw new Refused(Refused::NOT_AN_ANSWER, 'list_moves');
                }

                [$at, $soFar, $before, $of, $left] = [$pages->begins(), 0, null, null, null];

                continue;
            }

            $of ??= $now;

            if ($these !== null && $these === $before) {
                throw new Refused(Refused::NOT_AN_ANSWER, 'page_repeats');
            }

            $soFar += count($raws);
            $next = $pages->next($call, $reply, $at, count($raws), $soFar);
            $told = $pages->toldRows($reply);
            $isShort = $next === null && $told !== null && $soFar < $told;
            $reaches = $next !== null && $isSorted ? $this->rowsOf($reads, $source)->reaches($raws, $reply->body) : null;
            $onward = $reaches === null ? null : $spans->onward($span, $reaches, $number, $these);
            $goesOn = $next === null ? null : ($onward ?? $span->withNext($next, $number, $soFar, $these, $of))->cursor();
            $newMark = ($reads->by['kind'] ?? null) === 'cursor' && is_array($reply->body) ? Place::read($reads->by['next'])->in($reply->body, [], $reply->body)[1] : null;

            // حين يُكمل قبل نهايتها بقليل تأتي آخرُ أشياء الصفحة السابقة مرّةً أخرى.
            $digests = $isSorted ? array_map(static fn (array $raw): string => hash('sha256', serialize($raw[0])), $raws) : [];
            $new = array_values(array_diff_key($raws, array_intersect($digests, $known)));
            $known = $digests;

            // صفحةٌ تُركت في وسطها تُكمل بعد آخر صفٍّ سُلّم.
            $within = static fn (string $after): array => $span->within($at, $number - 1, $soFar - count($raws), $before, $of, $after)->cursor();

            foreach ($this->sliced($one, $source, $reads, $new, $reply->body, $next === null && ! $isShort, $goesOn ?? $span->cursor(), $isSorted && $number > 1 ? null : $told, $within, $left, $span->words) as $page) {
                yield [$page, is_scalar($newMark) ? $newMark : null];
            }

            $left = null;

            if ($isShort) {
                throw new Refused(Refused::NOT_AN_ANSWER, 'total_does_not_fit');
            }

            if ($next === null) {
                return;
            }

            if ($onward !== null) {
                [$span, $next, $soFar, $of] = [$onward, $pages->begins(), 0, null];
            }

            [$at, $before] = [$next, $these];
        }
    }

    /**
     * مزوّدٌ لا يعطي شيئاً من نفسه. يُسأل عن الأرقام التي تعرفها الشركة، بضعةً في كلِّ مرّة، ويُكمل من آخر رقمٍ سُئل عنه.
     *
     * وجوابُ «لا يُسأل عن هذا الرقم» يخصّ الرقمَ وحده حيث أُجيب غيرُه وما زال السؤالُ البريءُ يُجاب. وإلا فهو عن الحقّ.
     *
     * @return Generator<int, Page>
     */
    private function byNumbers(ReadingOfOne $one, ConnectSource $source, Reads $reads, Wanted $wanted, Asked $harmless): Generator
    {
        $atOnce = max(1, (int) ($reads->by['at_once'] ?? 1));
        $after = isset($wanted->cursor['number']) ? (string) $wanted->cursor['number'] : null;
        $taken = 0;
        $settings = $one->settings();
        // بعضُ شركات الشحن تحمل اسمَ من يشغّلها، ولا يعرفه إلا من ربطها.
        $names = array_map(static fn (string $one): string => mb_strtolower(trim((string) Blanks::fill($one, $settings))), (array) $reads->by['carriers']);
        $which = new WhichNumbers($names, $reads->by['like'] ?? null, ($reads->by['proves'] ?? false) === true, $reads->daysBack, (int) ($reads->by['after_its_end'] ?? 3));

        if ($after === null && ! $this->numbers->hasAny($source, $which)) {
            throw new Refused(Refused::NOT_ASKED, 'no_numbers_yet');
        }

        $keys = $this->numbers->toAsk($source, $which, $after, $atOnce);
        // رُدّت قبل أن يُجاب شيء. وما دام ذلك كلَّ شيءٍ لا يُقال عن الأرقام.
        $aside = [];
        $isAnswered = $after !== null;

        do {
            try {
                $page = $keys === [] ? new Page([], [], null, true) : $this->told($one, $source, $reads, $reads->ask, $keys);
                $isAnswered = true;
            } catch (Refused $refused) {
                if ($refused->why !== Refused::NOT_ALLOWED || count($keys) !== 1) {
                    throw $refused;
                }

                $aside[] = ['key' => $keys[0], 'why' => Refused::NOT_ALLOWED, 'field' => null];
                $page = new Page([], [], null, true);

                // جوابُ السؤال البريء وحده يُحسب علامةً على صحّة الحساب.
                if ($isAnswered) {
                    $one->ask($harmless, []);
                } elseif (count($aside) >= self::MOST_TURNED_DOWN) {
                    throw $refused;
                }
            }

            $last = Arr::last($keys);
            $next = $last === null ? [] : $this->numbers->toAsk($source, $which, $last, $atOnce);
            $taken += count($page->rows);
            $isEnough = $wanted->mostRows !== null && $taken >= $wanted->mostRows;

            if (! $isAnswered) {
                $keys = $next === [] ? throw new Refused(Refused::NOT_ALLOWED) : $next;

                continue;
            }

            yield new Page($page->rows, [...$aside, ...$page->refused], $next === [] ? null : ['number' => $last], $next === [], null, $page->unknownWords, $page->missing, notThere: $page->notThere);
            $aside = [];
            $keys = $isEnough ? [] : $next;
        } while ($keys !== []);
    }

    /**
     * ما يقوله مزوّدٌ عن هذه الأرقام. ما لا يعرفه يُعدّ، وما لم يسأل عنه أحدٌ يُنحّى: بعضُهم يجيب بشيءٍ آخرَ يشبه رقمُه. وما
     * نُحّي ليس مجهولاً عنده، وعطلٌ منه بجانب كلِّ رقمٍ عطلُه هو.
     *
     * @param  non-empty-list<string>  $keys
     */
    private function told(ReadingOfOne $one, ConnectSource $source, Reads $reads, Asked $asked, array $keys): Page
    {
        [, $reply] = $one->ask($asked, ['key' => $keys[0], 'keys' => $keys]);
        $raws = self::rawsByKey($asked, $reply);
        $raws = count($keys) === 1 ? self::withItsNumber($reads, $raws, $keys[0]) : $raws;
        // من يحمله، لنظامٍ تعمل به شركاتٌ كثيرة: أوّلُ أسمائه كما كُتب.
        $carrier = trim((string) Blanks::fill((string) Arr::first((array) $reads->by['carriers']), $one->settings()));
        $raws = array_map(static fn (array $raw): array => [is_array($raw[0]) ? $raw[0] + ['@carrier' => $carrier] : $raw[0], $raw[1]], $raws);
        [$rows, $twice, $refused, $words, $missing] = [[], [], [], [], null];

        foreach ($this->sliced($one, $source, $reads, $raws, $reply->body, true, [], null) as $page) {
            foreach ($page->rows as $row) {
                if (! in_array($row->key, $keys, true)) {
                    $refused[] = ['key' => null, 'why' => 'another_number', 'field' => 'key'];

                    continue;
                }

                isset($rows[$row->key]) && $twice[$row->key] = true;
                $rows[$row->key] = $row;
            }

            foreach ($page->refused as $aside) {
                $aside['key'] ??= count($keys) === 1 ? $keys[0] : null;
                $refused[] = $aside['key'] === null || in_array($aside['key'], $keys, true) ? $aside : ['key' => null, 'why' => 'another_number', 'field' => 'key'];
            }

            $missing = $page->rows === [] ? $missing : array_values($missing === null ? $page->missing : array_intersect($missing, $page->missing));

            foreach ($page->unknownWords as $word => $times) {
                $words[$word] = ($words[$word] ?? 0) + $times;
            }
        }

        // طردان برقمٍ واحد: لا يستطيع أحدٌ أن يقول أيُّهما للشركة.
        foreach (array_keys($twice) as $key) {
            unset($rows[$key]);
            $refused[] = ['key' => (string) $key, 'why' => 'number_twice', 'field' => 'key'];
        }

        if ($rows === [] && count($refused) >= count($keys) && Arr::every($refused, static fn (array $one): bool => $one['why'] === Refused::THEIR_FAULT)) {
            throw new Refused(Refused::THEIR_FAULT, 'beside_the_number');
        }

        $laidAside = array_filter(array_column($refused, 'key'), is_string(...));
        $without = count(array_filter($refused, static fn (array $one): bool => $one['key'] === null && $one['why'] !== 'another_number'));
        $notThere = count(array_diff($keys, array_map(strval(...), array_keys($rows)), $laidAside));

        return new Page(array_values($rows), $refused, null, true, null, $words, $missing ?? [], notThere: max(0, $notThere - $without));
    }

    /**
     * جوابٌ عن رقمٍ واحدٍ لا يعيده دائماً، وبعضُهم لا يقول إلا ما وقع له شيئاً بعد شيء: فهي كلُّها طردٌ واحد.
     *
     * @param  list<array{0: mixed, 1: list<mixed>}>  $raws
     * @return list<array{0: mixed, 1: list<mixed>}>
     */
    private static function withItsNumber(Reads $reads, array $raws, string $key): array
    {
        if ($raws === []) {
            return $raws;
        }

        if (($reads->by['together'] ?? false) === true) {
            return [[['@rows' => array_column($raws, 0), '@number' => $key], []]];
        }

        return array_map(static fn (array $raw): array => [is_array($raw[0]) ? $raw[0] + ['@number' => $key] : $raw[0], $raw[1]], $raws);
    }

    /**
     * مزوّدٌ يكتب تقريراً أوّلاً. ومكانُه يُحفظ مع المؤشّر، فتقريرٌ طُلب يُسأل عنه ولا يُطلب مرّتين.
     *
     * @return Generator<int, array{0: Page, 1: null}>
     */
    private function report(ReadingOfOne $one, ConnectSource $source, Reads $reads, OneSpan $span): Generator
    {
        $adapter = Known::report((string) $reads->report);
        $ordered = is_array($span->at) && isset($span->at['report']) ? new Reply(200, [], $span->at['report'], 0, 0) : $one->say($adapter->order($reads->dataset, $span->wanted(), $one->settings()));
        $waits = $span->withNext(['report' => $ordered->body], $span->pages, 0, null);
        $look = $adapter->look($reads->dataset, $ordered);
        $looked = $look === null ? $ordered : $one->say($look);
        $take = $adapter->take($reads->dataset, $looked);

        // بعضُهم يقول أوّلاً أين يقع التقريرُ المنجز، وهو سؤالٌ إضافيّ.
        if ($take !== null && $take->of === "{$reads->dataset}.address") {
            $take = $adapter->take($reads->dataset, $one->say($take));
        }

        if ($take === null) {
            yield [new Page([], [], $waits->cursor(), false, isWaiting: true), null];

            throw new Refused(Refused::TOO_FAST, 'report_not_ready', againAfter: self::REPORT_WAIT);
        }

        $taken = $one->say($take);
        $raws = [];

        foreach ($adapter->rows($reads->dataset, $taken) as $row) {
            $raws[] = [$row, []];
        }

        foreach ($this->sliced($one, $source, $reads, $raws, null, true, $waits->cursor(), null) as $page) {
            yield [$page, null];
        }
    }

    /**
     * جوابٌ يُصنع أوّلاً. يُمرّ عليه مرّةً إلى آخره قبل أن يُقال منه صفّ: نصفُ تقريرٍ أو تقريرُ أيّامٍ أخرى لا يقول شيئاً.
     *
     * @return Generator<int, array{0: Page, 1: null}>
     */
    private function made(ReadingOfOne $one, ConnectAccount $account, ConnectSource $source, Reads $reads, OneSpan $span, string $zone): Generator
    {
        $made = $reads->made ?? throw new Refused(Refused::NOT_ASKED, 'question_not_named');
        $making = new Making($made, $one, $span);

        if (($waits = $making->waits()) !== null) {
            yield [new Page([], [], $waits->cursor(), false, isWaiting: true), null];

            throw new Refused(Refused::TOO_FAST, 'report_not_ready', againAfter: $made->againAfter);
        }

        $address = $making->address;
        $told = $address === null ? [[]] : TemporaryFolder::whileItTells(function (string $folder) use ($account, $reads, $made, $making, $span, $zone, $address): Generator {
            $gate = $this->gate instanceof FetchesWhatWasMade ? $this->gate : throw new Refused(Refused::NOT_ASKED, 'question_not_named');
            $gate->fetch($account, $reads->dataset, $address, "{$folder}/came");
            Unpacked::to("{$folder}/came", "{$folder}/report", $made);
            $report = new MadeRows($made, "{$folder}/report", $span->from?->setTimezone($zone)->toDateString(), $span->to?->setTimezone($zone)->toDateString());
            $report->isWhole();

            yield from $report->inParts(max(self::SLICE, $reads->size), $making->done);
        });
        [$held, $done] = [null, $making->done];

        // جزءٌ واحدٌ يُمسك حتى يُعرف أيتبعه غيرُه. والتقريرُ يبقى كما هو، فقراءةٌ تُكمَل
        // تتجاوز الصفوفَ التي قالتها.
        foreach ($told as $raws) {
            foreach ($held === null ? [] : $this->sliced($one, $source, $reads, $held, null, false, $making->after($done += count($held))->cursor(), null) as $page) {
                yield [$page, null];
            }

            $held = $raws;
        }

        foreach ($this->sliced($one, $source, $reads, $held ?? [], null, true, [], null) as $page) {
            yield [$page, null];
        }
    }

    private function oneThing(ReadingOfOne $one, ConnectSource $source, Reads $reads, string $key): Page
    {
        $asked = $reads->one ?? throw new Refused(Refused::NOT_ASKED, 'question_not_named');

        if (($reads->by['kind'] ?? null) === 'numbers') {
            return $this->told($one, $source, $reads, $asked, [$key]);
        }

        [, $reply] = $one->ask($asked, ['key' => $key]);

        foreach ($this->sliced($one, $source, $reads, self::rawsByKey($asked, $reply), $reply->body, true, [], null) as $page) {
            return $page;
        }

        return new Page([], [], null, true);
    }

    /**
     * @param  list<array{0: mixed, 1: list<mixed>}>  $raws
     * @param  array<string, mixed>  $cursor  أين يُكمل بعد هذه الصفحة
     * @param  ?Closure(string): array<string, mixed>  $within  أين يُكمل بعد صفٍّ منها. وحيث لا يُعرف تُؤخذ الصفحةُ ثانية
     * @param  ?string  $after  الصفُّ الذي أُنجز إليه
     * @param  ?array<string, scalar|null>  $span  ما يُسأل به سؤالٌ تابعٌ للمدّة نفسِها
     * @return Generator<int, Page>
     */
    private function sliced(ReadingOfOne $one, ConnectSource $source, Reads $reads, array $raws, mixed $whole, bool $isLast, array $cursor, ?int $told, ?Closure $within = null, ?string $after = null, ?array $span = null): Generator
    {
        $slices = $raws === [] ? [[]] : array_chunk($raws, max(self::SLICE, $reads->size));

        foreach ($slices as $nth => $slice) {
            $rows = $this->rowsOf($reads, $source);
            $slice = self::withTheMoment($slice, $one->readAt, $source->zone ?: 'UTC');
            $slice = array_values(array_filter($slice, static fn (array $raw): bool => $rows->isWanted($raw[0], $raw[1], $whole)));

            foreach ($reads->then === [] ? [[$slice, [], null]] : $one->further($rows, self::behind($after, $rows, $slice, $whole), $whole) as [$part, $aside, $upTo]) {
                $part = $reads->beside === [] || $span === null || $part === [] ? $part : $one->beside($part, $whole, $span);
                $part = $reads->shape === null ? [$part, []] : self::shaped($reads, $part);
                $read = $rows->of($part[0], $whole);
                $refused = [...$aside, ...$part[1], ...$read['refused']];

                // ما لم يحمله صفٌّ من الصفحة يُعرف حين تُرى كلُّها.
                if ($upTo !== null) {
                    yield new Page($read['rows'], $refused, $within === null ? null : $within($upTo), false, $told);

                    continue;
                }

                $isEnd = $nth === array_key_last($slices);

                yield new Page($read['rows'], $refused, $isEnd && $isLast ? null : ($isEnd ? $cursor : null), $isEnd && $isLast, $told, $rows->unknownWords(), $rows->missing());
            }
        }
    }

    private function rowsOf(Reads $reads, ConnectSource $source): Rows
    {
        return new Rows($reads, $this->persons, (string) $source->company_id, $source->currency, $source->zone ?: 'UTC', $source->source_key);
    }

    /**
     * الصفوفُ الباقية. وحيث ذهب الذي تُركت عنده فهي كلُّها.
     *
     * @param  list<array{0: mixed, 1: list<mixed>}>  $slice
     * @return list<array{0: mixed, 1: list<mixed>}>
     */
    private static function behind(?string $after, Rows $rows, array $slice, mixed $whole): array
    {
        foreach ($after === null ? [] : $slice as $nth => $raw) {
            if ($rows->keyOrNone($raw[0], $raw[1], $whole, $nth) === $after) {
                return array_slice($slice, $nth + 1);
            }
        }

        return $slice;
    }

    /**
     * بعضُهم يقول ما يقوم الآن ولا يقول متى: رصيد، أو مخزون. فتقف اللحظةُ التي تُحسب بها القراءةُ في الصفّ، `@read_at`
     * و`@read_on`، واحدةً في أوّل صفحةٍ وآخرها.
     *
     * @param  list<array{0: mixed, 1: list<mixed>}>  $slice
     * @return list<array{0: mixed, 1: list<mixed>}>
     */
    private static function withTheMoment(array $slice, CarbonImmutable $now, string $zone): array
    {
        $read = ['@read_at' => self::moment($now, 'iso', $zone), '@read_on' => self::moment($now, 'day', $zone)];

        return array_map(static fn (array $raw): array => [is_array($raw[0]) && ! array_is_list($raw[0]) ? $raw[0] + $read : $raw[0], $raw[1]], $slice);
    }

    /**
     * صفٌّ لا يصنع منه شكلٌ شيئاً يُنحّى وحده، وما بجانبه يبقى كما هو.
     *
     * @param  list<array{0: mixed, 1: list<mixed>}>  $slice
     * @return array{0: list<array{0: mixed, 1: list<mixed>}>, 1: list<array{key: ?string, why: string, field: ?string, given: ?string}>}
     */
    private static function shaped(Reads $reads, array $slice): array
    {
        $shape = Known::shape((string) $reads->shape);
        [$all, $aside] = [[], []];

        foreach ($slice as [$raw, $around]) {
            try {
                $made = is_array($raw) ? $shape->shape($reads->dataset, $raw) : [$raw];
            } catch (Refused $refused) {
                throw $refused;
            } catch (LaidAside $one) {
                $aside[] = ['key' => $one->key, 'why' => $one->why, 'field' => null, 'given' => null];

                continue;
            } catch (Throwable $broke) {
                // كلماتُه قد تحمل ما قاله الصفّ، فلا يمضي إلا أين كان، ومرّةً واحدةً لها كلِّها.
                $aside !== [] || report(new LogicException('The shape '.$reads->shape.' of '.$reads->dataset.' met a row it was not made for, at '.basename($broke->getFile()).':'.$broke->getLine()));
                $aside[] = ['key' => null, 'why' => 'not_a_row', 'field' => null, 'given' => get_debug_type($raw)];

                continue;
            }

            foreach ($made as $row) {
                $all[] = [$row, $around];
            }
        }

        return [$all, $aside];
    }

    /**
     * حين يُسأل بمفتاحه يعطي بعضُهم الشيءَ نفسَه وبعضُهم قائمةً فيها واحد.
     *
     * @return list<array{0: mixed, 1: list<mixed>}>
     */
    private static function rawsByKey(Asked $asked, Reply $reply): array
    {
        $at = is_array($reply->body) && str_ends_with($asked->of, '.one') ? Place::read((string) $asked->rows)->in($reply->body)[1] : null;

        return is_array($at) && ! array_is_list($at) ? [[$at, []]] : self::raws($asked, $reply);
    }

    /** @return list<array{0: mixed, 1: list<mixed>}> */
    public static function raws(Asked $asked, Reply $reply): array
    {
        if (is_string($reply->body)) {
            $rows = $asked->answer === 'csv' ? Table::rows($reply->body, $asked->table) : self::ofAFormat($asked, $reply->body);

            return array_map(static fn (array $row): array => [$row, []], $rows);
        }

        if ($reply->body === []) {
            return [];
        }

        $place = Place::read((string) $asked->rows);

        return $asked->isOneRow ? [[$place->in($reply->body)[1], []]] : $place->rowsIn($reply->body) ?? [];
    }

    /** @return list<array<string, mixed>> */
    private static function ofAFormat(Asked $asked, string $text): array
    {
        // كشفٌ يقع بلا ختمٍ لا يقع إلا حيث لا تترك عمليّةٌ قُتلت شيئاً طويلاً.
        return TemporaryFolder::during(static function (string $folder) use ($asked, $text): array {
            file_put_contents("{$folder}/answer", $text);

            return iterator_to_array(Known::format((string) $asked->format)->rows("{$folder}/answer"), false);
        });
    }

    public static function moment(CarbonImmutable $at, string $as, string $zone): string|int
    {
        return match ($as) {
            'iso' => $at->utc()->format('Y-m-d\TH:i:s\Z'),
            'unix' => $at->getTimestamp(),
            'ms' => $at->getTimestampMs(),
            'day' => $at->setTimezone($zone)->format('Y-m-d'),
            default => $at->setTimezone($zone)->format($as),
        };
    }
}
