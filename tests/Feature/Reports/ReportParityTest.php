<?php

namespace Tests\Feature\Reports;

use App\Support\Money\Money;
use App\Support\Reports\ReportRun;

/** كلُّ تقريرٍ يقول ما تقوله شاشتُه إلى الفلس: المبالغُ تُقابَل بصفحةِ الشاشة نفسِها كما تُعرض لقارئها */
class ReportParityTest extends ReportsCase
{
    public function test_every_report_shows_the_same_figures_as_its_screen(): void
    {
        $this->world();
        $this->payment('2026-05-15', '300');
        $this->payment('2026-06-04', '12.375');
        $u = $this->manager();
        foreach (self::KEYS as $key) {
            foreach ([[], ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']] as $in) {
                $run = ReportRun::open($u, $key, $in);
                $this->assertNotNull($run, $key);
                $a = $run->answer();
                $this->assertTrue($run->ok(), "{$key}: {$a['reason']}");
                $page = $this->plain($this->actingAs($u)->get($a['source_url'])->assertOk()->getContent());
                foreach ([$a['headline'], ...$a['measures']] as $m) {
                    if ($m['value'] === null || ! in_array($m['type'], ['money', 'count'], true)) continue;
                    if (in_array($key, ['classes', 'customers'], true) && (float) $m['value'] === 0.0) continue;   // فئةٌ أو شريحةٌ خالية لا تطبعها الشاشة
                    $this->assertStringContainsString($this->shown($m['value'], $m['type']), $page, "{$key}: {$m['label']}");
                }
                [$rows, $total] = $run->rows(1, 50);
                $this->assertGreaterThan(0, $total, $key);
                foreach ($rows as $r) foreach ($a['columns'] as $c) {
                    $v = $r['cells'][$c['key']] ?? null;
                    if ($v !== null && $c['type'] === 'money' && ! ($key === 'customers' && (float) $v === 0.0)) $this->assertStringContainsString($this->shown($v, 'money'), $page, "{$key}: {$c['label']}");
                }
            }
        }
    }

    /** وشاشةُ المركز نفسُها تطبع الرقمَ ذاتَه، والتقريرُ مفتوحٌ من الفهرس */
    public function test_the_centre_opens_each_report_it_lists(): void
    {
        $this->world();
        $u = $this->manager();
        $index = $this->actingAs($u)->get(route('reportcenter.index'))->assertOk();
        foreach (self::KEYS as $key) {
            $run = ReportRun::open($u, $key, []);
            $index->assertSee($run->def->question);
            $page = $this->plain($this->actingAs($u)->get(route('reportcenter.show', $key))->assertOk()->assertSee($run->def->title)->getContent());
            $h = $run->answer()['headline'];
            $this->assertStringContainsString($this->shown($h['value'], $h['type']), $page, $key);
        }
    }

    private function shown(string $v, string $type): string
    {
        return $type === 'count' ? number_format((int) $v) : Money::group($v);
    }

    private function plain(string $html): string
    {
        return html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $html)));
    }
}
