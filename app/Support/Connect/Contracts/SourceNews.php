<?php

namespace App\Support\Connect\Contracts;

/**
 * شيءٌ عن المصدر نفسِه لا عمّا قاله. رموزٌ وأعداد، ولا كلمةَ من المزوّد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/SourceNews.php
 */
final readonly class SourceNews
{
    /** انتهى حقُّ الحساب. يُقال مرّةً لشركة الحساب. */
    public const AUTHORITY_ENDED = 'authority_ended';

    /** ينتهي بعد كذا يوماً (`days`). يُقال قبل شهرٍ وأسبوعٍ ويوم. */
    public const AUTHORITY_ENDS = 'authority_ends';

    /** ما انتهى حلّ محلَّه غيرُه والحسابُ يقرأ به. */
    public const AUTHORITY_GIVEN = 'authority_given';

    /** أنهى شخصٌ الحساب. */
    public const ACCOUNT_OVER = 'account_over';

    /** لا جديدَ منذ مدّةٍ أطولَ ممّا ينبغي. */
    public const LATE = 'late';

    /** رُدّت صفوفٌ لم تكن تُردّ. */
    public const REFUSED = 'refused';

    /** كلمةٌ لم يصفها أحد، أو حقلٌ كان دائماً وغاب. */
    public const SHAPE_CHANGED = 'shape_changed';

    /** لا يمضي من نفسه. */
    public const STANDS = 'stands';

    /** عاد يقرأ بعد واحدٍ من هذه. */
    public const RECOVERED = 'recovered';

    /** @param  array<string, scalar|list<string>|null>  $facts */
    public function __construct(public string $kind, public string $company, public string $account, public ?string $source = null, public ?string $dataset = null, public ?string $run = null, public array $facts = []) {}
}
