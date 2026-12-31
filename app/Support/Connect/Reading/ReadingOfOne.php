<?php

namespace App\Support\Connect\Reading;

use App\Models\Connect\ConnectAccount;
use App\Support\Connect\Contracts\AsksAProvider;
use App\Support\Connect\Contracts\Call;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Reply;
use App\Support\Connect\Manifest\Asked;
use App\Support\Connect\Manifest\Place;
use App\Support\Connect\Manifest\Reads;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Arr;

/**
 * قراءةٌ واحدةٌ لنوعٍ واحدٍ من مصدرٍ واحد: ما هو واحدٌ في كلِّ أسئلتها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/ReadingOfOne.php
 */
final class ReadingOfOne
{
    private int $asked = 0;

    public function __construct(private readonly AsksAProvider $gate, private readonly ConnectAccount $account, private readonly Asking $asking, private readonly Reads $reads, private readonly string $source, private readonly ?string $currency, public readonly CarbonImmutable $readAt) {}

    /**
     * @param  array<string, scalar|list<string>|null>  $words
     * @param  array<string, scalar>|null  $turned
     * @param  array<string, scalar|null>  $more
     * @return array{0: Call, 1: Reply}
     */
    public function ask(Asked $asked, array $words, ?array $turned = null, array $more = []): array
    {
        $call = $this->asking->call($asked, ['source' => $this->source, 'currency' => $this->currency, ...$words], $turned, $more);

        $this->asked++;

        return [$call, $this->gate->ask($this->account, $call)];
    }

    /** @var array<string, array<string, list<mixed>>>|null ما يقف بجانب صفوف هذه المدّة، بالسؤال وبما يجمعهما */
    private ?array $beside = null;

    /** مدّةٌ أخرى يقف بجانبها غيرُ هذا. */
    public function anotherSpan(): void
    {
        $this->beside = null;
    }

