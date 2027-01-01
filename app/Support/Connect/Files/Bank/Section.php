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
    /** لا بقيّةَ للكشف نفسِه بعد هذا. وnull حيث لم يقلها: رصيدُه الأخيرُ يقولها */
    public ?bool $isWhole;

    /** ولا شيءَ منه قبله. وnull كذلك: يقولها رصيدُه الأوّل */
    public ?bool $isFirst;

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

    /** حركاتٌ يقول اسمُها غيرَ إشارتها */
    public int $turned = 0;

    /** أيّامٌ يُحفظ ما تحرّك في كلٍّ منها. وما زاد لا يُقاس به */
    private const MOST_DAYS = 400;

    private BigDecimal $moved;

    /** @var array<string, BigDecimal> */
    private array $movedOn = [];

    private bool $isOneCurrency = true;

    /** @var array<string, list<array{string, ?string}>> مبالغُ أوّل أيّامه وآخرها وكلامُها بترتيبها، ولو زادت واحدةً على ما يُحفظ */
    private array $ofItsEnds = [];

    /** أوّلُ يومٍ تحرّك فيه شيءٌ كما كُتب الكشف، وآخرُه: من البنوك من يبدأ بالأحدث */
    private ?string $firstSaid = null;

    private ?string $lastSaid = null;

    public function __construct(
        public readonly ?string $digest,
        public readonly ?string $hint,
        public ?string $currency,
        public readonly ?string $statement,
        public readonly ?string $madeAt,
        ?bool $isWhole,
        public ?string $from,
        public ?string $to,
        bool $isANotice = false,
        ?bool $isFirst = true,
        private readonly ?int $page = null,
    ) {
        [$this->toldFrom, $this->toldTo, $this->isWhole, $this->isFirst, $this->speaksForItsDays] = [$from, $to, $isWhole, $isFirst, ! $isANotice];
        $this->moved = BigDecimal::zero();
    }

    /**
     * @param  array<string, mixed>  $said  رصيدٌ أو حركةٌ كما في {@see Said}
     * @param  ?string  $words  كلامُ حركةٍ لا رقمَ لها ({@see Steps::wordsOf()})
     */
    public function hear(array $said, ?string $words = null): void
    {
        if ($said['what'] === Said::REFUSED) {
            $this->refused++;

            return;
        }

        if ($said['what'] === Said::BALANCE) {
            $this->currency ??= $said['currency'];
            $is = ['amount' => (string) $said['amount'], 'on' => (string) $said['on']];
            if ($said['kind'] !== 'booked' || $said['when'] === 'interim') return;

            $isInside = ($said['is_inside'] ?? false) === true;
            if ($said['when'] === 'opening') {
                $this->isFirst = $isInside ? false : $this->isFirst ?? true;
                $this->opening ??= $is;
            } else {
                $this->isWhole = $isInside ? false : $this->isWhole ?? true;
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
        $this->turned += ($said['is_turned'] ?? false) ? 1 : 0;
        $day = (string) $said['booked_on'];
        $this->movedOnItsFirst = $this->movedOnItsFirst || $day === ($this->opening['on'] ?? null);
        $this->from = $this->from === null || $day < $this->from ? $day : $this->from;
        $this->to = $this->to === null || $day > $this->to ? $day : $this->to;

        if ($said['state'] === 'booked') {
            $this->booked++;
            $this->moved = $this->moved->plus((string) $said['amount']);
            $this->movedOn[$day] = ($this->movedOn[$day] ?? BigDecimal::zero())->plus((string) $said['amount']);
            [$this->firstSaid, $this->lastSaid] = [$this->firstSaid ?? $day, $day];
            if (count($this->ofItsEnds[$day] ?? []) <= Steps::MOST) $this->ofItsEnds[$day][] = [(string) $said['amount'], $words];
            if (count($this->ofItsEnds) > 2) $this->ofItsEnds = array_intersect_key($this->ofItsEnds, [min(array_keys($this->ofItsEnds)) => true, max(array_keys($this->ofItsEnds)) => true]);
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
     * أوّلُ الأيّام التي لا يأتي فيها غيرُ ما ذكره وآخرُها، هو أو بقيّةُ أوراقه ({@see OneAfterAnother}). وnull لما لا يقوله منهما:
     * إشعارٌ بحركاتٍ مفردة، أو ورقةٌ من كشف، أو كشفٌ لا يسمّي أيّامَه ولا رصيديه.
     *
     * @return array{?string, ?string}
     */
    public function days(): array
    {
        if (! $this->speaksForItsDays) return [null, null];

        [$opened, $to] = [$this->opening['on'] ?? null, $this->toldTo ?? $this->closing['on'] ?? null];
        // الرصيدُ الذي يبدأ به كثيراً ما يكون رصيدَ مساءٍ قبله، إلا حيث تحرّك شيءٌ في يومه أو انتهى الكشفُ فيه
        $from = $this->toldFrom ?? ($opened === null || $this->movedOnItsFirst || $opened === $to ? $opened : date('Y-m-d', (int) strtotime($opened . ' +1 day')));

        return [$from, $to];
    }

    public function sharesDaysWith(self $other): bool
    {
        return $this->from !== null && $this->to !== null && $other->from !== null && $other->to !== null && $this->from <= $other->to && $other->from <= $this->to;
    }

    /** أيمضي هذا من حيث انتهى آخرُ في الملفّ، فيقول كلاهما حركاتٍ مختلفةً من يومٍ واحد؟ */
    public function goesOnFrom(self $other): bool
    {
        if ($this->opening === $other->opening && $this->closing === $other->closing && [$this->from, $this->to, $this->statement] === [$other->from, $other->to, $other->statement]) return false;

        return ($other->isFollowedBy($this->opening['amount'] ?? null) === true && $this->from >= $other->to) || ($other->isWhole !== true && $this->statement !== null && self::numberOf($this) === self::numberOf($other));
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
            'account' => $this->digest, 'hint' => $this->hint, 'currency' => $this->currency, 'statement' => $this->statement, 'from' => $this->from, 'to' => $this->to, 'made_at' => $this->madeAt, 'days' => $this->days(),
            'opening' => $this->opening, 'closing' => $this->closing, 'booked' => $this->booked, 'pending' => $this->pending, 'reversals' => $this->reversals, 'refused' => $this->refused,
            'parts_off' => $this->partsOff, 'is_first' => $this->isFirst === true, 'is_whole' => $this->isWhole === true, 'page' => $this->page, 'fits' => $this->fits(),
            'moved' => $this->isOneCurrency && count($this->movedOn) <= self::MOST_DAYS ? array_map(strval(...), $this->movedOn) : null, 'difference' => $this->fits() === false ? (string) $this->difference() : null,
            'steps' => $this->steps(),
        ];
    }

    /** @return array{from: ?list<string>, to: ?list<string>} {@see Steps} */
    private function steps(): array
    {
        $on = fn (?string $day): array => $this->firstSaid <= $this->lastSaid ? $this->ofItsEnds[$day] ?? [] : array_reverse($this->ofItsEnds[$day] ?? []);

        return $this->isOneCurrency
            ? ['from' => Steps::after($this->opening['amount'] ?? null, $on($this->from)), 'to' => Steps::before($this->closing['amount'] ?? null, $on($this->to))]
            : ['from' => null, 'to' => null];
    }
}
