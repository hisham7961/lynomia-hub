<?php

namespace Tests\Feature\Books;

use App\Models\User;
use App\Support\Mobile\MobileOpenApi;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** أرقامُ الشاشة نفسُها من الهاتف، وبالباب نفسِه */
class MobileBooksTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private const B = '/api/mobile/v1/ops/books';

    private function as(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    private function mq(array $x = []): string
    {
        return '?' . http_build_query($x + ['company' => $this->co->id, 'period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31', 'span' => 'month']);
    }

    public function test_the_same_figures_and_their_lines(): void
    {
        $this->story();
        $this->partner(7, 'شركة النور');
        $this->payment('2026-05-15', '300');
        $h = $this->as($this->reader([$this->co->id], $this->booksMatrix(cash: true)));
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.books', true);
        $d = $h->getJson(self::B . $this->mq())->assertOk()->json('data');
        $this->assertSame(['450.150', '700.250', '400.100', '1850.000', '300.000'], [$d['profit']['figures']['net'], $d['receivable']['total'], $d['payable']['total'], $d['cash']['total'], $d['receipts']['current']]);
        $this->assertSame('شركة النور', $d['receivable']['top'][0]['name']);
        $this->assertArrayNotHasKey('lines', $d['profit']);

        foreach (['profit', 'balance', 'trial', 'cashflow'] as $k) {
            $s = $h->getJson(self::B . "/statement/{$k}" . $this->mq())->assertOk()->json('data.statement');
            $open = collect($s['lines'])->pluck('open')->filter()->first();
            $h->getJson(self::B . '/lines?' . http_build_query(['company' => $this->co->id] + $open))->assertOk()->assertJson(fn ($j) => $j->where('data.count', fn ($n) => $n > 0)->etc());
        }
        $a = $h->getJson(self::B . '/aging' . $this->mq(['side' => 'receivable']))->assertOk()->json('data');
        $this->assertSame(['parties', 1], [$a['by'], $a['count']]);
        $h->getJson(self::B . '/aging' . $this->mq(['party' => $a['items'][0]['key']]))->assertOk()->assertJsonPath('data.by', 'documents');
        $h->getJson(self::B . '/receipts' . $this->mq())->assertOk()->assertJsonPath('data.count', 1);
        foreach (['/statement/x' . $this->mq(), '/lines' . $this->mq(['to' => '2026-05-31']), '/lines?to=x&section=income', '/aging' . $this->mq(['bucket' => 'x'])] as $bad) $h->getJson(self::B . $bad)->assertNotFound();
        $h->getJson(self::B . '?company[]=x&period[]=y')->assertOk();
    }

    public function test_the_door_and_the_names(): void
    {
        $this->story();
        $this->partner(7, 'عميلٌ سرّيّ');
        $other = $this->company('شركة باء');
        $src = $this->source($other, 'KWD');
        $this->booksOn($other, $src, '2026-06-15 06:00:00');
        $paths = ['', '/statement/profit', '/aging', '/receipts'];

        $h = $this->as($this->reader([$other->id], $this->booksMatrix()));
        foreach ($paths as $p) $h->getJson(self::B . $p . $this->mq())->assertNotFound();
        $h->getJson(self::B . '/lines' . $this->mq(['section' => 'income']))->assertNotFound();

        $h = $this->as($this->reader([$this->co->id], ['entries' => []] + $this->booksMatrix()));
        foreach ($paths as $p) $h->getJson(self::B . $p . $this->mq())->assertForbidden();
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.books', false);

        $h = $this->as($this->reader([$this->co->id], $this->booksMatrix(false)));
        foreach ([...$paths, '/lines'] as $p) {
            $json = json_encode($h->getJson(self::B . $p . $this->mq($p === '/lines' ? ['section' => 'income'] : []))->assertOk()->json(), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('سرّيّ', $json, $p);
        }
        $h->getJson(self::B . '/aging' . $this->mq(['party' => $this->src->id . ':7']))->assertNotFound();
    }

    public function test_every_route_is_described(): void
    {
        $paths = MobileOpenApi::spec()['paths'];
        foreach (['', '/statement/{kind}', '/aging', '/lines', '/receipts'] as $p) $this->assertNotEmpty(collect($paths)->filter(fn ($v, $k) => str_ends_with($k, '/ops/books' . $p))->all(), $p);
    }
}