    /**
     * ما يقوله سؤالٌ آخرُ عن الصفوف نفسِها، يوضع في كلٍّ عند `@name`: قائمة، وفارغةٌ حيث لم يُقل شيء. ويُسأل كلُّ سؤالٍ
     * مرّةً للمدّة وإلى آخره.
     *
     * @param  list<array{0: mixed, 1: list<mixed>}>  $slice
     * @param  array<string, scalar|null>  $words  كلماتُ المدّة
     * @return list<array{0: mixed, 1: list<mixed>}>
     */
    public function beside(array $slice, mixed $whole, array $words): array
    {
        if ($this->beside === null) {
            $this->beside = [];

            foreach ($this->reads->beside as $name => $one) {
                $this->beside[$name] = [];

                foreach ($this->toTheEnd($one, $words) as $told) {
                    $this->beside[$name][self::common(array_values($one['on']), $told, [], null) ?? throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape')][] = $told;
                }
            }
        }

        foreach ($slice as $nth => [$raw, $around]) {
            foreach (is_array($raw) ? $this->reads->beside : [] as $name => $one) {
                $slice[$nth][0]['@'.$name] = $this->beside[$name][self::common(array_keys($one['on']), $raw, $around, $whole) ?? ''] ?? [];
            }
        }

        return $slice;
    }

    /**
     * @param  list<string>  $places
     * @param  list<mixed>  $around
     */
    private static function common(array $places, mixed $row, array $around, mixed $whole): ?string
    {
        $values = array_map(static fn (string $place): mixed => Place::read($place)->in($row, $around, $whole)[1], $places);

        return Arr::every($values, static fn (mixed $one): bool => is_scalar($one)) ? (string) json_encode(array_map(strval(...), $values)) : null;
    }

    /** ما يريد صنفٌ يصنع تقريراً أن يسأله. والبوّابةُ تقيسه بالبيان كغيره. */
    public function say(Call $call): Reply
    {
        return $this->gate->ask($this->account, $call);
    }

    /** @return array<string, string> */
    public function settings(): array
    {
        return $this->asking->settings() + ['source' => $this->source];
    }

    /**
     * الأسئلةُ التابعةُ لكلِّ صفّ، حيث يقول الصفُّ إنّ هناك مزيداً. وما يعود يقف في الصفّ عند `@name`. تعود الصفوفُ على
     * أجزاءٍ ليُحفظ ما أُنجز قبل أن تُسأل الأسئلةُ التالية. وما فيه أكثرُ ممّا يُقرأ يُنحّى، ويُقرأ ما بعده.
     *
     * @param  list<array{0: mixed, 1: list<mixed>}>  $slice
     * @return Generator<int, array{0: list<array{0: mixed, 1: list<mixed>}>, 1: list<array{key: ?string, why: string, field: ?string, given: ?string}>, 2: ?string}> والأخيرُ رقمُ الصفّ الذي ينتهي به الجزء، وnull حيث لا شيءَ بعده
     */
    public function further(Rows $rows, array $slice, mixed $whole): Generator
    {
        [$ready, $aside, $from, $last] = [[], [], $this->asked, array_key_last($slice)];

        foreach ($slice as $nth => [$raw, $around]) {
            // بلا رقمٍ له يُنحّى الصفُّ لاحقاً.
            $key = $rows->keyOrNone($raw, $around, $whole, $nth);

            try {
                $ready[] = [is_array($raw) && $key !== null ? $this->answered($raw, $around, $whole, $key) : $raw, $around];
            } catch (Refused $refused) {
                $refused->detail === 'too_many_questions' || throw $refused;
                $aside[] = ['key' => $key, 'why' => 'too_long', 'field' => null, 'given' => null];
            }

            if ($nth !== $last && $key !== null && $this->asked - $from >= Reader::THEN_A_PART) {
                yield [$ready, $aside, $key];
                [$ready, $aside, $from] = [[], [], $this->asked];
            }
        }

        yield [$ready, $aside, null];
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @param  list<mixed>  $around
     * @return array<array-key, mixed>
     */
    private function answered(array $raw, array $around, mixed $whole, string $key): array
    {
        $told = $raw;

        foreach ($this->reads->then as $name => $then) {
            if ($then['only_if'] === null || ! in_array(Place::read($then['only_if'])->in($raw, $around, $whole)[1], [null, false, 0, '0', '', []], true)) {
                $told['@'.$name] = $this->toTheEnd($then, ['key' => $key]);
            }
        }

        return $told;
    }

    /**
     * ما يأتي به سؤالٌ تابع، بصفحاته كلِّها حيث يقول البيانُ إنّ له صفحات. فجزءٌ منها يُحسب كلَّها: بنودُ دفعةٍ لها أكثرُ من
     * صفحةٍ لا تبلغ مبلغَها.
     *
     * @param  array{ask: Asked, only_if: ?string, pages: ?array<string, mixed>, size: ?int}  $then
     * @param  array<string, scalar|null>  $words  ما يُسأل به: مفتاحُ الصفّ، أو المدّة
     */
    private function toTheEnd(array $then, array $words): mixed
    {
        $size = $then['size'] ?? $this->reads->size;
        $place = Place::read((string) $then['ask']->rows);

        if ($then['pages'] === null) {
            [, $reply] = $this->ask($then['ask'], [...$words, 'size' => $size]);

            return is_array($reply->body) && $reply->body !== [] ? $place->in($reply->body)[1] : [];
        }

        $pages = new Pages($then['pages'], $size);
        [$at, $all, $before] = [$pages->begins(), [], []];

        for ($number = 1; $number <= Reader::MOST_THEN_PAGES; $number++) {
            $put = $pages->put($at);
            [$call, $reply] = $this->ask($then['ask'], [...$words, ...$put['words'], 'size' => $size], $put['turned'], $put['more']);
            $rows = is_array($reply->body) && $reply->body !== [] ? array_column($place->rowsIn($reply->body) ?? throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape'), 0) : [];

            if ($rows !== [] && $rows === $before) {
                throw new Refused(Refused::NOT_AN_ANSWER, 'page_repeats');
            }

            $all = [...$all, ...$rows];
            $at = $pages->next($call, $reply, $at, count($rows), count($all));

            if ($at === null) {
                // أقلُّ ممّا قيل: نصفُ البنود يبدو رسماً أصغر.
                return count($all) < ($pages->toldRows($reply) ?? 0) ? throw new Refused(Refused::NOT_AN_ANSWER, 'total_does_not_fit') : $all;
            }

            $before = $rows;
        }

        throw new Refused(Refused::NOT_AN_ANSWER, 'too_many_questions');
    }
}
