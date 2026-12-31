<?php

namespace Tests\Feature\Review217;

use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** كلُّ مرجعٍ يشير إليه حقلٌ في السجل يُطلب من ops/options — ولا يُجاب بـ٥٠٠ (يظهر على MySQL وحدها) */
class OptionsAllRefsTest extends TestCase
{
    use InteractsWithMobileAuth;

    public function test_every_ref_answers(): void
    {
        $this->seedCore();
        $refs = [];
        foreach (hub_modules() as $mk => $d) foreach ($d['fields'] as $f) if (($f['type'] ?? '') === 'ref') $refs[$f['ref']][] = "$mk.{$f['key']}";
        $h = ['Authorization' => 'Bearer ' . $this->mobileLogin($this->owner)['access_token']];
        $bad = [];
        foreach ($refs as $ref => $from) {
            $r = $this->getJson("/api/mobile/v1/ops/options/{$ref}", $h);
            if ($r->status() !== 200) $bad[] = "$ref ({$r->status()}) من " . implode(' ', array_slice($from, 0, 3));
        }
        fwrite(STDERR, count($refs) . " مرجعاً\n");
        $this->assertSame([], $bad);
    }
}
