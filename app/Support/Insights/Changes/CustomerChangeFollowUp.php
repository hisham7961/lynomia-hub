<?php

namespace App\Support\Insights\Changes;

/** مراجعةُ الاعتماد على عميلٍ واحد */
final class CustomerChangeFollowUp extends ChangeFollowUp
{
    public function group(): string
    {
        return 'customers';
    }

    protected function says(): array
    {
        return ['title' => 'مراجعة اعتماد المبيعات على عميل واحد في', 'checks' => ['customer_share' => 'ما يربطنا به: عقدٌ ومدّتُه، وما عليه لنا، ومتى آخرُ أمر. ومن العملاء الذين يمكن أن يزيدوا.']];
    }
}
