<?php

namespace App\Support\Fabric\Identity;

/** اثنان قالت قاعدةٌ إنهما قد يكونان واحداً، ولماذا، وما الذي يقول غيرَ ذلك */
final class Pair
{
    public const CERTAIN = 'certain';

    public const LIKELY = 'likely';

    public const WEAK = 'weak';

    /** من الأوثق إلى الأضعف */
    public const RANK = [self::CERTAIN => 0, self::LIKELY => 1, self::WEAK => 2];

    /**
     * @param  list<array<string, scalar|null>>  $evidence  `ours` ما يقوله `$a`، و`theirs` ما يقوله `$b`
     * @param  list<array<string, scalar|null>>  $against
     */
    public function __construct(
        public readonly Said $a,
        public readonly Said $b,
        public readonly string $way,
        public readonly string $rule,
        public string $sureness,
        public array $evidence,
        public array $against = [],
    ) {}

    public function doubt(string $why): void
    {
        $this->sureness = self::LIKELY;
        $this->against[] = ['code' => $why];
    }

    /** الجملُ كما يقولها من كان `$first`: ما عنده `ours` @return array{0: list<array<string, scalar|null>>, 1: list<array<string, scalar|null>>} */
    public function saidBy(Said $first): array
    {
        if ($first === $this->a) return [$this->evidence, $this->against];
        $turn = static fn (array $one): array => array_filter(['ours' => $one['theirs'] ?? null, 'theirs' => $one['ours'] ?? null], static fn (mixed $it): bool => $it !== null) + array_diff_key($one, ['ours' => 1, 'theirs' => 1]);

        return [array_map($turn, $this->evidence), array_map($turn, $this->against)];
    }
}
