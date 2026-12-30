<?php

namespace App\Support\Connect\Contracts;

use App\Support\Fabric\Contracts\Row;

/**
 * صفحةٌ واحدةٌ من نوع. `cursor` أين يُكمل، ويُحفظ في معاملة الصفحة. و`isLast` أنّ المصدرَ لا يملك غيرَ هذا، وحينها وحدها
 * يكتمل التشغيل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/Page.php
 */
final readonly class Page
{
    /**
     * @param  list<Row>  $rows
     * @param  list<array{key: ?string, why: string, field: ?string, given: ?string}>  $refused  صفوفٌ لم تُقرأ؛ و`given` نوعُ القيمة لا القيمة
     * @param  array<string, mixed>|null  $cursor
     * @param  array<string, int>  $unknownWords  كلماتٌ للمزوّد لم يصفها أحد، بالحقل والكلمة
     * @param  list<string>  $missing  حقولٌ في البيان لم يحملها صفٌّ من هذه الصفحة
     * @param  bool  $isWaiting  لم يصل شيءٌ بعد، ويُقال أين سيكون فقط
     */
    public function __construct(public array $rows, public array $refused, public ?array $cursor, public bool $isLast, public ?int $toldTotal = null, public array $unknownWords = [], public array $missing = [], public bool $isWaiting = false, public int $notThere = 0) {}
}
