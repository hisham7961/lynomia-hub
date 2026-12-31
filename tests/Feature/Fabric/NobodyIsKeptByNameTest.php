<?php

namespace Tests\Feature\Fabric;

use App\Models\Role;
use App\Models\User;
use App\Support\Fabric\BankWords;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Intake\Persons;
use App\Support\Security\KeyRotation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * الشخصُ بصمةٌ لا تصنعها إلا شركةٌ واحدة، مهما أرسل المصدر. وكلُّ شخصٍ ورقمٍ هنا مخترع.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Fabric/NobodyIsKeptByNameTest.php
 */
class NobodyIsKeptByNameTest extends TestCase
{
    use FabricWorld;

    private const NAME = 'Zubaida Inventson';

    private const EMAIL = 'zubaida.inventson@mail.example';

    private const PHONE = '+965 5000 7788';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 09:00:00');
        $this->openTheFabric();
    }

    public function test_one_person_is_one_in_a_company_however_written_and_somebody_else_in_the_next(): void
    {
        $this->assertSame($this->customer('A.Person@Mail.Example '), $this->customer('a.person@mail.example'));
        $persons = $this->app->make(Persons::class);
        $phone = fn (string $value): string => $persons->digest((string) $this->ours->id, 'phone', $value);
        $this->assertCount(1, array_unique(array_map($phone, ['+965 5000 7788', '0096550007788', '50007788', '965-5000-7788', '٥٠٠٠٧٧٨٨'])));
        $this->assertNotSame($this->customer(self::EMAIL), $this->customer(self::EMAIL, $this->theirs));
        $this->assertNotSame($phone('50007788'), $phone('50007789'));
        $this->assertMatchesRegularExpression('/^e[0-9a-f]{64}$/', $this->customer(self::EMAIL));
    }

    public function test_a_number_of_a_shop_is_somebody_only_in_that_shop(): void
    {
        $order = $this->order(values: ['customer' => $this->customer('1001')]);
        $this->takeIn($this->shop, 'orders', $order);
        $this->takeIn($this->other, 'orders', $order);
        $this->assertNotSame($this->fact($this->shop, 'orders', '1001')->customer, $this->fact($this->other, 'orders', '1001')->customer);
        $this->assertStringStartsWith('s', $this->fact($this->shop, 'orders', '1001')->customer);
        $this->assertTaken(['same' => 1], $this->takeIn($this->shop, 'orders', $order));

        // والعنوانُ الواحدُ عميلٌ واحدٌ في متجرَي الشركة
        $order = $this->order('1002', values: ['customer' => $this->customer(self::EMAIL)]);
        $this->takeIn($this->shop, 'orders', $order);
        $this->takeIn($this->other, 'orders', $order);
        $this->assertSame($this->fact($this->shop, 'orders', '1002')->customer, $this->fact($this->other, 'orders', '1002')->customer);
    }

    public function test_a_person_in_clear_is_turned_down(): void
    {
        foreach ([self::NAME, self::EMAIL, '50007788', str_repeat('a', 64)] as $clear) {
            $taken = $this->takeIn($this->shop, 'orders', $this->order(values: ['customer' => $clear]));
            $this->assertSame([['key' => '1001', 'why' => 'person_in_clear', 'field' => 'customer']], $taken->refused);
        }
    }

    /** صفحةٌ تضع شخصاً في كلِّ مكانٍ تجده */
    public function test_a_hostile_page_leaves_no_trace_of_a_person(): void
    {
        $note = 'Call '.self::PHONE.' or 50007788 or write to '.self::EMAIL;
        $page = [
            new Row('1', CarbonImmutable::parse('2026-03-02T10:00:00Z'), [
                'placed_at' => '2026-03-02T09:00:00Z', 'state' => 'cancelled', 'total' => '1', 'currency' => 'KWD', 'cancel_reason' => $note, 'coupon' => self::EMAIL, 'city' => self::PHONE, 'came_campaign' => 'mailto:'.self::EMAIL,
                'refs' => ['invoice' => self::EMAIL, self::EMAIL => '1'], 'customer_name' => self::NAME, 'billing_address' => ['name' => self::NAME, 'phone' => self::PHONE], 'note' => $note,
            ], ['order_lines' => [['key' => 'a', 'quantity' => 1, 'name' => 'Engraved for '.self::EMAIL, 'message' => self::NAME]]]),
            new Row(self::EMAIL, null, ['placed_at' => '2026-03-02T09:00:00Z', 'state' => 'placed', 'total' => '1']),
            new Row('3', null, ['placed_at' => self::NAME, 'state' => self::NAME, 'total' => self::PHONE]),
        ];
        $taken = $this->takeIn($this->shop, 'orders', $page);
        $this->takeIn($this->shop, 'search_days', new Row('q', null, ['on_day' => '2026-03-02', 'query' => 'who is 5000 7788', 'page' => '/find?mail='.self::EMAIL]));
        $this->takeIn($this->shop, 'work_items', new Row('w', null, ['project_key' => 'p', 'kind' => 'issue', 'state' => 'open', 'made_at' => '2026-03-02T09:00:00Z', 'title' => $note, 'labels' => [self::EMAIL, 'urgent']]));
        $this->assertSame(1, $taken->fresh);

        $all = json_encode($taken->refused, JSON_THROW_ON_ERROR) . $this->everything();

        foreach ([self::NAME, 'Zubaida', 'zubaida', 'inventson', '7788', '50007788'] as $trace) {
            $this->assertStringNotContainsString($trace, $all);
        }

        $this->assertStringContainsString('urgent', $all);
        $this->assertStringContainsString('Engraved for', $all);
    }

    public function test_no_column_of_the_facts_is_made_for_a_person(): void
    {
        foreach ([...$this->tables(), 'fabric_person_keys', 'fabric_keep_rules'] as $table) {
            $this->assertSame([], preg_grep('/(?:^|_)(?:email|e_mail|phone|mobile|address|street|recipient|buyer|customer_name|person_name|first_name|last_name|message|note|ip|payload|raw)(?:_|$)/', Schema::getColumnListing($table)), $table);
        }

        foreach (Datasets::all() as $set) {
            foreach ([$set, ...array_values($set->children)] as $one) {
                $this->assertSame([], preg_grep('/email|phone|address|^note|^message|recipient/', array_keys($one->fields)), $one->key);
            }
        }
    }

    public function test_the_text_of_a_bank_is_sealed_and_opened_with_a_right_of_its_own(): void
    {
        $text = 'TRF FROM INVENTED TRADING CO';
        $row = static fn (string $about): Row => new Row('m1', null, ['state' => 'booked', 'booked_on' => '2026-03-02', 'amount' => '30', 'kind' => 'transfer', 'about' => $about]);
        $this->takeIn($this->shop, 'movements', $row($text));
        $this->assertTaken(['same' => 1], $this->takeIn($this->shop, 'movements', $row($text)));
        $this->assertStringNotContainsString('INVENTED TRADING', $this->everything());
        $id = $this->fact($this->shop, 'movements', 'm1')->id;

        $this->assertSame([$id => $text], BankWords::of('movements', [$id], $this->owner));
        $reader = fn (array $banks, array $companies = []): User => User::create(['name' => 'قارئ', 'email' => Str::random(8) . '@example.test', 'password' => 'Secret!2026x', 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies,
            'role_id' => Role::create(['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => ['fin' => ['v' => 1, 'fieldsec' => 1], 'banks' => $banks]])->id]);
        $this->assertSame([$id => $text], BankWords::of('movements', [$id], $reader(['v' => 1, 'fieldsec' => 1])));
        // من لا يرى رقمَ الحساب، ومن لا يرى البنوك، ومن شركةٍ أخرى، ومن لا أحد
        $this->assertSame([], BankWords::of('movements', [$id], $reader(['v' => 1])));
        $this->assertSame([], BankWords::of('movements', [$id], $reader([])));
        $this->assertSame([], BankWords::of('movements', [$id], $reader(['v' => 1, 'fieldsec' => 1], [(string) $this->theirs->id])));
        $this->assertSame([], BankWords::of('movements', [$id], null));
        $this->assertSame([], BankWords::of('orders', [$id], $this->owner));
    }

    public function test_with_another_key_of_the_platform_a_customer_stays_who_they_were(): void
    {
        $order = fn (): Row => $this->order(values: ['customer' => $this->customer(self::EMAIL)]);
        $this->takeIn($this->shop, 'orders', $order());
        $this->takeIn($this->shop, 'movements', new Row('m1', null, ['state' => 'booked', 'booked_on' => '2026-03-02', 'amount' => '30', 'kind' => 'transfer', 'about' => 'Invented text']));
        $before = $this->customer(self::EMAIL);

        $old = config('app.key');
        config(['app.previous_keys' => [$old], 'app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
        (new KeyRotation)->run(true);
        // ثم يُنزع السابق
        config(['app.previous_keys' => []]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
        $this->app->forgetInstance(Persons::class);

        $this->assertSame($before, $this->customer(self::EMAIL));
        $this->assertTaken(['same' => 1], $this->takeIn($this->shop, 'orders', $order()));
        $id = $this->fact($this->shop, 'movements', 'm1')->id;
        $this->assertSame([$id => 'Invented text'], BankWords::of('movements', [$id], $this->owner));
    }

    /** @return list<string> */
    private function tables(): array
    {
        $tables = ['fabric_records'];
        foreach (Datasets::all() as $set) array_push($tables, $set->table(), ...array_values(array_map(static fn ($part): string => $part->table(), $set->children)));

        return $tables;
    }

    /** كلُّ ما في الجداول، بلا المعرّفات والبصمات: قد يقع فيها أيُّ رقمٍ قصيرٍ صدفة */
    private function everything(): string
    {
        $all = json_encode(array_map(static fn (string $table): array => DB::table($table)->get()->all(), $this->tables()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return (string) preg_replace('/[0-9a-f]{64}/', 'DIGEST', self::withoutOpaqueIds(stripslashes($all)));
    }

    public function test_a_dash_a_nought_or_a_word_for_nobody_is_nobody(): void
    {
        $persons = $this->app->make(Persons::class);
        $id = (string) $this->ours->id;

        foreach (['phone' => ['n/a', '-', '0', '000', 'none', '12345', '0000000', '+965', 'لا يوجد'], 'email' => ['', '-', '@', 'none', 'a@b', 'n/a'], 'account' => ['', '-', '0000', 'n/a'], 'number' => ['0', '-', 'Guest', 'زائر'], 'customer' => ['0', 'N/A', '--', '@']] as $kind => $values) {
            foreach ($values as $value) {
                $this->assertNull($persons->digest($id, $kind, $value), "{$kind} {$value}");
            }
        }

    }

    public function test_a_telephone_number_is_the_same_with_the_nought_that_is_dialled_only_at_home(): void
    {
        $persons = $this->app->make(Persons::class);
        $all = array_map(fn (string $value): ?string => $persons->digest((string) $this->ours->id, 'phone', $value), ['+966 0 55 123 4567', '+966 55 123 4567', '00966551234567', '٠٠٩٦٦٥٥١٢٣٤٥٦٧']);
        $this->assertCount(1, array_unique($all));
        $this->assertSame('t', $all[0][0]);
    }

    public function test_somebody_is_taken_out_however_the_address_or_the_number_is_written(): void
    {
        $account = 'KW81CBKU0000000000001234560101';
        $this->takeIn($this->shop, 'search_days', new Row('q', null, ['on_day' => '2026-03-02', 'page' => '/thanks?email=zubaida%40mail.example&tel=%2B96550007788&n=zubaida＠mail.example&t=0096550007788&w=%2540x']));
        $this->takeIn($this->shop, 'orders', $this->order('1', values: ['city' => '00965 5000 7788', 'came_campaign' => '%2B965%205000%207788', 'cancel_reason' => 'Return it to '.$account, 'refs' => ['call' => '00965 5000 7788', 'parcel' => '0096512345678X']]));
        $this->takeIn($this->shop, 'payouts', new Row('p', null, ['state' => 'paid', 'made_on' => '2026-03-02', 'amount' => '5', 'account_hint' => $account, 'reference' => 'To '.$account]));
        $this->takeIn($this->shop, 'payouts', new Row('q', null, ['state' => 'paid', 'made_on' => '2026-03-02', 'amount' => '5', 'account_hint' => '•••• 0101']));
        $this->takeIn($this->shop, 'freights', new Row('f', null, ['mode' => 'sea', 'state' => 'planned', 'booked_on' => '2026-03-02', 'declaration' => '2026-1234567890']));

        $all = $this->everything();

        foreach (['zubaida', '7788', 'CBKU', 'cbku', '1234567890'] as $trace) {
            $this->assertStringNotContainsString($trace, $all);
        }

        $this->assertSame(['0101', '0101', '567890'], [$this->fact($this->shop, 'payouts', 'p')->account_hint, trim($this->fact($this->shop, 'payouts', 'q')->account_hint, '_'), $this->fact($this->shop, 'freights', 'f')->declaration]);
        $this->assertStringContainsString('0096512345678X', $all);
    }

    public function test_a_number_somebody_is_reached_by_is_no_number_of_a_thing(): void
    {
        $event = static fn (string $key, string $of): Row => new Row($key, null, ['process' => 'chat', 'case_key' => $of, 'activity' => 'asked', 'at' => '2026-03-02T09:00:00Z']);

        foreach (['+96550007788', 'zubaida%40mail.example', '00965 5000 7788', 'chat|+965 5000 7788'] as $said) {
            $this->assertSame([['key' => null, 'why' => 'key_not_usable', 'field' => 'key']], $this->takeIn($this->shop, 'case_events', $event($said, '1'))->refused);
            $this->assertSame([['key' => '1', 'why' => 'key_not_usable', 'field' => 'case_key']], $this->takeIn($this->shop, 'case_events', $event('1', $said))->refused);
        }

        $this->assertSame([], $this->takeIn($this->shop, 'case_events', $event('0096512345678', 'A+1'))->refused);
    }
}
