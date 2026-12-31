<?php

namespace Tests\Feature\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectImportRow;
use App\Models\Connect\ConnectMapping;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\ShapeDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FilesWorld;
use Tests\Feature\Review21\BacksUpInItsOwnRoom;
use Tests\TestCase;

/**
 * نسخةٌ احتياطيّةٌ تعود فوق ملفّاتٍ أُدخلت أو استُرجعت بعدها. لا تعود الحقائقُ إلى يومٍ وسجلُّ الملفّات إلى غيره: ما قال عنه
 * السجلُّ «أُدخل» وليس هنا لا يُمنع رفعُه ثانيةً، ولا يُقال إنه كامل.
 */
class WhatWasBroughtComesBackWithABackupTest extends TestCase
{
    use BacksUpInItsOwnRoom;
    use FilesWorld;
    use RefreshDatabase;

    private const TABLE = "Reference,Booked,Details,Paid out,Paid in\nR-1,13/03/2026,Rent from Noor,,500.250\nR-2,14/03/2026,Fee of the bank,1.500,\n";

    private const PLAIN = ['days' => 'dmy', 'amounts' => 'point'];

    private ConnectSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheFiles();
        $this->travelTo('2026-04-10 09:00:00');
        $this->source = $this->fileSource($this->ours);
    }

    /** أُدخل بعدها ما يغيّر ما كان فيها: عاد ما كان، فيُقال إن الملفّ لم يعد كاملاً، ويُرفع هو نفسُه فيكتمل، ولا يتكرّر شيء */
    #[Test]
    public function a_file_whose_word_went_with_the_backup_is_not_called_whole_and_may_be_brought_again(): void
    {
        $shop = $this->fileSource($this->ours, 'store', 'Invented shop');
        $orders = static fn (string ...$rows): string => "Order number,Order date,Total\n" . implode("\n", $rows) . "\n";
        $totals = fn (): array => array_map(static fn (object $one): string => (string) $one->total, $this->standing($shop, 'orders'));
        $this->takeFile($this->readAsProposed($this->bring($shop, 'march.csv', $orders('A-1,2026-03-13,5.250', 'A-2,2026-03-14,6.250'), ['kind' => 'shop_orders']), ['amounts' => 'point']));
        $file = $this->backup();
        $this->travel(1)->hours();
        $later = $orders('A-2,2026-03-14,7.250', 'A-3,2026-03-15,8.250');
        $taken = $this->takeFile($this->bring($shop, 'march again.csv', $later, ['kind' => 'shop_orders']));
        self::assertSame([ConnectImport::TAKEN, 1, 1], [$taken->state, $taken->rows_fresh, $taken->rows_changed]);

        $said = $this->import($file);

        self::assertStringContainsString('march again.csv', $said);
        self::assertStringContainsString('ارفعها ثانيةً', $said);
        self::assertSame(['5.250000', '6.250000', '8.250000'], $totals());
        self::assertSame([ConnectImport::STOPPED, 'a_backup_came_back', null], [$taken->refresh()->state, $taken->state_why, $taken->taken_key]);
        // ولا يبقى من أسطره إلا ما بقي ما قاله
        self::assertSame(['A-3'], $taken->rows()->where('was', '<>', ConnectImportRow::REFUSED)->pluck('key')->all());
        $this->actingAs($this->owner)->get(route('sources.files.show', $taken->id))->assertOk()->assertSee('استُعيدت نسخة احتياطية');

        $this->travel(1)->hours();
        $again = $this->takeFile($this->bring($shop, 'march again.csv', $later, ['kind' => 'shop_orders']));
        self::assertSame([ConnectImport::TAKEN, 0, 1], [$again->state, $again->rows_fresh, $again->rows_changed]);
        self::assertSame(['5.250000', '7.250000', '8.250000'], $totals());

        // ويُسترجع فيعود ما كان قبله
        self::assertSame(ConnectImport::UNDONE, $this->undoFile($again)->state);
        self::assertSame(['5.250000', '6.250000', '8.250000'], $totals());
        self::assertSame(ConnectImport::UNDONE, $this->undoFile($taken->refresh())->state);
        self::assertSame(['5.250000', '6.250000'], $totals());
    }

    /** أُدخل بعدها ما لا تعرفه: يبقى كما هو، ويبقى ممنوعاً رفعُه مرّتين */
    #[Test]
    public function a_file_the_backup_never_knew_stays_as_it_is(): void
    {
        $first = $this->takeFile($this->bring($this->source, 'january.sta', $this->january()));
        $file = $this->backup();
        $second = $this->takeFile($this->bring($this->source, 'february.sta', self::mt940('2026-02-01', '110.000', '2026-02-28', '120.000', [['2026-02-05', '10.000', 'B1']])));

        self::assertStringNotContainsString('ملفات المصادر', $this->import($file));
        self::assertSame([ConnectImport::TAKEN, ConnectImport::TAKEN], [$first->refresh()->state, $second->refresh()->state]);
        self::assertSame(['15.000000', '-5.000000', '10.000000'], $this->amounts());
        self::assertContains('brought_before', self::codes($this->bring($this->source, 'february.sta', self::mt940('2026-02-01', '110.000', '2026-02-28', '120.000', [['2026-02-05', '10.000', 'B1']]))));
        self::assertSame(ConnectImport::UNDONE, $this->undoFile($second)->state);
        self::assertSame(['15.000000', '-5.000000'], $this->amounts());
    }

    /** استُرجع بعدها: تعود حقائقُه معها، فيعود «أُدخل» ويُسمّى، ويُسترجع ثانيةً. ولو أُدخل الملفُّ نفسُه مرّةً أخرى بعد استرجاعه */
    #[Test]
    public function a_file_taken_back_after_it_is_in_again_and_is_named(): void
    {
        foreach ([false, true] as $wasBroughtAgain) {
            $import = $this->takeFile($this->bring($this->source, 'january.sta', $this->january()));
            $file = $this->backup();
            $this->travel(1)->hours();
            $this->undoFile($import);
            $again = $wasBroughtAgain ? $this->takeFile($this->bring($this->source, 'january.sta', $this->january())) : null;

            $said = $this->import($file);

            self::assertStringContainsString('استُرجع بعد هذه النسخة وعاد معها: «january.sta»', $said);
            self::assertSame([ConnectImport::TAKEN, null, null], [$import->refresh()->state, $import->undone_at, $import->undone_by]);
            self::assertSame(['15.000000', '-5.000000'], $this->amounts());
            self::assertSame($wasBroughtAgain ? ConnectImport::STOPPED : null, $again?->refresh()->state);
            self::assertContains('brought_before', self::codes($this->bring($this->source, 'january.sta', $this->january())));
            $this->travel(1)->hours();
            self::assertSame(ConnectImport::UNDONE, $this->undoFile($import)->state);
            self::assertSame([], $this->amounts());
            $this->travel(1)->hours();
        }
    }

    /** كان ينتظر يومَ النسخة وأُدخل بعدها: يبقى مُدخلاً. وما كان ينتظر ولم يعد ملفُّه هنا يُترك ولا ينتظر أبداً */
    #[Test]
    public function what_was_waiting_then_keeps_what_was_done_with_it_since(): void
    {
        $waiting = $this->bring($this->source, 'january.sta', $this->january());
        $file = $this->backup();
        $this->takeFile($waiting);

        $this->import($file);
        self::assertSame([ConnectImport::TAKEN, null], [$waiting->refresh()->state, $waiting->file_path]);
        self::assertSame(['15.000000', '-5.000000'], $this->amounts());

        $this->freshServer();
        $this->import($file);
        self::assertSame([ConnectImport::LOOKED, []], [$waiting->refresh()->state, $this->amounts()]);
        $this->travel(2)->days();
        app(Imports::class)->sweep();
        self::assertSame([ConnectImport::LET_GO, null], [$waiting->refresh()->state, $waiting->file_path]);
    }

    /** خادمٌ أُدخل فيه غيرُ ذلك بالأرقام نفسِها: يحلّ محلَّه ما في النسخة كلُّه، فلا ينتسب سطرٌ إلى ملفٍّ ليس له */
    #[Test]
    public function a_server_with_other_files_under_the_same_numbers_takes_the_backup_whole(): void
    {
        $import = $this->takeFile($this->readAsProposed($this->bring($this->source, 'march.csv', self::TABLE), self::PLAIN));
        $keys = $import->rows()->orderBy('id')->pluck('key')->all();
        $file = $this->backup();
        $this->freshServer();
        $other = $this->takeFile($this->readAsProposed($this->bring($this->source, 'other.csv', str_replace('R-', 'Q-', self::TABLE)), self::PLAIN));
        // عدّادُ MySQL لا يُعاد في معاملة، فيُعطى الرقمَ نفسَه هنا
        if ((int) $other->id !== (int) $import->id) {
            DB::table('connect_import_rows')->where('connect_import_id', $other->id)->update(['connect_import_id' => $import->id]);
            DB::table('connect_imports')->where('id', $other->id)->update(['id' => $import->id]);
        }
        self::assertSame('other.csv', ConnectImport::query()->findOrFail($import->id)->file_name);

        $this->import($file);

        self::assertSame(['march.csv'], ConnectImport::query()->pluck('file_name')->all());
        self::assertSame($keys, ConnectImportRow::query()->orderBy('id')->pluck('key')->all());
        self::assertSame(ConnectImport::UNDONE, $this->undoFile($import->refresh())->state);
        self::assertSame([], $this->amounts());
    }

    /** معنى أعمدةٍ قال شخصٌ بعد النسخة إنه خطأٌ لا يعود يُقرأ به */
    #[Test]
    public function what_the_columns_were_said_not_to_mean_stays_ended(): void
    {
        $this->readAsProposed($this->bring($this->source, 'march.csv', self::TABLE), self::PLAIN);
        $file = $this->backup();
        app(ShapeDesk::class)->end((string) $this->ours->id, (int) ConnectMapping::query()->sole()->id, $this->owner);

        $this->import($file);

        self::assertNotNull(ConnectMapping::query()->sole()->ended_at);
        self::assertSame(['shape_needed'], self::codes($this->bring($this->source, 'april.csv', self::TABLE)));
    }

    private function january(): string
    {
        return self::mt940('2025-12-31', '100.000', '2026-01-31', '110.000', [['2026-01-05', '15.000', 'A1'], ['2026-01-06', '-5.000', 'A2']]);
    }

    /** @return list<string> */
    private function amounts(): array
    {
        return array_map(static fn (object $one): string => (string) $one->amount, $this->standing($this->source, 'movements'));
    }

    private function freshServer(): void
    {
        foreach (['connect_import_rows', 'connect_imports', 'connect_mappings', 'fabric_records', 'fabric_movements', 'fabric_balances'] as $table) {
            DB::table($table)->delete();
            if (DB::getDriverName() === 'sqlite') DB::table('sqlite_sequence')->where('name', $table)->delete();
        }
    }

    private function import(string $file): string
    {
        self::assertSame(0, Artisan::call('hub:import', ['file' => $file]));

        return Artisan::output();
    }
}
