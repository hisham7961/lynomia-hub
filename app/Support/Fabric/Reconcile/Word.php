<?php

namespace App\Support\Fabric\Reconcile;

use App\Support\Fabric\Identity\Sides;
use Brick\Math\BigDecimal;

/**
 * كلمةٌ من كلمات المال عن بيعٍ واحد: كم، وما مدى يقينها، ومن قالها. بلا مبلغٍ = لا يُعرف كم، وليس صفراً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/Word.php
 */
final class Word
{
    public const TOLD = 'told';

    /** يُنتظر ولم يُرَ بعد */
    public const EXPECTED = 'expected';

    public const SEEN = 'seen';

    public const NONE = 'none';

    /** هناك شيء، ولا يُعرف كم منه لهذا البيع */
    public const UNKNOWN = 'unknown';

    /** لا يراه هذا القارئ */
    public const HIDDEN = 'hidden';

    public const LABELS = ['ordered' => 'قيمة الطلب', 'booked' => 'أمره في أودو', 'paid' => 'ما دفعه العميل', 'given_back' => 'المُعاد للعميل', 'paid_out' => 'ما يصل إلى الشركة'];

    public const STATES = [
        self::TOLD => 'كما يذكره مصدره', self::EXPECTED => 'متوقع، ولم يظهر كاملاً في البنك بعد', self::SEEN => 'ظهر في البنك', self::NONE => 'لا يُعرف منه شيء', self::UNKNOWN => 'المبلغ غير معروف', self::HIDDEN => 'لا يظهر لدورك',
    ];

    /**
     * @param  array<string, string>  $amounts  لكلِّ عملةٍ مبلغُها، ولا تُجمع عملتان
     * @param  list<string>  $by  أسماءُ من قاله
     */
    public function __construct(public readonly string $state, public readonly array $amounts = [], public readonly array $by = []) {}

    /**
     * @param  list<array{0: ?string, 1: BigDecimal|string|null}>  $amounts  عملةٌ ومبلغ
     * @param  list<string>  $by
     */
    public static function of(string $state, array $amounts, array $by = []): self
    {
        if ($amounts === []) return new self(self::NONE, [], $by);
        $sums = [];
        foreach ($amounts as [$currency, $amount]) {
            // جزءٌ لا يقوله أحدٌ يجعل الكلَّ مجهولاً، لا أصغر
            if ($currency === null || $amount === null) return new self(self::UNKNOWN, [], $by);
            $sums[$currency] = (string) BigDecimal::of($sums[$currency] ?? '0')->plus($amount)->toScale(6);
        }
        ksort($sums);

        return new self($state, $sums, $by);
    }

    /** @return array{id: string, label: string, state: string, state_label: string, amounts: list<array{currency: string, amount: string, text: string}>, by: list<string>} */
    public function told(string $id): array
    {
        return ['id' => $id, 'label' => self::LABELS[$id], 'state' => $this->state, 'state_label' => self::STATES[$this->state], 'by' => $this->by,
            'amounts' => array_map(static fn (string $currency, string $amount): array => ['currency' => $currency, 'amount' => $amount, 'text' => (string) Sides::money($amount, $currency)], array_keys($this->amounts), array_values($this->amounts))];
    }
}
