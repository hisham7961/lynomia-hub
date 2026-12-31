<?php

namespace App\Support\Connect\Runs;

use App\Support\Connect\Said;
use App\Support\Fabric\Contracts\Covered;
use Carbon\CarbonImmutable;

/**
 * كيف حالُ حساب، ولماذا، وممَّ استُنتج، والخطوةُ التالية الواحدة. رموزٌ جملُها في `connect_words.php`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/AccountState.php
 */
final readonly class AccountState
{
    /** لم يُقرأ شيءٌ بعد، أو شيءٌ اختير ولم يُقرأ، فلا أحدَ يقول */
    public const UNKNOWN = 'unknown';

    public const HEALTHY = 'healthy';

    /** يقرأ، وشيءٌ ينقص أو يتأخّر أو وُضع جانباً */
    public const DEGRADED = 'degraded';

    public const FAILING = 'failing';

    /** لا أحدَ يأذن له أن يقرأ الآن، وليس ذلك علّة */
    public const HALTED = 'halted';

    public const STATES = [self::UNKNOWN, self::HEALTHY, self::DEGRADED, self::FAILING, self::HALTED];

    /** خطواتٌ لا يأخذها إلا من يملك الحساب */
    public const OF_THE_ACCOUNT = ['renew_the_right', 'widen_the_right', 'resume', 'finish_connecting', 'look_into_the_account', 'decide_storage', 'set_budget'];

    /**
     * @param  array{asked_at: ?\DateTimeInterface, answered_at: ?\DateTimeInterface, whole_at: ?CarbonImmutable, failing_since: ?\DateTimeInterface, resting_until: ?\DateTimeInterface, streams: int, well: int, late: int, broken: int, never: int, with_holes: int, halted: int, is_elsewhere: bool, kept_aside: int, asked_today: ?int, a_day: ?int, right_ends_at: ?CarbonImmutable}  $evidence
     * @param  list<Covered>  $covered  إلى أين بلغ كلُّ نوعٍ يُقرأ
     * @param  bool  $isOfTheAccount  لا يُصلح ما يقف في الطريق إلا من يملك الحساب، لا شركةٌ أُسند إليها مصدرٌ منه
     */
    public function __construct(public string $state, public ?string $why, public ?string $next, public array $evidence, public array $covered = [], public bool $isOfTheAccount = false) {}

    /** @return array{state: string, why: string, next: string} بالعربية، وفارغٌ حيث لا شيءَ يُقال */
    public function said(): array
    {
        return ['state' => Said::of('health', $this->state), 'why' => Said::why($this->why), 'next' => Said::of('next', $this->next)];
    }
}
