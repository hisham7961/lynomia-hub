<?php

namespace App\Support\Insights\Changes;

/** مراجعةُ أسعار الشراء والاعتماد على مورّد */
final class PurchaseChangeFollowUp extends ChangeFollowUp
{
    public function group(): string
    {
        return 'purchases';
    }

    protected function says(): array
    {
        return ['title' => 'مراجعة أسعار الشراء والموردين في', 'checks' => [
            'supplier_price' => 'السعر: هل زال خصمُ كميّة، أو تغيّرت العبوة، أو رُفع السعر. وعرضُ سعرٍ من مورّدٍ آخر.',
            'supplier_share' => 'المورّد: بديلُه إن توقّف، ومهلةُ توريده، وعقدُه.']];
    }
}
