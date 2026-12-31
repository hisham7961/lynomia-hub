<?php

namespace Tests\Feature\Fabric;

use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\Intake\Broken;
use App\Support\Fabric\Intake\Persons;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * ما يمكن أن يقوله مصدرٌ، والجداولُ التي يُحفظ فيها، والكلماتُ التي يُسمّى بها: شيءٌ واحد.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Fabric/EveryDatasetHasItsTableTest.php. وليس هنا اختبارُ
 * قيود الكلمات في القاعدة ولا نماذجُ الأنواع: لا هذه ولا تلك في Hub، والكاتبُ الواحدُ يحرسه `FabricWritesTest`.
 */
class EveryDatasetHasItsTableTest extends TestCase
{
    use FabricWorld;

    private const COMMON = ['id' => 'bigint', 'company_id' => 'char(36)', 'connect_source_id' => 'char(36)', 'key' => 'varchar(191)', 'revision' => 'int', 'fabric_record_id' => 'bigint', 'seen_at' => 'datetime(6)', 'taken_at' => 'datetime(6)', 'gone_at' => 'datetime(6)', 'on_day' => 'date'];

    private const PART = ['id' => 'bigint', 'company_id' => 'char(36)', 'connect_source_id' => 'char(36)', 'parent_id' => 'bigint', 'key' => 'varchar(191)'];

    private const TYPES = [
        'text' => 'varchar(500)', 'code' => 'varchar(120)', 'key' => 'varchar(191)', 'country' => 'char(2)', 'currency' => 'char(3)', 'money' => 'decimal(20,6)', 'rate' => 'decimal(24,12)', 'quantity' => 'decimal(18,4)',
        'decimal' => 'decimal(24,8)', 'integer' => 'bigint', 'flag' => 'tinyint(1)', 'moment' => 'datetime(6)', 'day' => 'date', 'one_of' => 'varchar(24)', 'person' => 'varchar(72)', 'private' => 'text', 'list' => 'json', 'map' => 'json',
    ];

    public function test_every_field_is_a_column_of_its_kind_and_every_column_a_field(): void
    {
        $tables = [];
        foreach ($this->sets() as [$set, $isPart]) {
            $asked = ($isPart ? self::PART : self::COMMON) + array_map(static fn (Field $field): string => self::TYPES[$field->type], $set->fields);
            $needed = array_values(array_unique(array_diff([...array_keys($isPart ? self::PART : self::COMMON), ...$set->required()], ['gone_at'])));
            $there = $holds = [];
            foreach (Schema::getColumns($set->table()) as $column) {
                // MariaDB تكتب عرضَ العدد وتسمّي JSON نصّاً طويلاً، وMySQL 8 لا
                $there[$column['name']] = strtr((string) preg_replace('/^(bigint|int)(\(\d+\))?( unsigned)?$/', '$1', $column['type']), ['longtext' => 'json']);
                if (! $column['nullable']) $holds[] = $column['name'];
            }
            // SQLite لا تحمل الطولَ ولا الدقّة: الأسماءُ وحدها
            if (DB::getDriverName() === 'mysql') $this->assertEquals($asked, $there, $set->key);
            else $this->assertEqualsCanonicalizing(array_keys($asked), array_keys($there), $set->key);
            $this->assertSame([], [...array_diff($needed, $holds), ...array_diff($holds, $needed)], $set->key);
            $tables[] = $set->table();
        }
        $this->assertCount(41, $tables);
    }

    /** مفتاحُ المصدر حسّاسٌ لحالة الأحرف حيث كان، وكلُّ حقيقةٍ وتابعٍ مرّةً واحدة */
    public function test_a_key_is_exact_and_stands_once(): void
    {
        foreach ($this->sets() as [$set, $isPart]) {
            $unique = array_filter(Schema::getIndexes($set->table()), static fn (array $index): bool => $index['unique'] && ! $index['primary']);
            $this->assertSame([$isPart ? ['parent_id', 'key'] : ['connect_source_id', 'key']], array_values(array_column($unique, 'columns')), $set->key);
            if (DB::getDriverName() !== 'mysql') continue;
            foreach (Schema::getColumns($set->table()) as $column) if ($column['name'] === 'key' || ($set->fields[$column['name']] ?? null)?->type === 'key') $this->assertSame('utf8mb4_bin', $column['collation'], "{$set->key}.{$column['name']}");
        }
    }

