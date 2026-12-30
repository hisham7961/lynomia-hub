<?php

namespace Tests\Feature\Review16;

use App\Models\OdooConnection;
use App\Models\Role;
use App\Models\User;
use App\Support\Ops\AlertEngine;
use App\Support\Sources\Odoo\ConnectionPurge;
use App\Support\Sources\Odoo\SourceCheck;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** مراجعةُ «اتصالات أودو»: الحذفُ والمسح. كلُّ اختبارٍ هنا عيبٌ يسقط به. */
class OdooPurgeTest extends TestCase
{
    use MirrorFixture;

    private OdooConnection $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMirror();
        $this->c = OdooConnection::query()->findOrFail($this->src->connection_id);
        $this->order('2026-08-01', [[11, '700']]);
        $this->order('2026-09-01', [[11, '600']]);
    }

    /** القيدُ يأخذ الشركةَ المختارةَ في أعلى الشاشة لا الشركةَ التي مُسحت أرقامُها */
    public function test_مدقّقُ_شركةٍ_يقرأ_في_السجلّ_كم_أمراً_وفاتورةً_كان_لشركةٍ_أخرى(): void
    {
        $mine = $this->company('شركةُ المدقّق', false);
        $role = Role::create(['name' => 'مدقّق', 'is_owner' => false, 'scope' => 'all', 'flags' => ['audit' => 1], 'matrix' => []]);
        $u = User::create(['name' => 'مدقّق', 'email' => 'aud@example.test', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => [$mine->id]]);
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp, 'hub.company' => $mine->id])
            ->post(route('integrations.odoo.purge', $this->c->id), ['name' => $this->c->name])->assertSessionHasNoErrors();
        $order = DB::table('audits')->where('action', ConnectionPurge::AUDIT_ORDER)->sole();

        $this->app['session']->flush();
        $seen = $this->actingAs($u)->get(route('audit.show', $order->id));
        $this->assertStringNotContainsString('أوامر البيع', (string) $seen->getContent());
        $seen->assertNotFound();
    }

    /** ما يقع بين الأمر والإغلاق: قتلُ العمليّة، أو خطأٌ من القاعدة. والمهمّةُ تُكمل المحوَ ولا تُكمل الإغلاق */
    public function test_مسحٌ_انقطع_في_منتصفه_يصير_تنبيهُ_شركته_تعافى(): void
    {
        AlertEngine::raise(SourceCheck::key('sales', $this->co->id), ['title' => 'مبيعاتُ «شركة ألف» المستوردةُ لا تطابق أودو', 'body' => 'أوامر البيع: 3 في أودو وليست عندنا.', 'module' => 'fin',
            'company_id' => $this->co->id, 'severity' => 'medium', 'domain' => SourceCheck::DOMAIN, 'subject' => 'شركة ألف', 'link' => '/', 'recipients' => []]);
        $cut = true;
        DB::listen(function ($q) use (&$cut) {
            if ($cut && preg_match('/^delete from .odoo_(?!private_routes)/i', $q->sql) === 1) throw new \RuntimeException('انقطع');
        });
        rescue(fn () => ConnectionPurge::order($this->c), null, false);
        $cut = false;
        $this->assertTrue($this->c->fresh()->trashed());

        foreach (['hub:odoo-sync', 'hub:odoo-check', 'hub:sales-watch', 'hub:books-watch', 'hub:commerce-watch'] as $job) $this->artisan($job);
        $this->assertNotNull($this->c->fresh()->purged_at, 'أكملت المهمّةُ المحو');
        $row = DB::table('alert_instances')->where('dedup_key', 'like', '%' . $this->co->id . '%')->sole();
        $this->assertSame('resolved', $row->status);
        $this->assertStringStartsWith('أُغلق بلا تعافٍ: المصدرُ حُذف', (string) $row->body);
    }
}
