<?php

namespace Tests\Feature\Review217;

use App\Models\{FinDocument, Role, User};
use Tests\TestCase;

/** قارئٌ بلا تعديل، و«الإجمالي» محجوبٌ عنه بقاعدة الدور: بطاقةُ «التحصيل» الجديدة لا تطبعه */
class FinTotalMaskTest extends TestCase
{
    public function test_view_only_reader_does_not_get_the_hidden_total(): void
    {
        $this->seedCore();
        $doc = new FinDocument;
        $doc->forceFill(['doc_no' => 'INV-1', 'kind' => (string) collect(hub_mod('fin')['fields'])->firstWhere('key', 'kind')['options'][0], 'state' => 'مدفوعة جزئياً', 'total' => 987654, 'paid' => 1000, 'meta' => ['payments' => [['amount' => 1000, 'at' => '2026-12-01']]]])->save();
        $r = Role::create(['name' => 'ع', 'scope' => 'all', 'flags' => [], 'matrix' => ['fin' => ['v' => 1, 'fieldsec' => 1]], 'field_rules' => ['fin' => ['total' => 'hide', 'amount' => 'hide']]]);
        $u = User::create(['name' => 'ق', 'email' => 'f@t.local', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->assertSame('hide', hub_field_mode($u, 'fin', 'total'));
        $h = str_replace(',', '', self::withoutOpaqueIds($this->actingAs($u)->get("/m/fin/{$doc->id}")->assertOk()->getContent()));
        $this->assertStringContainsString('1000', $h);
        preg_match_all('/.{60}(987654|986654).{30}/u', $h, $m);
        $this->assertSame([], $m[0]);
    }
}