    public function test_every_dataset_field_word_and_reason_is_said_in_arabic(): void
    {
        $words = require resource_path('data/fabric_words.php');
        $sets = array_column($this->sets(), 0);
        $this->assertEqualsCanonicalizing(array_map(static fn (Dataset $set): string => $set->key, $sets), array_keys($words['datasets']));
        $this->assertEqualsCanonicalizing(array_keys(array_merge(...array_map(static fn (Dataset $set): array => $set->fields, $sets))), array_keys($words['fields']));
        $said = [];
        foreach ($sets as $set) foreach ($set->fields as $field) $said = [...$said, ...$field->words];
        $this->assertEqualsCanonicalizing(array_values(array_unique($said)), array_keys($words['words']));
        $this->assertEqualsCanonicalizing(Broken::REASONS, array_keys($words['refused']));
        foreach ($words['of'] as $set => $fields) foreach ($fields as $field => $its) $this->assertSame([], array_diff(array_keys($its), (Datasets::all()[$set] ?? Datasets::part($set))->fields[$field]->words));
        $this->assertSame(['طلبات المتجر', 'الإجمالي', 'جديد', 'لم يعد معروضا', 'عملة المبلغ غير معروفة.'], [Words::dataset('orders'), Words::field('total'), Words::word('orders', 'state', 'placed'), Words::word('listings', 'state', 'ended'), Words::refused('currency_unknown')]);
    }

    /** كلُّ نوعٍ بكلِّ حقلٍ له يدخل ويعود كما قيل ويقوم هناك بتوابعه كلِّها */
    public function test_a_row_with_everything_a_dataset_can_hold_goes_in_and_comes_back(): void
    {
        $this->travelTo('2026-03-10 09:00:00');
        $this->openTheFabric();
        foreach (Datasets::all() as $set) {
            $this->assertLessThanOrEqual(1, count(array_filter($set->fields, static fn (Field $field): bool => $field->isAboutAPerson())), $set->key);
            $row = new Row('full', CarbonImmutable::parse('2026-03-02T10:00:00Z'), $this->filled($set), array_map(fn (Dataset $part): array => [['key' => 'one'] + $this->filled($part)], $set->children));
            $this->assertSame([], $this->takeIn($this->shop, $set->key, $row, Taking::FULL)->refused, $set->key);
            $this->assertTaken(['same' => 1], $this->takeIn($this->shop, $set->key, $row, Taking::FULL));

            $fact = $this->fact($this->shop, $set->key, 'full');
            foreach ($set->fields as $name => $field) $this->assertBack($field, $fact->{$name}, "{$set->key}.{$name}");
            foreach ($set->children as $part) {
                [$one] = $this->parts($part->key);
                $this->assertSame([$fact->id, (string) $this->shop->id], [$one->parent_id, $one->connect_source_id]);
                foreach ($part->fields as $name => $field) $this->assertBack($field, $one->{$name}, "{$part->key}.{$name}");
            }

            $least = new Row('least', null, array_intersect_key($this->filled($set), array_flip($set->required())));
            $this->assertSame([], $this->takeIn($this->shop, $set->key, $least)->refused, $set->key . ' لا يُقال بما يطلبه وحده');
        }
    }

    private function assertBack(Field $field, mixed $value, string $where): void
    {
        $told = match ($field->type) {
            'money' => '1.250000', 'rate' => '1.250000000000', 'quantity' => '1.2500', 'decimal' => '1.25000000', 'moment' => '2026-03-02 10:00:00.000000', 'day' => '2026-03-02',
            'private', 'person' => null, 'list' => ['one', 'two'], 'map' => ['one' => '1'], default => $this->told($field),
        };
        if ($told === null) $this->assertNotNull($value, $where);
        else $this->assertEquals($told, is_array($told) ? json_decode((string) $value, true) : $value, $where);
    }

    private function told(Field $field): mixed
    {
        return match ($field->type) {
            'text' => 'كلامٌ مخترع', 'code' => 'ab12', 'key' => '77', 'country' => 'KW', 'currency' => 'KWD', 'money', 'rate', 'quantity', 'decimal' => '1.25', 'integer' => 3, 'flag' => false,
            'moment' => '2026-03-02T10:00:00Z', 'day' => '2026-03-02', 'one_of' => $field->words[0], 'person' => $this->app->make(Persons::class)->digest((string) $this->ours->id, 'customer', 'someone@invented.example'),
            'private' => 'حوالةٌ مخترعة', 'list' => ['one', 'two'], 'map' => ['one' => '1'],
        };
    }

    /** @return array<string, mixed> */
    private function filled(Dataset $set): array
    {
        return array_map(fn (Field $field): mixed => $this->told($field), $set->fields);
    }

    /** @return list<array{0: Dataset, 1: bool}> */
    private function sets(): array
    {
        $all = [];
        foreach (Datasets::all() as $set) array_push($all, [$set, false], ...array_map(static fn (Dataset $part): array => [$part, true], array_values($set->children)));

        return $all;
    }
}
