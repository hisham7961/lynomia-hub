<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportDefinition;

/** **«أيُّ تقريرٍ يجيبني عن…؟»** — بحثُ الكتالوج نفسِه، وما لا يفتح للسائل لا يُذكر أنه موجود */
final class FindReportTool implements AskTool
{
    private const SHOWN = 4;

    public function key(): string
    {
        return 'hub_find_report';
    }

    public function modules(): array
    {
        return [];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (! ReportCatalogue::any($u)) return null;

        return [
            'description' => 'يدلّ على التقرير أو الشاشة التي تجيب سؤالاً: «أيُّ تقريرٍ يجيبني عن…؟» و«أين أرى…؟». يعيد أسماءً لا أرقاماً، والرابطُ يظهر تحت الجواب. '
                . 'وللأرقام استعمل `hub_run_report` بمفتاح التقرير.',
            'properties' => ['about' => ['type' => 'string', 'description' => 'ما يسأل عنه بكلماتٍ قليلة: «ذمم متأخرة»، «ربح»، «نفاد المخزون»']],
            'required' => ['about'],
        ];
    }

    public function check(array $args): ?string
    {
        return trim((string) $args['about']) === '' ? 'اكتب عمَّ يسأل' : null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $found = array_slice(ReportCatalogue::search($u, (string) $args['about']), 0, self::SHOWN);
        if ($found === []) {
            return AskToolResult::ok([], [], [], 'لا تقريرَ يطابق هذه الكلمات ممّا يفتح للسائل. جرّب كلمةً أخرى مرّةً، ثم قل له ذلك.', false, ['reports' => []]);
        }

        $asks = ReportCatalogue::asks((string) $args['about']);

        return AskToolResult::ok(array_map(fn (ReportDefinition $d) => ['report' => $d->title, 'answers' => $d->question, 'source' => $d->source, 'key' => $d->runs() ? $d->key : null], $found), [], [],
            ($asks ? 'الصفوفُ الأقربُ أوّلاً. سمِّ التقريرَ وما يجيب عنه، ' : 'لم يقل عمَّ يسأل، فهذه بعضُ ما يفتح له لا الأقربُ إلى سؤاله: سمِّها واسأله عمَّ يريد، ') . 'ولا تكتب رابطاً: روابطُها تظهر تحت جوابك.', false,
            ['reports' => array_map(fn (ReportDefinition $d) => $d->key, $found), 'links' => array_map(fn (ReportDefinition $d) => ['title' => $d->title, 'url' => $d->url([], false)], $found)]);
    }

    /** اسمُ التقرير نفسُه لا يبقى بعد سحب حقِّه */
    public function stillVisible(User $u, array $seen): bool
    {
        return array_diff(array_map('strval', (array) ($seen['reports'] ?? [])), array_map('strval', array_keys(ReportCatalogue::visible($u)))) === [];
    }
}
