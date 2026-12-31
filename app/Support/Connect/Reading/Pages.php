<?php

namespace App\Support\Connect\Reading;

use App\Support\Connect\Contracts\Call;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\Reply;
use App\Support\Connect\Manifest\Place;

/**
 * يقلّب الصفحاتِ كما يسمّي البيان. وأين تبدأ التاليةُ قيمةٌ صغيرةٌ تُحفظ ويُكمل بها. وصفحةٌ تأتي مرّتين، ومؤشّرٌ لا
 * يتحرّك، ونهايةٌ لا توافق ما قيل، ليست نهاية.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/Pages.php
 */
final readonly class Pages
{
    /** أكبرُ ما يسعه عمودُ العدد. ولا تبلغه قراءة، فما فوقه لا يوافق ما جاء كما لا يوافقه هذا. */
    private const MOST = 4_294_967_295;

    /** @param  array<string, mixed>  $told */
    public function __construct(private array $told, private int $size) {}

    /** أين تبدأ الصفحةُ الأولى. */
    public function begins(): ?int
    {
        return match ($this->told['kind']) {
            'number' => (int) ($this->told['from'] ?? 1),
            'offset' => 0,
            default => null,
        };
    }

    /**
     * ما يضعه المكانُ الذي تقف عنده في السؤال.
     *
     * @param  scalar|array<string, scalar>|null  $at
     * @return array{words: array<string, scalar|null>, turned: array<string, scalar>|null, more: array<string, scalar|null>}
     */
    public function put(mixed $at): array
    {
        $param = $this->told['param'] ?? null;
        $more = is_string($param) && ! is_array($at) ? [$param => $at] : [];

        if (is_string($this->told['size'] ?? null)) {
            $more[$this->told['size']] = $this->size;
        }

        return match ($this->told['kind']) {
            'number' => ['words' => ['page' => $at], 'turned' => null, 'more' => $more],
            'offset' => ['words' => ['offset' => $at], 'turned' => null, 'more' => $more],
            'cursor' => ['words' => ['cursor' => $at], 'turned' => null, 'more' => $more],
            'link', 'address' => ['words' => [], 'turned' => is_array($at) ? $at : null, 'more' => []],
            default => ['words' => [], 'turned' => null, 'more' => []],
        };
    }

    /**
     * أين تبدأ الصفحةُ التالية، أو null حيث كانت هذه الأخيرة.
     *
     * @param  scalar|array<string, scalar>|null  $at
     * @param  int  $rows  كم كان في هذه الصفحة
     * @param  int  $soFar  كم جاء مع هذه
     * @return int|string|array<string, scalar>|null
     */
    public function next(Call $asked, Reply $reply, mixed $at, int $rows, int $soFar): mixed
    {
        // سُمّي ولم يُقل: لا يُعرف حجمُ الكلّ، وجزءٌ منه يُحسب كلَّه.
        if (isset($this->told['of']) && $reply->body !== [] && $this->toldNumber($reply) === null) {
            throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
        }

        $next = match ($this->told['kind']) {
            'number' => $this->goesOn($reply, $rows, $soFar, (int) $at - (int) ($this->told['from'] ?? 1) + 1) ? (int) $at + 1 : null,
            'offset' => $this->goesOn($reply, $rows, $soFar, intdiv((int) $at, max(1, $this->size)) + 1) ? (int) $at + $rows : null,
            'cursor' => $this->cursor($reply),
            'link' => $this->address($asked, self::linked((string) ($reply->headers['link'] ?? ''))),
            'address' => $this->address($asked, $this->told($reply, 'next')),
            default => null,
        };

        if ($next !== null && $next === $at) {
            throw new Refused(Refused::NOT_AN_ANSWER, 'cursor_stands_still');
        }

        return $next;
    }

    /** كم صفّاً يقول المزوّدُ إنّه يوجد، حيث يقول. */
    public function toldRows(Reply $reply): ?int
    {
        $of = $this->toldNumber($reply);

        return $of !== null && ($this->told['of_is'] ?? 'rows') === 'rows' ? $of : null;
    }

    /** للصفحات أو للصفوف، أيَّهما قيل. و«-1» يقولها من لا يعرف كم عنده: لم يقل عدداً. */
    public function toldNumber(Reply $reply): ?int
    {
        $of = isset($this->told['of']) ? $this->told($reply, 'of') : null;

        return (is_int($of) && $of >= 0) || (is_string($of) && ctype_digit($of)) ? min((int) $of, self::MOST) : null;
    }

    private function goesOn(Reply $reply, int $rows, int $soFar, int $pages): bool
    {
        $of = $this->toldNumber($reply);
        $isOfPages = ($this->told['of_is'] ?? 'rows') === 'pages';

        // صفحةٌ فارغةٌ نهايةُ قائمةٍ لا تقول طولَها. وما له صفحاتٌ أخرى لم ينتهِ.
        if ($rows === 0 && $isOfPages && $of !== null && $pages < $of) {
            throw new Refused(Refused::NOT_AN_ANSWER, 'total_does_not_fit');
        }

        return match (true) {
            $rows === 0 => false,
            $of === null => $rows >= $this->size,
            $isOfPages => $pages < $of,
            default => $soFar < $of,
        };
    }

    private function cursor(Reply $reply): string|int|null
    {
        $next = $this->told($reply, 'next');
        $next = $next === '' ? null : $next;

        if (isset($this->told['more']) && $reply->body !== []) {
            $isMore = match ($this->told($reply, 'more')) {
                true, 1, '1', 'true' => true, false, 0, '0', 'false' => false, default => null
            };

            // هل يوجد المزيدُ يُقال، وحيث يوجد يُقال من أين.
            if ($isMore === null || ($isMore && $next === null)) {
                throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
            }

            if (! $isMore) {
                return null;
            }
        }

        return $next === null || is_string($next) || is_int($next) ? $next : throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
    }

    /**
     * الشيءُ الوحيدُ الذي يؤخذ من جوابٍ ليُسأل به: كلماتُ استعلام الصفحة التالية، وحيث العنوانُ هو الذي سُئل وحده.
     *
     * @return array<string, string>|null
     */
    private function address(Call $asked, mixed $next): ?array
    {
        if ($next === null || $next === '') {
            return null;
        }

        $parts = is_string($next) ? parse_url($next) : false;

        // بعضُهم يعطي المسارَ وحده أو بأحرفٍ أخرى. يُقارن ولا يؤخذ: نحن نسأل عند عنواننا.
        if (! is_array($parts) || (isset($parts['host']) && (strtolower($parts['host']) !== $asked->host || ($parts['scheme'] ?? '') !== 'https'))
            || isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) || ! $this->isTheSamePlace(rawurldecode($parts['path'] ?? ''), rawurldecode($asked->path)) || ! isset($parts['query'])) {
            throw new Refused(Refused::NOT_AN_ANSWER, 'next_elsewhere');
        }

        $words = [];

        foreach (explode('&', $parts['query']) as $pair) {
            [$name, $value] = array_map(urldecode(...), [...explode('=', $pair, 2), '']);

            if ($name !== '') {
                $words[$name] = $value;
            }
        }

        return $words;
    }

    /** بعضُهم يُسأل باسم الشيء ويعيد رقمَه في العنوان التالي (`also_at`). ما بعد ذلك الاسم هو نفسُه حرفاً، ونسأل نحن بالاسم */
    private function isTheSamePlace(string $told, string $asked): bool
    {
        if (strcasecmp($told, $asked) === 0) return true;
        if (! isset($this->told['also_at'])) return false;
        [$rest, $its] = [preg_replace($this->told['also_at']['told'], '', $told, 1, $many), preg_replace($this->told['also_at']['asked'], '', $asked, 1, $times)];

        return $many === 1 && $times === 1 && $rest !== '' && $rest === $its;
    }

    private static function linked(string $header): ?string
    {
        foreach (preg_split('/,\s*(?=<)/', $header) ?: [] as $one) {
            if (preg_match('/^\s*<([^>]*)>\s*;.*\brel\s*=\s*"?(?:[^";]*\s)?next(?:\s[^"]*)?"?/i', $one, $met) === 1) {
                // مزوّدٌ يسمّي صفحةً تاليةً دائماً ويقول بجانبها هل يقف هناك شيء.
                return preg_match('/;\s*results\s*=\s*"?false\b/i', $one) === 1 ? null : $met[1];
            }
        }

        return null;
    }

    private function told(Reply $reply, string $what): mixed
    {
        return is_array($reply->body) ? Place::read($this->told[$what])->in($reply->body, [], $reply->body)[1] : null;
    }
}
