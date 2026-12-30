<?php

namespace Tests\Feature\Planning;

/** ثلاثون شهراً ثابتة: إيرادٌ 1000 وتكلفةٌ 600 تُدفع في يومها ومصروفٌ 100، والتحصيلُ بعد 25 يوماً. والنقدُ بقدر رأس المال */
trait Story
{
    protected function story(string $capital, string $expense = '100'): void
    {
        $this->chart();
        $this->entry('2024-01-01', [[1, $capital, '0'], [8, '0', $capital]]);
        for ($i = 0; $i < 30; $i++) {
            $m = \App\Support\Metrics\Planning\History::shift('2024-03', $i);
            $due = date('Y-m-d', strtotime($m . '-10 UTC') + 86400 * 20);
            $paid = date('Y-m-d', strtotime($due . ' UTC') + 86400 * 5);
            $this->bill($m . '-10', $due, '1000', $paid <= '2026-09-09' ? $paid : null);
            $this->bill($m . '-10', $m . '-10', '600', $m . '-10', 501, true);
            $this->entry($m . '-20', [[6, $expense, '0'], [1, '0', $expense]]);
            $this->order($m . '-10', [[null, '1000']], ['lines_subtotal' => '1000']);
        }
    }
}
