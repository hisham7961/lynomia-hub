<?php

namespace App\Support\Insights\Changes;

/** مراجعةُ الاعتماد على صنفٍ واحد */
final class SalesChangeFollowUp extends ChangeFollowUp
{
    public function group(): string
    {
        return 'sales';
    }

    protected function says(): array
    {
        return ['title' => 'مراجعة اعتماد المبيعات على صنف واحد في', 'checks' => ['product_share' => 'الصنف: توريدُه وبديلُه إن انقطع، ومخزونُه، وما يمكن أن يُباع معه.']];
    }
}
