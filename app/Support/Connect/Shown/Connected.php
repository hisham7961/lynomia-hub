<?php

namespace App\Support\Connect\Shown;

use App\Support\Connect\Said;
use Carbon\CarbonImmutable;

/**
 * نظامٌ واحدٌ يُقال به شيءٌ عن شركة، كما تقوله شاشتُه: كيف حالُه، وإلى أين بلغ، وما ينقصه، والخطوةُ التاليةُ الواحدة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Connecting/ConnectedSystem.php
 */
final readonly class Connected
{
    /** جداولُ يحضرها شخص. لا يسألها أحد، فلا تُوصف بخيرٍ ولا بغيره */
    public const BY_FILE = 'by_file';

    /** حسابٌ لهذه الشركة ومصادرُه كلُّها لغيرها: حالُها تُقال هناك */
    public const NOT_HERE = 'not_here';

    /** أنهاه شخص. وما قاله يبقى */
    public const ENDED = 'ended';

    /** بترتيب ما يلزم أن يُعرف أوّلاً */
    public const STATES = ['failing', 'halted', 'degraded', 'unknown', 'healthy', self::NOT_HERE, self::BY_FILE, self::ENDED];

    /**
     * @param  bool  $isOurs  الشركةُ تملك الحساب. وإلا فلها منه مصدرٌ أُسند إليها، ولا يُقال لها عن الحساب شيء
     * @param  array<string, string>  $sources  أسماءُ ما يُقرأ منه لهذه الشركة، بمعرّفها
     * @param  ?CarbonImmutable  $since  كلُّ ما يُقرأ موجودٌ من هذا اليوم، بساعة مصدره. وفارغٌ ومعه `$until` = من أوّل ما عنده
     * @param  ?CarbonImmutable  $until  إلى أين قُرئ كلُّ ما يُقرأ كاملاً. وفارغٌ = لم يكتمل بعد
     * @param  array<string, int>  $missing  ما ينقص، بالكلمة وعددها
     */
    public function __construct(
        public string $account,
        public string $company,
        public string $companyName,
        public bool $isOurs,
        public string $name,
        public string $provider,
        public string $area,
        public string $state,
        public ?string $why,
        public ?string $next,
        public array $sources = [],
        public ?CarbonImmutable $since = null,
        public ?CarbonImmutable $until = null,
        public array $missing = [],
        public ?CarbonImmutable $rightEndsAt = null,
        public ?CarbonImmutable $lastWholeAt = null,
        public string $providerKey = '',
    ) {}

    /** ما يُعاد وحدَه لا ينتظر أحداً */
    public function needsSomebody(): bool
    {
        return $this->next !== null && $this->next !== 'wait';
    }

    /** قُرئ كاملاً ولو مرّة: قبل ذلك لا يقول أحدٌ إنّه بخير */
    public function isWell(): bool
    {
        return $this->state === 'healthy' && $this->until !== null;
    }

    /** أين تُفعل الخطوةُ التالية، أو أين يُنظر في هذا. وفارغٌ حيث لا صفحةَ له عند هذه الشركة */
    public function place(): ?string
    {
        if ($this->state === self::BY_FILE) return null;
        $only = count($this->sources) === 1 ? (string) array_key_first($this->sources) : null;
        $at = match ($this->next) {
            'look_at_the_run' => 'runs', 'look_at_what_was_refused' => 'refused', 'choose_what_is_read', 'read_now', 'read_the_days' => 'streams',
            default => null,
        };

        return match (true) {
            $this->next === 'let_go_on' => route('connect.index').'#stops',
            ! $this->isOurs => $only === null ? null : route('connect.source', $only).($at === null ? '' : "#{$at}"),
            $at !== null && $only !== null => route('connect.source', $only)."#{$at}",
            $at !== null => route('connect.account', $this->account).'#sources',
            default => route('connect.account', $this->account).match ($this->next) {
                'renew_the_right', 'widen_the_right' => '#right', 'look_into_the_account' => '#sources', 'decide_storage' => '#storages', 'set_budget' => '#budget', default => '',
            },
        };
    }

    public function said(): string
    {
        return Said::of(in_array($this->state, [self::NOT_HERE, self::BY_FILE, self::ENDED], true) ? 'connected' : 'health', $this->state);
    }

    /** لونُ الحالة. والحالةُ مكتوبةٌ بجانبه دائماً */
    public function tone(): string
    {
        return Tone::ofHealth($this->state);
    }

    /** @return array<string, mixed> لمن يقرؤه من جوالٍ أو أداة */
    public function told(): array
    {
        $day = static fn (?CarbonImmutable $at): ?string => $at?->toIso8601String();

        return [
            'account_id' => $this->isOurs ? $this->account : null, 'company' => ['id' => $this->company, 'name' => $this->companyName],
            'name' => $this->name, 'provider' => ['code' => $this->providerKey, 'label' => $this->provider], 'area' => ['code' => $this->area, 'label' => Said::of('area', $this->area)],
            'state' => ['code' => $this->state, 'label' => $this->said()], 'why' => $this->why === null ? null : ['code' => $this->why, 'label' => Said::why($this->why)],
            'next' => $this->next === null ? null : ['code' => $this->next, 'label' => Said::of('next', $this->next)], 'needs_somebody' => $this->needsSomebody(),
            'sources' => array_map(static fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($this->sources), array_values($this->sources)),
            'complete_from' => $this->since?->toDateString(), 'complete_until' => $day($this->until), 'last_whole_at' => $day($this->lastWholeAt),
            'missing' => array_map(static fn (string $what, int $many): array => ['code' => $what, 'label' => Said::of('missing', $what), 'count' => $many], array_keys($this->missing), array_values($this->missing)),
            'right_ends_at' => $day($this->rightEndsAt),
        ];
    }
}
