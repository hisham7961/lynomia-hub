<?php

namespace App\Support\Reports;

/** قارئُ تقريرٍ من محرّك شاشته: جوابُه، وصفوفُه صفحةً صفحة أو كلُّها في قراءةٍ واحدة */
interface ReportReader
{
    /** @return array<string, mixed> ما في `ReportRun::BLANK` */
    public function answer(): array;

    /** @return list<array{level: string, cells: array<string, ?string>, url: ?string}> */
    public function rows(int $page, int $per): array;

    /** كم صفّاً في التقرير كلِّه */
    public function count(): int;

    /** يقرأ الصفوفَ كلَّها مرّةً (حتى `$limit`)، فتُقلَّب صفحاتُها بعدها من الذاكرة. @return string بصمةُ ما قُرئ */
    public function hold(int $limit): string;

    /** المصدرُ يصل لكنه لم يبلغ آخرَ أيّام السؤال: حتى متى وصل. null = بلغها، أو المانعُ غيرُ التأخّر. تُسأل الحداثةُ وحدَها بلا أرقام */
    public function awaits(): ?string;
}
