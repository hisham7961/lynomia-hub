<?php

namespace Tests\Feature\Review21;

use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** اسمُ العميل يُحجب عمّن لا يرى العملاء، وسببُ القرار فيه نصٌّ كتبه شخص */
final class WhoReadsTheReasonTest extends TestCase
{
    use FabricWorld, ReadsAPage, ThingsOfTheWorld;

    public function test_سبب_قرار_في_عميل_يعرض_لمن_حجب_عنه_اسم_العميل(): void
    {
        $this->travelTo('2026-03-10 09:00:00');
        $this->openTheFabric();
        $books = $this->booksOf($this->ours);
        [$noor, $sami] = [$this->partner($books, 'نور المخترعة'), $this->partner($books, 'سامي المخترع')];
        foreach ([['101', 'noor@customer.example', $noor], ['102', 'noor@customer.example', $noor], ['103', 'sami@customer.example', $sami]] as [$key, $who, $partner]) {
            $this->sells($this->shop, $key, ['customer' => $this->customer($who)]);
            $this->booked($books, $key, '12.5', ['partner_odoo_id' => $partner]);
        }
        $this->look($this->ours, 'order');
        $this->look($this->ours, 'customer');
        $thing = $this->thing($this->thingOf($this->ours, 'customer', $books, (string) $noor));
        $link = DB::table('fabric_entity_links')->where('company_id', $this->ours->id)->where('kind', 'customer')->where('key', (string) $noor)->whereNotNull('live_key')->value('id');
        $this->things()->split($thing, [(int) $link], $this->decides((int) $thing->id, 'نور المخترعة تشتري لغيرها'));

        $page = $this->actingAs($this->reader(['fin'], [$this->ours]))->get(route('sourcereview.index', ['company' => (string) $this->ours->id, 'tab' => 'decided']))->assertOk()->getContent();
        $this->assertStringContainsString('أسماء عملاء أودو لا تظهر لدورك', $this->words($page));
        $this->assertFalse(str_contains($this->words($page), 'نور المخترعة'));
    }
}
