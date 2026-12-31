<?php

namespace App\Support\Connect\Way;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * يكفّ عن سؤال من يفشل، ثم يترك سؤالاً واحداً يمرّ بعد حينٍ ليرى.
 *
 * - `closed` يُسأل كالمعتاد.
 * - `open` لا يُسأل `cooldown` ثانية، وتتضاعف كلّما فُتح من جديد.
 * - `half_open` يمرّ سؤالٌ واحد: نجاحُه يغلقه، وفشلُه يفتحه.
 *
 * يُحفظ في المخبّأ فتراه كلُّ العمليّات واحداً، بمفتاحٍ يسمّي حساباً واحداً لا مزوّدَه وحده.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/Breaker.php
 */
final class Breaker
{
    public const CLOSED = 'closed';

    public const OPEN = 'open';

    public const HALF_OPEN = 'half_open';

    public function __construct(
        private readonly Cache $cache,
        private readonly string $key,
        private readonly int $failureThreshold = 5,
        private readonly int $cooldownSeconds = 60,
        private readonly int $maxCooldownSeconds = 900,
    ) {}

    public function state(): string
    {
        $state = $this->cache->get($this->stateKey(), self::CLOSED);

        if ($state !== self::OPEN) {
            return $state;
        }

        $openedAt = $this->cache->get($this->openedAtKey());

        if ($openedAt === null) {
            return self::CLOSED;
        }

        $elapsed = CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse($openedAt), true);

        if ($elapsed >= $this->currentCooldown()) {
            $this->cache->put($this->stateKey(), self::HALF_OPEN, $this->maxCooldownSeconds);

            return self::HALF_OPEN;
        }

        return self::OPEN;
    }

    public function recordSuccess(): void
    {
        $this->cache->forget($this->failuresKey());
        $this->cache->forget($this->openedAtKey());
        $this->cache->forget($this->cooldownKey());
        $this->cache->put($this->stateKey(), self::CLOSED, $this->maxCooldownSeconds);
    }

    public function recordFailure(): void
    {
        $failures = $this->failures() + 1;
        $this->cache->put($this->failuresKey(), $failures, $this->maxCooldownSeconds);

        $wasHalfOpen = $this->cache->get($this->stateKey()) === self::HALF_OPEN;

        if ($failures >= $this->failureThreshold || $wasHalfOpen) {
            // تتضاعف الراحةُ من مرّةٍ إلى مرّة، بسقف.
            $previous = (int) $this->cache->get($this->cooldownKey(), 0);
            $cooldown = $previous === 0
                ? $this->cooldownSeconds
                : min($previous * 2, $this->maxCooldownSeconds);

            $this->cache->put($this->cooldownKey(), $cooldown, $this->maxCooldownSeconds);
            $this->cache->put($this->stateKey(), self::OPEN, $this->maxCooldownSeconds);
            $this->cache->put($this->openedAtKey(), CarbonImmutable::now()->toIso8601String(), $this->maxCooldownSeconds);
        }
    }

    public function failures(): int
    {
        return (int) $this->cache->get($this->failuresKey(), 0);
    }

    /** متى كفّ، أو null ما دام يُسأل. */
    public function openedAt(): ?CarbonImmutable
    {
        $openedAt = $this->state() === self::CLOSED ? null : $this->cache->get($this->openedAtKey());

        return $openedAt === null ? null : CarbonImmutable::parse($openedAt);
    }

    /** منذ متى يترك سؤالاً يمرّ، أو null حيث لا يُمسَك شيء. */
    public function retryAt(): ?CarbonImmutable
    {
        return $this->state() === self::OPEN ? $this->openedAt()?->addSeconds($this->currentCooldown()) : null;
    }

    /** كم بقي من راحته منذ فُتح. */
    public function secondsLeft(): int
    {
        $openedAt = $this->cache->get($this->openedAtKey());
        $since = $openedAt === null ? $this->currentCooldown() : (int) CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse($openedAt), true);

        return max(0, $this->currentCooldown() - $since);
    }

    private function currentCooldown(): int
    {
        return (int) $this->cache->get($this->cooldownKey(), $this->cooldownSeconds);
    }

    private function stateKey(): string
    {
        return "{$this->key}:state";
    }

    private function failuresKey(): string
    {
        return "{$this->key}:failures";
    }

    private function openedAtKey(): string
    {
        return "{$this->key}:opened_at";
    }

    private function cooldownKey(): string
    {
        return "{$this->key}:cooldown";
    }
}
