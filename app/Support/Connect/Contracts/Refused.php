<?php

namespace App\Support\Connect\Contracts;

use RuntimeException;

/**
 * لماذا لم يعد شيءٌ يُستعمل. الكلمةُ تقرّر ما بعدها، ولا عنوانَ فيها ولا رأسَ ولا متنَ من المزوّد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/Refused.php
 */
final class Refused extends RuntimeException
{
    /** انتهى الحقُّ أو سُحب. */
    public const AUTHORITY_ENDED = 'authority_ended';

    /** الحقُّ لا يبلغ هذا. */
    public const NOT_ALLOWED = 'not_allowed';

    /** سُئل كثيراً في وقتٍ قصير؛ و`againAfter` متى يُعاد. */
    public const TOO_FAST = 'too_fast';

    /** لم يعد عند المزوّد. */
    public const GONE = 'gone';

    /** لم يُفهم السؤال: البيانُ والمزوّدُ لم يعودا متّفقين. */
    public const BAD_QUESTION = 'bad_question';

    /** العطلُ عند المزوّد، أو هو ساكت. */
    public const THEIR_FAULT = 'their_fault';

    /** تحويل، أو صفحةُ دخول، أو محتوىً آخر، أو جوابٌ مقطوعٌ أو بشكلٍ آخر. */
    public const NOT_AN_ANSWER = 'not_an_answer';

    /** جوابٌ يقول «نجح» وفيه خطأ. */
    public const ERROR_INSIDE = 'error_inside';

    /** حلّ حقٌّ آخرُ محلَّ الذي سُئل به، فما قيل عن ذاك لا يقول شيئاً عن الحساب. */
    public const RIGHT_REPLACED = 'right_replaced';

    /** لم يُسأل أصلاً: إيقافٌ أو مضيفٌ غيرُ معتمدٍ أو حدٌّ أو ميزانيّة. */
    public const NOT_ASKED = 'not_asked';

    /**
     * بأيِّ حقٍّ سُئل: معرّفاتُ صفوفه لا ما فيها. null حيث لا يُعرف.
     *
     * @var list<int>|null
     */
    public ?array $right = null;

    public function __construct(public readonly string $why, public readonly ?string $detail = null, public readonly ?int $status = null, public readonly ?int $againAfter = null)
    {
        parent::__construct($detail === null ? $why : "{$why}: {$detail}");
    }

    /** هل يكون هذا مرّةً عابرة: صفحةٌ للناس أو نصفُ جواب. يُسأل الشيءُ نفسُه بضعَ مرّاتٍ قبل أن يُصدَّق. */
    public static function mayBeAStumble(string $why, ?string $detail): bool
    {
        return $why === self::NOT_AN_ANSWER && in_array($detail, ['page', 'sign_in_page', 'empty', 'cut_off', 'list_moves'], true);
    }

    /** هل ينفع أن يُسأل الشيءُ نفسُه لاحقاً. */
    public function mayPass(): bool
    {
        return in_array($this->why, [self::TOO_FAST, self::THEIR_FAULT, self::RIGHT_REPLACED], true);
    }
}
