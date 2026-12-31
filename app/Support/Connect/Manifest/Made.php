<?php

namespace App\Support\Connect\Manifest;

use Illuminate\Support\Arr;

/**
 * سؤالٌ يُصنع جوابُه أوّلاً: يُطلب، ويُتابَع، ثم يُجلب من حيث يقع. وقد يكون ذلك مخزناً لغير المزوّد، فما يجوز أن يكون
 * اسمُه يقف هنا لا في الجواب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Manifest/Made.php
 */
final readonly class Made
{
    /** كلمةُ المؤشّر التي يقف تحتها رقمُ تقريرٍ طُلب. */
    public const PLACE = 'made';

    /** أكثرُ ما يحمله تقريرٌ مضغوط، وأكثرُ ما يكونه هو. */
    public const MOST_BYTES = 134_217_728;

    public const MOST_PACKED = 33_554_432;

    /** الجدولُ يُضغط جيّداً، ولا يكاد يُضغط أكثرَ من هذا. */
    public const MOST_TIMES = 200;

    /** ما ليس أطولَ من هذا لا يُقاس بحجمه المضغوط. */
    public const SMALL = 1_048_576;

    public const LONGEST_MINUTES = 1_440;

    /**
     * @param  list<string>  $ready
     * @param  list<string>  $works
     * @param  list<string>  $failed
     * @param  array<string, string>  $storage  أسماءٌ كاملة، مع الصفحة التي تقول ذلك
     * @param  array<string, string>  $family  ما يجوز أن ينتهي به اسم. لا يفتح شيئاً: يقول شخصٌ «نعم» لاسمٍ كاملٍ واحد
     * @param  list<string>  $columns  لا بدّ منها، وإلا فهو تقريرٌ آخر
     * @param  list<string>  $below  بماذا يبدأ ما يقف تحت اليوم الأخير مكانَ اليوم: مجاميعُه أو سطرٌ من المزوّد
     */
    private function __construct(
        public Asked $asks,
        public string $number,
        public Asked $waits,
        public string $state,
        public array $ready,
        public array $works,
        public array $failed,
        public int $againAfter,
        public int $mostMinutes,
        public string $address,
        public ?string $aloneIn,
        public bool $mayBeNone,
        public array $storage,
        public array $family,
        public ?string $packed,
        public string $as,
        public array $columns,
        public ?string $day,
        public array $below,
        public int $mostPacked,
        public int $mostBytes,
        public int $mostTimes,
    ) {}

    /** @param  array<string, mixed>  $told */
    public static function read(string $dataset, array $told): self
    {
        ['asks' => $asks, 'waits' => $waits, 'lies_at' => $lies] = $told;
        $words = static fn (mixed $given): array => array_values(array_map(strval(...), (array) $given));

        return new self(
            Asked::read("{$dataset}.asks", (array) $asks['ask'], ['must' => [$asks['number']]]),
            (string) $asks['number'],
            Asked::read("{$dataset}.waits", (array) $waits['ask'], ['must' => [$waits['state']]]),
            (string) $waits['state'],
            $words($waits['ready']), $words($waits['works']), $words($waits['failed']),
            (int) $waits['again_after'], (int) $waits['most_minutes'],
            (string) $lies['address'],
            isset($lies['alone_in']) ? (string) $lies['alone_in'] : null,
            (bool) ($lies['may_be_none'] ?? false),
            array_map(strval(...), (array) ($lies['storage'] ?? [])), array_map(strval(...), (array) ($lies['family'] ?? [])),
            isset($lies['packed']) ? (string) $lies['packed'] : null,
            (string) $lies['as'],
            $words($lies['columns']),
            isset($lies['day']) ? (string) $lies['day'] : null,
            $words($lies['below'] ?? []),
            (int) ($lies['most_packed'] ?? self::MOST_PACKED), (int) ($lies['most_bytes'] ?? self::MOST_BYTES), (int) ($lies['most_times'] ?? self::MOST_TIMES),
        );
    }

    public function isNamed(string $host): bool
    {
        return isset($this->storage[$host]);
    }

    public function isOfAFamily(string $host): bool
    {
        return Arr::some(array_keys($this->family), static fn (int|string $one): bool => str_ends_with($host, '.'.$one));
    }
}
