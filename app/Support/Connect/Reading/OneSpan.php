<?php

namespace App\Support\Connect\Reading;

use App\Support\Connect\Contracts\Wanted;
use App\Support\Fabric\Contracts\Span;
use Carbon\CarbonImmutable;

/**
 * جزءُ الزمن الذي يخصّه سؤالٌ واحد، وإلى أين وصلت صفحاتُه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/OneSpan.php
 */
final readonly class OneSpan
{
    /**
     * @param  CarbonImmutable  $until  حيث تنتهي القراءةُ كلُّها، وقد يكون بعد أجزاءٍ عدّة
     * @param  array<string, scalar>  $words  `since` و`until` و`day` كما يريدها هذا المزوّد
     * @param  ?string  $before  بصمةُ الصفحة السابقة
     * @param  ?int  $of  كم قالت أولى صفحاته إنّه يوجد
     * @param  ?string  $after  الصفُّ الذي أُنجز إليه من الصفحة
     */
    public function __construct(
        public ?CarbonImmutable $from,
        public ?CarbonImmutable $to,
        public ?CarbonImmutable $until,
        public array $words,
        public mixed $at = null,
        public int $pages = 0,
        public int $rows = 0,
        public ?string $before = null,
        public ?int $of = null,
        public ?string $after = null,
    ) {}

    public function withNext(mixed $at, int $pages, int $rows, ?string $before, ?int $of = null): self
    {
        return new self($this->from, $this->to, $this->until, $this->words, $at, $pages, $rows, $before, $of);
    }

    /** داخل الصفحة التي تبدأ عند `$at`: كلُّ شيءٍ حتى الصفّ بهذا الرقم أُنجز. */
    public function within(mixed $at, int $pages, int $rows, ?string $before, ?int $of, string $after): self
    {
        return new self($this->from, $this->to, $this->until, $this->words, $at, $pages, $rows, $before, $of, $after);
    }

    /** @return array<string, mixed> صغيرٌ يُحفظ مع التشغيل، وفيه كلُّ ما يلزم للإكمال */
    public function cursor(): array
    {
        return array_filter([
            'from' => $this->from?->utc()->toIso8601ZuluString(), 'until' => $this->until?->utc()->toIso8601ZuluString(),
            'at' => $this->at, 'pages' => $this->pages, 'rows' => $this->rows, 'before' => $this->before, 'of' => $this->of, 'after' => $this->after,
        ], static fn (mixed $one): bool => $one !== null);
    }

    public function wanted(): Wanted
    {
        return new Wanted('incremental', $this->from, $this->from !== null && $this->to !== null ? new Span($this->from, $this->to) : null);
    }
}
