<?php

namespace App\Support\Connect\Files\Written;

use Carbon\CarbonImmutable;
use Closure;

/**
 * بأيِّ طرقِ الكتابة يُقرأ عمودٌ كامل، يُسمع خليّةً بعد خليّة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Written/WaysOf.php
 */
final class WaysOf
{
    /** ثلاثُ سنين: لا يُحضر أحدٌ كشفاً أقدمَ منها إلا نادراً */
    private const LONG_AGO = 3 * 366 * 86_400;

    /** @var array<string, int> الطريقة => كم خليّةً لا تصحّ بها */
    private array $wrong;

    private int $heard = 0;

    /** @var array<string, string> طريقتان قالتا شيئين عن خليّةٍ واحدة => أوّلُ خليّةٍ كذلك */
    private array $differ = [];

    /** @var array<string, string> الطريقة => أوّلُ خليّةٍ لا تصحّ بها وتصحّ بغيرها */
    private array $unfit = [];

    /** @var array<string, array{string, string}> الطريقة => أصغرُ ما قرأته وأكبرُه، للأيّام */
    private array $span = [];

    /**
     * @param  list<string>  $ways
     * @param  Closure(string, string): ?string  $read
     * @param  array<string, string>  $rare  طريقةٌ نادرةٌ => المألوفةُ التي تقرأ الخلايا نفسَها. لا يُسأل عنها إلا حيث تبدو المألوفةُ بعيدة
     */
    public function __construct(private readonly array $ways, private readonly Closure $read, private readonly array $rare = [])
    {
        $this->wrong = array_fill_keys($ways, 0);
    }

    public function hear(string $said): void
    {
        if (trim($said) === '') return;

        $this->heard++;
        $reads = [];
        foreach ($this->ways as $way) {
            $read = ($this->read)($said, $way);
            if ($read === null) $this->wrong[$way]++;
            else $reads[$way] = $read;
        }
        foreach ($reads === [] ? [] : $this->ways as $way) {
            if (! isset($reads[$way])) $this->unfit[$way] ??= mb_substr(trim($said), 0, 40);
            else $this->span[$way] = [min($reads[$way], $this->span[$way][0] ?? $reads[$way]), max($reads[$way], $this->span[$way][1] ?? $reads[$way])];
        }
        foreach ($reads as $one => $as) foreach ($reads as $other => $asOther) {
            if ($one !== $other && $as !== $asOther) $this->differ["{$one}/{$other}"] ??= mb_substr(trim($said), 0, 40);
        }
    }

    /**
     * خليّةٌ لا تصحّ بطريقةٍ خطأٌ وحدَها، ولا تقول شيئاً عن غيرها. فالطرقُ التي تصحّ بأكثرها هي التي تصحّ.
     *
     * @return array{fits: list<string>, asks: bool}
     */
    public function told(): array
    {
        $least = min($this->wrong ?: [0]);
        if ($this->heard === 0 || $least === $this->heard) return ['fits' => [], 'asks' => false];

        $fits = array_values(array_filter($this->ways, fn (string $way): bool => $this->wrong[$way] === $least && ! $this->isIdle($way, $least)));
        $asks = false;
        foreach ($fits as $one) foreach ($fits as $other) $asks = $asks || isset($this->differ["{$one}/{$other}"]);

        return ['fits' => $asks ? $fits : [$fits[0]], 'asks' => $asks];
    }

    /**
     * كيف يقع ما سُمع على الطريقة التي يُقرأ بها: `one` حيث لا تصحّ مثلَها أخرى تقول غيرَها، و`either` حيث تصحّ، و`other`
     * حيث تصحّ أخرى أكثرَ منها.
     *
     * @return array{state: string, example: ?string, is_odd: bool} `is_odd` حيث تتقارب الأيّامُ بالقراءة الأخرى، أو تقع بهذه بعد اليوم
     */
    public function against(?string $way): array
    {
        $isOne = ['state' => 'one', 'example' => null, 'is_odd' => false];
        $least = min($this->wrong ?: [0]);
        if ($way === null || $this->heard === 0 || $least === $this->heard) return $isOne;
        if (($this->wrong[$way] ?? 0) > $least) return ['state' => 'other', 'example' => $this->unfit[$way] ?? null, 'is_odd' => true];

        $either = null;
        foreach ($this->ways as $other) {
            if ($this->wrong[$other] !== $least || ! isset($this->differ["{$way}/{$other}"]) || $this->isIdle($other, $least)) continue;
            $isOdd = isset($this->rare[$other]) || $this->isOdd($way, $other);
            // قد تصحّ معها طريقتان، وأيُّهما بدت أقربَ كفت
            if ($either === null || ($isOdd && ! $either['is_odd'])) $either = ['state' => 'either', 'example' => $this->differ["{$way}/{$other}"], 'is_odd' => $isOdd];
        }

        return $either ?? $isOne;
    }

    /** نادرةٌ والمألوفةُ تقرأ ما تقرؤه ولا شيءَ فيها بعيد */
    private function isIdle(string $way, int $least): bool
    {
        $usual = $this->rare[$way] ?? null;
        if ($usual === null || $this->wrong[$usual] !== $least || $this->isOdd($usual, $way)) return false;
        [$is, $could] = [strtotime($this->span[$usual][1] ?? ''), strtotime($this->span[$way][1] ?? '')];

        return $is === false || $could === false || $is > ($long = CarbonImmutable::now()->getTimestamp() - self::LONG_AGO) || $could <= $long;
    }

    private function isOdd(string $way, string $other): bool
    {
        [$is, $could, $now] = [array_map(strtotime(...), $this->span[$way] ?? ['']), array_map(strtotime(...), $this->span[$other] ?? ['']), CarbonImmutable::now()->getTimestamp()];
        if (in_array(false, [...$is, ...$could], true)) return false;

        return ($is[1] > $now + 86400 && $could[1] <= $now + 86400) || 3 * ($could[1] - $could[0] + 10 * 86400) < $is[1] - $is[0];
    }
}
