<?php

namespace App\Support\Fabric\Identity;

/**
 * من مع من، بما قالته القواعدُ وما يقوم. اثنان من أصلٍ واحدٍ لا يصيران واحداً بقاعدة، ولا من قال أحدٌ إنهما اثنان، ولو
 * جمعهما ثالث.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Sets.php
 */
final class Sets
{
    public const JOINED = 'joined';

    public const SAME = 'same';

    public const TWO_OF_ONE = 'two_of_one';

    public const KEPT_APART = 'kept_apart';

    /** @var array<string, string> كلُّ عقدةٍ وما فوقها */
    private array $above = [];

    /** @var array<string, array{refs: array<string, true>, origins: array<string, true>, keys: list<string>, things: list<int>}> */
    private array $held = [];

    /** @var array<string, array<string, true>> */
    private array $apart = [];

    /** مفتاحٌ يُنظر فيه الآن، وعلى أيِّ شيءٍ يقوم إن كان */
    public function key(Said $one): void
    {
        $node = $one->thing === null ? "k{$one->ref}" : "e{$one->thing}";
        $this->above["k{$one->ref}"] = $node;
        $this->hold($node, $one->thing, $one->ref, $one->origin);
        $this->held[$node]['keys'][] = $one->ref;
    }

    /** وما يقوم على الشيء من قبل، نُظر فيه الآن أو لم يُنظر */
    public function standing(int $thing, string $ref, string $origin): void
    {
        $this->hold("e{$thing}", $thing, $ref, $origin);
    }

    /** @param  list<string>  $others */
    public function keepApart(string $ref, array $others): void
    {
        foreach ($others as $other) $this->apart[$ref][$other] = $this->apart[$other][$ref] = true;
    }

    public function join(string $one, string $other): string
    {
        [$one, $other] = [$this->top("k{$one}"), $this->top("k{$other}")];
        if ($one === $other) return self::SAME;
        [$ours, $theirs] = [$this->held[$one], $this->held[$other]];
        if (array_intersect_key($ours['origins'], $theirs['origins']) !== []) return self::TWO_OF_ONE;
        foreach ($ours['refs'] as $ref => $_) if (isset($this->apart[$ref]) && array_intersect_key($this->apart[$ref], $theirs['refs']) !== []) return self::KEPT_APART;

        $this->above[$other] = $one;
        $this->held[$one] = ['refs' => $ours['refs'] + $theirs['refs'], 'origins' => $ours['origins'] + $theirs['origins'], 'keys' => [...$ours['keys'], ...$theirs['keys']], 'things' => [...$ours['things'], ...$theirs['things']]];
        unset($this->held[$other]);

        return self::JOINED;
    }

    /** @return list<array{keys: list<string>, things: list<int>}> لكلِّ مجموعةٍ مفاتيحُها وما فيها من أشياء، الأقدمُ أوّلاً */
    public function all(): array
    {
        return array_values(array_map(static function (array $one): array {
            sort($one['things']);

            return ['keys' => $one['keys'], 'things' => $one['things']];
        }, $this->held));
    }

    private function hold(string $node, ?int $thing, string $ref, string $origin): void
    {
        $this->above[$node] ??= $node;
        $this->held[$node] ??= ['refs' => [], 'origins' => [], 'keys' => [], 'things' => $thing === null ? [] : [$thing]];
        $this->held[$node]['refs'][$ref] = true;
        $this->held[$node]['origins'][$origin] = true;
    }

    private function top(string $node): string
    {
        while ($this->above[$node] !== $node) $node = $this->above[$node] = $this->above[$this->above[$node]];

        return $node;
    }
}
