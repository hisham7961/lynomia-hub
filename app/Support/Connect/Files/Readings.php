<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Bank\Account;
use App\Support\Connect\Files\Bank\Statements;
use App\Support\Connect\Files\Shapes\Cells;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Files\Shapes\Shaper;
use App\Support\Connect\Files\Shapes\Sides;
use App\Support\Fabric\Intake\Persons;
use Carbon\CarbonImmutable;

/**
 * يقرأ الملفَّ المفتوحَ لاستيرادٍ بالطريقة نفسِها كلَّ مرّة: حين يُنظر فيه، وحين يُعرض، وحين يُدخَل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Readings.php
 */
final readonly class Readings
{
    public function __construct(private Persons $persons, private Stands $stands) {}

    /**
     * @param  ?array{headings_at: ?int, sheet: ?int, sides?: ?array<string, mixed>, stretch?: ?array<string, mixed>}  $at  أين يقف الجدول. وحيث لا يُقال فحيث وُجد حين نُظر في الملفّ
     */
    public function of(ConnectImport $import, ConnectSource $source, string $path, ?Shape $shape, ?array $at = null): Reading
    {
        $company = (string) $source->company_id;
        $zone = $source->zone ?: 'UTC';
        $person = fn (string $said): ?string => $this->persons->digest($company, 'customer', $said);
        $told = $import->told;

        if ($shape === null) {
            $reader = Format::reader($import->format);
            $statements = new Statements(static fn (): iterable => $reader->rows($path), fn (string $number): string => Account::digest($this->persons, $company, $number), $zone, $source->currency, $person,
                fn (array $asked): array => $this->stands->movementsOf($source, $asked), (new Touching($source, $import, $this->stands))->takenBy(...));

            return Reading::ofStatements(new Numbered($source, $this->stands), $statements, is_string($told['account'] ?? null) ? $told['account'] : null);
        }

        $given = array_filter(is_array($told['given'] ?? null) ? $told['given'] : [], is_string(...));
        $cells = new Cells($shape->days, $shape->amounts, $shape->zone ?? $zone, $person, $zone);
        $madeAt = $this->madeAt($import, $zone, $shape);

        // ما قالته أرصدةُ الجدول عن أيّامه حين نُظر فيه: ما قاله كشفٌ ينتهي حيث يبدأ ليس منه
        $its = ($at ?? $import->found)['stretch'] ?? null;
        $touching = new Touching($source, $import, $this->stands);
        [$taken, $doubted] = is_array($its) ? [$touching->takenBy($its, [$its]), $touching->doubtedOf($its)] : [[], []];

        return Reading::ofTable(new Numbered($source, $this->stands, $taken, $doubted), static fn (): iterable => Format::reader($import->format, $at ?? $import->found)->rows($path),
            static fn (): Shaper => new Shaper($shape, $cells, $given, $source->currency, $madeAt, Sides::isBack(($at ?? $import->found)['sides'] ?? null)));
    }

    /**
     * اللحظةُ التي يصحّ فيها جدولُ حركات: نهايةُ آخر أيّامه بقدر ما يُعرف. فجدولُ الشهر الماضي الذي يُحضَر اليومَ لا يقول
     * أحدثَ ممّا يقوله جدولُ هذا الشهر. وغيرُه من الجداول لا يقول متى صُنع.
     */
    private function madeAt(ConnectImport $import, string $zone, Shape $shape): ?CarbonImmutable
    {
        return $shape->dataset !== 'movements' || $import->covers_to === null ? null
            : CarbonImmutable::parse($import->covers_to->toDateString(), $zone)->endOfDay()->startOfSecond()->utc()->min(CarbonImmutable::now('UTC'));
    }

    /** @return list<string> حسابُ المصدر ببصماته: صيغةٌ تكتبه ببلده وأخرى بلاه */
    public function accountsOf(ConnectSource $source): array
    {
        return array_values(ConnectImport::query()->where('connect_source_id', $source->id)->where('state', ConnectImport::TAKEN)->whereNotNull('account_digest')->distinct()->pluck('account_digest')->all());
    }
}
