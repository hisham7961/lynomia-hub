<?php

namespace App\Support\Connect\Files\Bank;

use Brick\Math\BigDecimal;
use LogicException;

/**
 * كشفُ حسابٍ واحدٍ داخل ملفّ، يُقاس على نفسه: بماذا بدأ، وما تحرّك، وبماذا انتهى.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Bank/Section.php
 */
final class Section
{
    /** لا بقيّةَ للكشف نفسِه بعد هذا */
    public bool $isWhole;

    /** يذكر كلَّ ما في أيّامه، لا ما هو عنه وحدَه */
    private readonly bool $speaksForItsDays;

    /** الأيّامُ التي يقول إنّه لها، أيّاً كان ما فيها */
    private readonly ?string $toldFrom;

    private readonly ?string $toldTo;

    /** تحرّك شيءٌ في يوم الرصيد الذي بدأ به */
    private bool $movedOnItsFirst = false;

    /** @var array{amount: string, on: string}|null */
    public ?array $opening = null;

    /** @var array{amount: string, on: string}|null */
    public ?array $closing = null;

    public int $booked = 0;

    public int $pending = 0;

    public int $reversals = 0;

    public int $refused = 0;

    /** دفعاتٌ لا تبلغ مفرداتُها مبلغَها */
    public int $partsOff = 0;

    private BigDecimal $moved;

    private bool $isOneCurrency = true;

    public function __construct(
        public readonly ?string $digest,
        public readonly ?string $hint,
        public ?string $currency,
        public readonly ?string $statement,
        public readonly ?string $madeAt,
        bool $isWhole,
        public ?string $from,
        public ?string $to,
        bool $isANotice = false,
    ) {
        [$this->toldFrom, $this->toldTo, $this->isWhole, $this->speaksForItsDays] = [$from, $to, $isWhole, ! $isANotice];
        $this->moved = BigDecimal::zero();
    }

    /** @param  array<string, mixed>  $said  رصيدٌ أو حركةٌ كما في {@see Said} */
    public function hear(array $said): void
    {
        if ($said['what'] === Said::REFUSED) {
            $this->refused++;

            return;
        }

        if ($said['what'] === Said::BALANCE) {
            $this->currency ??= $said['currency'];
            $this->isWhole = $this->isWhole && ($said['goes_on'] ?? false) === false;
            $is = ['amount' => (string) $said['amount'], 'on' => (string) $said['on']];
            if ($said['kind'] !== 'booked' || $said['when'] === 'interim') return;

            if ($said['when'] === 'opening') {
                $this->opening ??= $is;
            } else {
                $this->closing = $is;
                // يبلغ الكشفُ يومَ رصيده الأخير ولو لم يتحرّك فيه شيء
                if ($this->to === null || $this->to < $is['on']) $this->to = $is['on'];
            }

            return;
        }

        if ($said['what'] !== Said::ENTRY || $said['takes_back']) return;

        $this->currency ??= $said['currency'];
        $this->isOneCurrency = $this->isOneCurrency && $said['currency'] === $this->currency;
        $this->partsOff += $said['parts_fit'] === false ? 1 : 0;
        $this->reversals += $said['is_reversal'] ? 1 : 0;
        $day = (string) $said['booked_on'];
        $this->movedOnItsFirst = $this->movedOnItsFirst || $day === ($this->opening['on'] ?? null);
        $this->from = $this->from === null || $day < $this->from ? $day : $this->from;
        $this->to = $this->to === null || $day > $this->to ? $day : $this->to;

        if ($said['state'] === 'booked') {
            $this->booked++;
            $this->moved = $this->moved->plus((string) $said['amount']);
        } else {
            $this->pending++;
        }
    }

    /** أينتهي بما بدأ به وما تحرّك؟ وnull حيث لم يُقل أحدُ الرصيدين */
    public function fits(): ?bool
    {
        return $this->opening === null || $this->closing === null || ! $this->isOneCurrency ? null : $this->difference()->isZero();
    }

    /** بكم لا يستقيم. يُقاس به الملفُّ وحدَه، وليس رقماً لشيءٍ آخر */
    public function difference(): BigDecimal
    {
        if ($this->opening === null || $this->closing === null) throw new LogicException('لا يُقاس كشفٌ على رصيدٍ لم يُقل');

        return BigDecimal::of($this->closing['amount'])->minus($this->opening['amount'])->minus($this->moved);
    }

    /** أيبدأ آخرُ حيث انتهى هذا؟ وnull حيث لا يُعرف */
    public function isFollowedBy(?string $opening): ?bool
    {
        return $this->closing === null || $opening === null ? null : BigDecimal::of($this->closing['amount'])->isEqualTo($opening);
    }

    /**
     * الأيّامُ التي لا يأتي فيها غيرُ ما ذكره. وnull حيث لا يقول ذلك: إشعارٌ بحركاتٍ مفردة، أو جزءٌ من كشف، أو كشفٌ لا
     * يسمّي أيّامَه ولا رصيديه.
     *
     * @return array{string, string}|null
     */
    public function saysAllOf(): ?array
    {
        // الرصيدُ الذي يبدأ به كثيراً ما يكون رصيدَ مساءٍ قبله
        $from = $this->toldFrom ?? ($this->opening === null || $this->movedOnItsFirst ? $this->opening['on'] ?? null : date('Y-m-d', (int) strtotime($this->opening['on'] . ' +1 day')));
        $to = $this->toldTo ?? $this->closing['on'] ?? null;

        return $this->isWhole && $this->speaksForItsDays && $from !== null && $to !== null && $from <= $to ? [$from, $to] : null;
    }

    public function sharesDaysWith(self $other): bool
    {
        return $this->from !== null && $this->to !== null && $other->from !== null && $other->to !== null && $this->from <= $other->to && $other->from <= $this->to;
    }

    /** أيمضي هذا من حيث انتهى آخرُ في الملفّ، فيقول كلاهما حركاتٍ مختلفةً من يومٍ واحد؟ */
    public function goesOnFrom(self $other): bool
    {
        if ($this->opening === $other->opening && $this->closing === $other->closing && [$this->from, $this->to, $this->statement] === [$other->from, $other->to, $other->statement]) return false;

        return ($other->isFollowedBy($this->opening['amount'] ?? null) === true && $this->from >= $other->to) || (! $other->isWhole && $this->statement !== null && self::numberOf($this) === self::numberOf($other));
    }

    /** `12/1` و`12/2` ورقتان من كشفٍ واحد */
    private static function numberOf(self $one): string
    {
        return explode('/', (string) $one->statement)[0];
    }

    /** @return array<string, mixed> ما يُقال عنه ويُحفظ */
    public function told(): array
    {
        return [
            'account' => $this->digest, 'hint' => $this->hint, 'currency' => $this->currency, 'statement' => $this->statement, 'from' => $this->from, 'to' => $this->to, 'made_at' => $this->madeAt, 'all_of' => $this->saysAllOf(),
            'opening' => $this->opening, 'closing' => $this->closing, 'booked' => $this->booked, 'pending' => $this->pending, 'reversals' => $this->reversals, 'refused' => $this->refused,
            'parts_off' => $this->partsOff, 'is_whole' => $this->isWhole, 'fits' => $this->fits(), 'difference' => $this->fits() === false ? (string) $this->difference() : null,
        ];
    }
}
