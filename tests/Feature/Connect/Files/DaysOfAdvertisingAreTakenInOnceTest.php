<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\TestCase;

/**
 * تقريرُ إعلانٍ أو زياراتٍ يحضره شخص: يُفهم بلا كلمةٍ من أحد، واليومُ فيه يقف مرّةً مهما أُحضر. وكلُّ ما هنا مخترع.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Connect/{WhatAdvertisingSaysTest,WhatAdvertisingToldIsCountedOnceTest}.php
 */
class DaysOfAdvertisingAreTakenInOnceTest extends TestCase
{
    use FilesWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        $this->openTheFiles();
    }

    #[Test]
    public function the_report_of_an_account_is_read_from_a_file(): void
    {
        $source = $this->ads();
        $import = $this->bring($source, 'report.csv', "Date,Campaign name,Country,Cost,Impressions,Clicks,Complete payment,Purchase value,Email\n2026-12-21,Winter,KW,12.500,4100,96,3,41.250,somebody@invented.example\n2026-12-22,Winter,KW,9.250,3000,70,0,0,\n2026-12-22,Oud,SA,1.000,90,2,,,\n");
        self::assertSame('ad_report', $import->kind);
        $this->takeFile($this->readAsProposed($import, ['amounts' => 'point']));

        self::assertSame(
            [['2026-12-21', 'Winter', '12.500000', 4100, 96, 'KWD'], ['2026-12-22', 'Winter', '9.250000', 3000, 70, 'KWD'], ['2026-12-22', 'Oud', '1.000000', 90, 2, 'KWD']],
            array_map(static fn (object $one): array => [substr((string) $one->on_day, 0, 10), $one->campaign_key, $one->spend, (int) $one->shown, (int) $one->clicks, $one->currency], $this->standing($source, 'ad_days')),
        );
        self::assertStringNotContainsString('somebody@', (string) json_encode([$this->standing($source, 'ad_days'), DB::table('connect_import_rows')->get(), $import->refresh()->found]));
        self::assertSame([['purchase', 3.0, 41.25], ['purchase', 0.0, 0.0]], $this->claims());
    }

    /** الأيّامُ نفسُها في تقريرٍ لاحقٍ تغيّر ما هو قائم: لا تُنفق مرّتين. والمجموعُ في آخره ليس يوماً */
    #[Test]
    public function a_day_brought_in_again_is_changed_and_a_total_is_no_day(): void
    {
        $source = $this->ads();
        $head = "Date,Campaign name,Cost,Impressions,Clicks,Complete payment\n";
        $this->takeFile($this->readAsProposed($this->bring($source, 'one.csv', $head . "2026-12-22,Winter,9.250,3000,70,1\n"), ['amounts' => 'point']));
        $import = $this->bring($source, 'two.csv', $head . "2026-12-22,Winter,9.500,3100,72,2\n2026-12-23,Winter,1.250,400,9,0\nTotal,,10.750,3500,81,2\n");
        self::assertSame([4], array_values(array_unique(array_column($import->found['seen']['lines'], 'line'))));

        $this->takeFile($import);
        self::assertSame([['2026-12-22', '9.500000'], ['2026-12-23', '1.250000']], array_map(static fn (object $one): array => [substr((string) $one->on_day, 0, 10), $one->spend], $this->standing($source, 'ad_days')));
        self::assertSame([2.0, 0.0], array_column($this->claims(), 1));
    }

    #[Test]
    public function visits_are_read_from_a_file(): void
    {
        $source = $this->fileSource($this->ours, 'web_property', 'Invented site');
        $import = $this->bring($source, 'visits.csv', "Date,Session source,Session medium,Session campaign,Sessions,Total users,Purchases,Purchase revenue\n2026-12-22,google,cpc,Winter,120,101,5,88.125\n");
        self::assertSame('web_report', $import->kind);

        $this->takeFile($this->readAsProposed($import, ['amounts' => 'point']));
        self::assertSame([['google', 'cpc', 'Winter', 120, 101, 5]], array_map(static fn (object $one): array => [$one->source, $one->medium, $one->campaign, (int) $one->visits, (int) $one->people, (int) $one->purchases], $this->standing($source, 'web_days')));
    }

    /** الأيّامُ نفسُها بالبلد، أو برقم الحملة لا باسمها، تنتظر أن يُسترجع التقريرُ الذي قبلها: وإلا قيل اليومُ مرّتين */
    #[Test]
    public function days_come_in_from_a_file_by_the_same_columns_only(): void
    {
        $source = $this->ads();
        $first = $this->takeFile($this->lookedOver($source, 'one.csv', "Date,Campaign name,Cost,Impressions,Clicks\n2026-12-20,Winter,30,3000,70\n2026-12-21,Winter,10,300,7\n"));
        $byCountry = "Date,Campaign name,Country,Cost,Impressions,Clicks\n2026-12-20,Winter,KW,20,2000,50\n2026-12-20,Winter,SA,10,1000,20\n2026-12-21,Winter,KW,10,300,7\n";

        $second = $this->lookedOver($source, 'two.csv', $byCountry);
        self::assertSame(['level' => 'stops', 'rows' => 2, 'columns' => ['Campaign name']], self::byOtherColumns($second));
        self::assertNull($second->looked_digest);
        self::assertRefused('something_stops_it', fn () => $this->takeFile($second));
        self::assertNotNull(self::byOtherColumns($this->lookedOver($source, 'three.csv', "Date,Campaign ID,Cost,Impressions,Clicks\n2026-12-20,7001,30,3000,70\n")));
        self::assertNull(self::byOtherColumns($this->lookedOver($source, 'four.csv', "Date,Campaign name,Country,Cost,Impressions,Clicks\n2026-12-19,Winter,KW,1,20,5\n")), 'يومٌ آخرُ شيءٌ آخر');
        self::assertSame('40', $this->spent($source));

        $this->undoFile($first);
        $this->takeFile($this->lookedOver($source, 'five.csv', $byCountry . "2026-12-22,Winter,KW,1,20,5\n"));
        self::assertSame('41', $this->spent($source));
    }

    #[Test]
    public function the_same_day_written_another_way_is_the_same_day(): void
    {
        $source = $this->ads();
        $this->takeFile($this->lookedOver($source, 'one.csv', "Date,Campaign name,Cost,Impressions,Clicks\n2026-12-20,Winter,30,3000,70\n"));
        $this->takeFile($this->lookedOver($source, 'two.csv', "Day,Campaign,Cost,Impressions,Clicks\n20/12/2026,Winter,31,3000,70\n"));
        self::assertSame('31', $this->spent($source));
    }

    #[Test]
    public function visits_come_in_from_a_file_by_the_same_columns_only(): void
    {
        $source = $this->fileSource($this->ours, 'web_property', 'Invented site');
        $this->takeFile($this->lookedOver($source, 'one.csv', "Date,Session source,Sessions,Total users,Purchases\n2026-12-22,google,120,101,5\n"));
        self::assertNotNull(self::byOtherColumns($this->lookedOver($source, 'two.csv', "Date,Session source,Session medium,Sessions,Total users,Purchases\n2026-12-22,google,cpc,100,90,4\n2026-12-22,google,organic,20,11,1\n")));
    }

    private function ads(): ConnectSource
    {
        return $this->fileSource($this->ours, 'ad_account', 'Invented ad account');
    }

    /** يُفحص، وحيث لا يُعرف جدولُه بعد تُؤكَّد أعمدتُه كما اقتُرحت */
    private function lookedOver(ConnectSource $source, string $name, string $table): ConnectImport
    {
        $import = $this->bring($source, $name, $table);

        return isset($import->found['seen']) ? $import : $this->readAsProposed($import, ['amounts' => 'point'], name: $name);
    }

    /** @return array{level: string, rows: int, columns: list<string>}|null */
    private static function byOtherColumns(ConnectImport $import): ?array
    {
        foreach ($import->found['findings'] as $one) if ($one['code'] === 'days_by_other_columns') return ['level' => $one['level'], 'rows' => $one['with']['rows'], 'columns' => $one['with']['columns']];

        return null;
    }

    private function spent(ConnectSource $source): string
    {
        $sum = BigDecimal::zero();
        foreach ($this->standing($source, 'ad_days') as $one) $sum = $sum->plus($one->spend);

        return (string) $sum->strippedOfTrailingZeros();
    }

    /** @return list<array{string, float, float}> */
    private function claims(): array
    {
        return array_values(DB::table('fabric_ad_claims')->where('company_id', $this->ours->id)->orderBy('id')->get()->map(static fn (object $one): array => [(string) $one->action, (float) $one->number, (float) $one->value])->all());
    }
}
