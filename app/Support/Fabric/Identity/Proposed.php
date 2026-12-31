<?php

namespace App\Support\Fabric\Identity;

/** ما فعلته القواعدُ في نظرةٍ واحدة */
final class Proposed
{
    /**
     * @param  int  $linked  مفاتيحُ صارت على شيء
     * @param  int  $joined  أشياءُ صارت جزءاً من غيرها بقاعدة
     * @param  int  $asked  أسئلةٌ لم تُسأل من قبل
     * @param  int  $withdrawn  أسئلةٌ لم يعد لها ما يقولها
     * @param  int  $let  روابطُ ذهب دليلُها
     * @param  bool  $isWhole  أبلغت آخرَها؟
     */
    public function __construct(public int $linked = 0, public int $joined = 0, public int $asked = 0, public int $withdrawn = 0, public int $let = 0, public bool $isWhole = true) {}

    /** @param array{0: int, 1: int, 2: int} $done */
    public function and(array $done): void
    {
        $this->linked += $done[0];
        $this->joined += $done[1];
        $this->asked += $done[2];
    }
}
