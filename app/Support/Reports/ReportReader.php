<?php

namespace App\Support\Reports;

/** قارئُ تقريرٍ من محرّك شاشته: جوابُه ثم صفوفُه صفحةً صفحة */
interface ReportReader
{
    /** @return array<string, mixed> ما في `ReportRun::BLANK` */
    public function answer(): array;

    /** @return array{0: list<array{level: string, cells: array<string, ?string>, url: ?string}>, 1: int} الصفوفُ وعددُها كلِّها */
    public function rows(int $page, int $per): array;
}
