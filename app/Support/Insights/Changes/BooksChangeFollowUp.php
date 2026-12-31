<?php

namespace App\Support\Insights\Changes;

/** مراجعةُ ما تغيّر في الدفاتر والمقبوضات */
final class BooksChangeFollowUp extends ChangeFollowUp
{
    public function group(): string
    {
        return 'books';
    }

    protected function says(): array
    {
        return ['title' => 'مراجعة ما تغيّر في دفاتر', 'checks' => [
            'margin' => 'الهامش: أسعارُ البيع والخصومُ في الشهر، وكلفةُ ما اشتُري، وتكلفةٌ رُحّلت في غير شهرها.',
            'expense' => 'المصروف: ما قُيّد في الحساب، وهل يخصّ أشهراً أخرى، وهل هو حسابُه.',
            'large_payment' => 'الدفعة: عمّاذا هي، وهل طوبقت مع فاتورتها، وهل وصلت إلى البنك.']];
    }
}
