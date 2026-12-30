<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Models\Role;
use App\Models\User;
use App\Support\Fabric\Contracts\Contradiction;
use App\Support\Fabric\Contracts\FactChange;
use App\Support\Fabric\Contracts\NotesAConflict;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\Contracts\TellsWhatHappened;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Intake\Persons;
use App\Support\Platform\CompanyFeatures;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * مصادرُ مخترعةٌ لشركتين وصفوفٌ لها: `$shop` لنا، و`$other` ثانٍ لنا، و`$strange` للشركة الأخرى.
 * وما تُخبر به الحقائقُ غيرَها يُحفظ في `$heard` و`$clashes`.
 */
trait FabricWorld
{
    protected Company $ours;

    protected Company $theirs;

    protected ConnectSource $shop;

    protected ConnectSource $other;

    protected ConnectSource $strange;

    /** @var \ArrayObject<int, FactChange> */
    protected \ArrayObject $heard;

    /** @var \ArrayObject<int, Contradiction> */
    protected \ArrayObject $clashes;

    protected function openTheFabric(): void
    {
        $this->seedCore();
        $this->ours = Company::create(['name_ar' => 'شركتنا المخترعة', 'country' => 'الكويت']);
        $this->theirs = Company::create(['name_ar' => 'الشركة الأخرى', 'country' => 'السعودية']);
        foreach ([$this->ours, $this->theirs] as $company) CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $company->id, true, 'تجربة');
        [$this->heard, $this->clashes] = [new \ArrayObject, new \ArrayObject];
        $listens = new class($this->heard, $this->clashes) implements NotesAConflict, TellsWhatHappened
        {
            public function __construct(private \ArrayObject $heard, private \ArrayObject $clashes) {}

            public function tell(array $changes): void
            {
                foreach ($changes as $change) $this->heard->append($change);
            }

            public function note(Contradiction $contradiction): void
            {
                $this->clashes->append($contradiction);
            }
        };
        $this->app->instance(TellsWhatHappened::class, $listens);
        $this->app->instance(NotesAConflict::class, $listens);
        $this->shop = $this->sourceOf($this->ours, 'shop');
        $this->other = $this->sourceOf($this->ours, 'other');
        $this->strange = $this->sourceOf($this->theirs, 'shop');
    }

    /** @param array<string, mixed> $as */
    protected function sourceOf(Company $company, string $key, array $as = []): ConnectSource
    {
        $account = ConnectAccount::query()->create(['company_id' => $company->id, 'provider' => 'invented', 'name' => 'حساب مخترع', 'state' => ConnectAccount::ACTIVE]);

        return ConnectSource::query()->create($as + [
            'company_id' => $company->id, 'connect_account_id' => $account->id, 'held_by' => $company->id, 'kind' => 'store', 'name' => 'متجر مخترع',
            'source_key' => $key, 'live_key' => $key, 'currency' => 'KWD', 'state' => ConnectSource::GIVEN, 'given_at' => now(),
        ]);
    }

    /**
     * حسابٌ بدورٍ يرى هذه الوحدات، في هذه الشركات (فارغةً = كلُّها).
     *
     * @param  list<string>  $modules
     * @param  list<Company>  $companies
     * @param  array<string, mixed>  $role
     */
    protected function reader(array $modules = ['fin'], array $companies = [], array $role = []): User
    {
        $its = Role::create($role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => array_fill_keys($modules, ['v' => 1, 'fieldsec' => 1])]);

        return User::create(['name' => 'قارئ', 'email' => Str::random(8) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $its->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => array_map(static fn (Company $one): string => (string) $one->id, $companies)]);
    }

    /** @param Row|list<Row> $rows */
    protected function takeIn(ConnectSource $source, string $dataset, Row|array $rows, string $mode = Taking::INCREMENTAL, ?Span $whole = null): Taken
    {
        return $this->app->make(TakesFactsIn::class)->take(SourceScope::of($source), $dataset, is_array($rows) ? $rows : [$rows], new Taking($mode, 'invented', 1, whole: $whole));
    }

    /**
     * طلبٌ بـ12.500: عشرةٌ بضاعةٌ واثنان ونصفٌ توصيل.
     *
     * @param  array<string, mixed>  $values
     * @param  ?array<string, mixed>  $children
     */
    protected function order(string $key = '1001', ?string $seen = '2026-03-02T10:00:00Z', array $values = [], ?array $children = null): Row
    {
        return new Row($key, $seen === null ? null : CarbonImmutable::parse($seen), [
            'number' => '1001', 'placed_at' => '2026-03-02T09:00:00Z', 'state' => 'placed', 'currency' => 'KWD', 'goods' => '10', 'shipping' => '2.500', 'total' => '12.500', ...$values,
        ], $children ?? ['order_lines' => [['key' => 'a', 'sku' => 'ABC', 'quantity' => 2, 'unit_price' => '5', 'total' => '10']]]);
    }

    protected function gone(string $key, ?string $seen = null): Row
    {
        return new Row($key, $seen === null ? null : CarbonImmutable::parse($seen), [], isGone: true);
    }

    protected function days(string $from, string $to): Span
    {
        return new Span(CarbonImmutable::parse($from), CarbonImmutable::parse($to));
    }

    protected function customer(string $value, ?Company $of = null): string
    {
        return (string) $this->app->make(Persons::class)->digest((string) ($of ?? $this->ours)->id, 'customer', $value);
    }

    /** الصفُّ كما يقرؤه المحرّكان سواءً: SQLite تعيد المبلغَ كسراً والعلمَ عدداً */
    protected function fact(ConnectSource $source, string $dataset, string $key): ?object
    {
        $row = DB::table('fabric_' . $dataset)->where('company_id', $source->company_id)->where('connect_source_id', $source->id)->where('key', $key)->first();

        return $row === null ? null : self::alike(Datasets::get($dataset), $row);
    }

    /** @return list<object> */
    protected function parts(string $part, ?Company $of = null): array
    {
        return DB::table('fabric_' . $part)->where('company_id', ($of ?? $this->ours)->id)->orderBy('key')->get()->map(static fn (object $row): object => self::alike(Datasets::part($part), $row))->all();
    }

    protected static function alike(Dataset $set, object $row): object
    {
        $scales = ['money' => 6, 'rate' => 12, 'quantity' => 4, 'decimal' => 8];
        foreach ($set->fields as $name => $field) {
            if (! isset($row->{$name})) continue;
            if (isset($scales[$field->type])) $row->{$name} = self::amount($row->{$name}, $scales[$field->type]);
            if ($field->type === 'flag') $row->{$name} = (bool) $row->{$name};
        }
        foreach (['id', 'revision', 'fabric_record_id', 'parent_id'] as $name) if (isset($row->{$name})) $row->{$name} = (int) $row->{$name};

        return $row;
    }

    /** المبلغُ نصّاً بخاناتٍ ثابتة */
    protected static function amount(mixed $value, int $places = 6): string
    {
        return (string) BigDecimal::of((string) $value)->toScale($places, RoundingMode::HALF_UP);
    }

    /** @return list<array{int, bool}> كلُّ حالةٍ لشيء: رقمُها، وأقائمةٌ هي */
    protected function states(ConnectSource $source, string $dataset, string $key): array
    {
        return DB::table('fabric_records')->where('company_id', $source->company_id)->where('connect_source_id', $source->id)->where('dataset', $dataset)->where('key', $key)
            ->orderBy('revision')->get()->map(static fn (object $record): array => [(int) $record->revision, $record->live_key !== null])->all();
    }

    /** @param array<string, int> $counts */
    protected function assertTaken(array $counts, Taken $taken): void
    {
        $this->assertEquals($counts + ['fresh' => 0, 'changed' => 0, 'same' => 0, 'older' => 0, 'gone' => 0],
            ['fresh' => $taken->fresh, 'changed' => $taken->changed, 'same' => $taken->same, 'older' => $taken->older, 'gone' => $taken->gone], (string) json_encode($taken->refused));
    }
}
