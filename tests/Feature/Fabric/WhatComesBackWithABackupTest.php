<?php

namespace Tests\Feature\Fabric;

use App\Support\Fabric\Contracts\NotesAConflict;
use App\Support\Fabric\Intake\Conflicts;
use App\Support\Fabric\Keep\Forget;
use App\Support\Ops\Health;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\Feature\Review21\BacksUpInItsOwnRoom;
use Tests\TestCase;

/** نسخةٌ تعود فوق ما كُتب بعدها، والتناقضُ الذي يُقال */
class WhatComesBackWithABackupTest extends TestCase
{
    use BacksUpInItsOwnRoom;
    use FabricWorld;
    use ReadsAPage;
    use ThingsOfTheWorld;

    private NotesAConflict $notes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->notes = $this->app->make(NotesAConflict::class);
        $this->travelTo('2026-06-02 09:00:00');
        $this->openTheFabric();
    }

    /** ما رُبط قبلها يعود مربوطاً، وسطرٌ زيد بعدها يذهب، وما فُصل بعدها يعود ويُقال، وما جدّ بعدها يبقى */
    public function test_the_thing_and_its_lines_and_its_links_come_back_together(): void
    {
        $line = static fn (string $key): array => ['key' => $key, 'sku' => 'ABC', 'quantity' => 1, 'unit_price' => '5', 'total' => '5'];
        $this->takeIn($this->shop, 'orders', $this->order('1', '2026-05-05T10:00:00Z', children: ['order_lines' => [$line('a')]]));
        foreach ([$this->shop, $this->other] as $at => $store) $this->offers($store, "p{$at}", ['sku' => 'ABC-7', 'name' => 'Rose cream']);
        $this->look($this->ours, 'product');
        $one = $this->thingOf($this->ours, 'product', $this->shop, 'p:p0');
        $this->assertNotNull($one);
        $this->assertSame($one, $this->thingOf($this->ours, 'product', $this->other, 'p:p1'));
        $file = $this->backup();

        $this->takeIn($this->shop, 'orders', $this->order('1', '2026-05-06T10:00:00Z', children: ['order_lines' => [$line('a'), $line('b')]]));
        $this->takeIn($this->shop, 'orders', $this->order('2', '2026-05-06T10:00:00Z', ['number' => '1002']));
        $link = (int) DB::table('fabric_entity_links')->where('key', 'p:p1')->whereNotNull('live_key')->value('id');
        $this->things()->split($this->thing((int) $one), [$link], $this->decides((int) $one, 'اثنان'));
        $this->assertNotSame($one, $this->thingOf($this->ours, 'product', $this->other, 'p:p1'));

        $this->artisan('hub:import', ['file' => $file])->expectsOutputToContain('فذهب ما قرّره أشخاصٌ فيه بعدها')->assertExitCode(0);
        $this->assertSame($one, $this->thingOf($this->ours, 'product', $this->other, 'p:p1'));
        $first = $this->fact($this->shop, 'orders', '1');
        $this->assertSame(1, DB::table('fabric_order_lines')->where('parent_id', $first->id)->count());
        $this->assertNotNull($this->fact($this->shop, 'orders', '2'));
        $this->assertSame([1, 0], [(int) $first->revision, DB::table('fabric_entities')->whereNotIn('id', DB::table('fabric_entity_links')->select('fabric_entity_id'))->count()]);

        // ويُقرأ بعدها كما كان يُقرأ
        $this->takeIn($this->shop, 'orders', $this->order('1', '2026-05-06T10:00:00Z', children: ['order_lines' => [$line('a'), $line('b')]]));
        $this->assertSame(2, DB::table('fabric_order_lines')->where('parent_id', $first->id)->count());
    }

    /** نُسي بعد النسخة: يعود بلا بصمته في الحقائق وحالاتها، ولا يعود مع القراءة التالية */
    public function test_who_was_forgotten_after_it_stays_forgotten(): void
    {
        $them = $this->customer('someone@mail.example');
        foreach (['1', '2'] as $key) $this->sells($this->shop, $key, ['customer' => $them], seen: '2026-05-05T10:00:00Z');
        $file = $this->backup();
        $this->app->make(Forget::class)->person((string) $this->ours->id, 'email', 'someone@mail.example', $this->owner);
        $this->artisan('hub:import', ['file' => $file])->doesntExpectOutputToContain('من بقي يُنسى ثانيةً')->assertExitCode(0);

        $this->assertSame([0, 0], [DB::table('fabric_records')->where('person', $them)->count(), DB::table('fabric_records')->where('body', 'like', "%{$them}%")->count()]);
        $this->assertSame(1, DB::table('fabric_orders')->distinct()->count('customer'));
        $this->sells($this->shop, '1', ['customer' => $them, 'total' => '9'], seen: '2026-05-07T10:00:00Z');
        $this->assertNotSame($them, $this->fact($this->shop, 'orders', '1')->customer);
    }

    /** خادمٌ لا يعرف من نُسي: يُقال لمن استعاد */
    public function test_a_server_that_does_not_know_who_was_forgotten_says_so(): void
    {
        $this->sells($this->shop, '1', ['customer' => $this->customer('someone@mail.example')]);
        $file = $this->backup();
        $its = json_decode((string) file_get_contents($file), true);
        foreach (array_keys($its['_tables']) as $table) DB::table($table)->delete();
        $this->artisan('hub:import', ['file' => $file])->expectsOutputToContain('من طلب ذلك يُنسى ثانيةً')->assertExitCode(0);
    }

    /** خادمٌ كتب طلباً آخرَ بالرقم نفسِه: لا يختلط سجلٌّ بحقيقة غيره */
    public function test_a_server_with_other_facts_under_the_same_numbers_takes_the_backup_whole(): void
    {
        $this->sells($this->shop, '1');
        $file = $this->backup();
        DB::table('fabric_records')->update(['key' => 'z', 'live_key' => 'z']);
        DB::table('fabric_orders')->update(['key' => 'z']);
        $this->artisan('hub:import', ['file' => $file])->expectsOutputToContain('فحلّ محلّه ما فيها كلُّه')->assertExitCode(0);
        $this->assertSame([1, ['1']], [DB::table('fabric_records')->count(), DB::table('fabric_orders')->pluck('key')->all()]);
    }

    /** متجرٌ ناقض نفسَه: يُقال على الطلب نفسِه وفي شاشة المراجعة */
    public function test_a_source_that_said_two_things_is_shown(): void
    {
        $this->app->instance(NotesAConflict::class, $this->notes);
        foreach (['10', '20'] as $total) $this->sells($this->shop, '1', ['total' => $total], seen: '2026-05-05T10:00:00Z');
        $this->assertInstanceOf(Conflicts::class, $this->notes);
        $this->assertSame(1, DB::table('fabric_conflicts')->count());

        $page = $this->actingAs($this->owner)->get(route('sourcereview.record', ['dataset' => 'orders', 'source' => (string) $this->shop->id, 'key' => '1']))->assertOk()->getContent();
        $this->assertStringContainsString('قال المصدر شيئين مختلفين للحظة واحدة', $this->words($page));
        $desk = $this->get(route('sourcereview.index', ['company' => (string) $this->ours->id]))->assertOk()->getContent();
        $this->assertStringContainsString('قال مصدر شيئين مختلفين للحظة واحدة مرة واحدة', $this->words($desk));
    }

    /** مجدولةٌ لا عملَ لها ليست متأخّرة، وليلةٌ لم تكتمل ليست سليمة */
    public function test_a_night_that_did_not_finish_is_seen_and_one_with_nothing_to_do_is_not_late(): void
    {
        $job = static fn (): array => Health::scheduler()['data']['jobs']['fabric-reconcile'];
        $this->assertSame([Health::HEALTHY, true], [$job()['status'], $job()['idle']]);
        $this->sells($this->shop, '1');
        Health::beat('fabric-reconcile', 1, 'partial', 'لم يكتمل 1 في وقته');
        Health::beat('fabric-reconcile-new', 1);
        $this->assertSame([Health::DEGRADED, 'لم يكتمل 1 في وقته'], [$job()['status'], $job()['note']]);
    }
}
