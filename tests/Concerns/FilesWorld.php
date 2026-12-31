<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Files\FileSources;
use App\Support\Connect\Files\ImportRefused;
use App\Support\Connect\Files\Imports;
use App\Support\Connect\Files\Sentences;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Files\Takes;
use App\Support\Fabric\Datasets\Datasets;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * كشوفُ بنوكٍ وجداولُ مورّدين مخترعين، تُحضَر إلى مصادرَ مخترعة. فوق {@see ConnectWorld}.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Support/FilesWorld.php
 */
trait FilesWorld
{
    use ConnectWorld;

    private function openTheFiles(): void
    {
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->openTheWorld();
    }

    /** أكّد هويّتَه منذ قليل، أو لم يؤكّد */
    private function confirmed(bool $is = true): void
    {
        $this->withSession(['stepup.ok_until' => $is ? now()->addMinutes(10)->timestamp : 0]);
    }

    private function fileSource(Company $company, string $kind = 'bank_account', string $name = 'Invented account', ?string $currency = 'KWD', string $zone = 'Asia/Kuwait'): ConnectSource
    {
        return app(FileSources::class)->open((string) $company->id, $this->owner, $kind, $name, $currency, $zone);
    }

    /** @param  array<string, mixed>  $told */
    private function bring(ConnectSource $source, string $name, string $contents, array $told = [], ?User $by = null): ConnectImport
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'brought');
        file_put_contents($path, $contents);

        try {
            return $this->carried(fn (): ConnectImport => app(Imports::class)->bring($source, $by ?? $this->owner, [
                'name' => $name, 'extension' => mb_strtolower(pathinfo($name, PATHINFO_EXTENSION)), 'bytes' => strlen($contents), 'sha256' => hash('sha256', $contents), 'path' => $path,
            ], $told));
        } finally {
            unlink($path);
        }
    }

    /**
     * ما تعنيه الأعمدةُ كما اقتُرح، ومعه ما يُقال غيرَ ذلك.
     *
     * @param  array<string, mixed>  $change
     * @param  array<string, mixed>  $told
     */
    private function readAsProposed(ConnectImport $import, array $change = [], array $told = [], string $name = 'Invented table'): ConnectImport
    {
        return $this->carried(fn (): ConnectImport => app(Imports::class)->readBy($import, $this->owner, $name, (string) $import->kind, Shape::of([...$import->found['proposal'], ...$change]), $told, null));
    }

    /** يُدخله وقد أكّد كلَّ ما يُسأل عنه */
    private function takeFile(ConnectImport $import, ?string $because = 'The bank confirmed it.', ?User $by = null): ConnectImport
    {
        return $this->carried(fn (): ConnectImport => app(Imports::class)->take($import, $by ?? $this->owner, (string) $import->looked_digest, array_column($import->found['findings'], 'code'), $because));
    }

    /** @param  list<int>  $with  ما يُسترجع معه */
    private function undoFile(ConnectImport $import, ?User $by = null, array $with = []): ConnectImport
    {
        return $this->carried(fn (): ConnectImport => app(Imports::class)->undo($import, $by ?? $this->owner, 'It was the wrong file.', $with));
    }

    /** @param  Closure(): ConnectImport  $ask */
    private function carried(Closure $ask): ConnectImport
    {
        Exceptions::fake()->throwOnReport();
        $import = $ask();
        app(Takes::class)->carryOn((int) $import->id, 600);
        foreach ($import->refresh()->found['findings'] ?? [] as $one) self::assertDoesNotMatchRegularExpression('/:[a-z]+/', Sentences::finding($one), 'كلُّ ما في الجملة قيل: ' . $one['code']);

        return $import;
    }

    /** @return list<string> */
    private static function codes(ConnectImport $import): array
    {
        return array_column($import->found['findings'] ?? [], 'code');
    }

    /** @return list<object> ما يقوم من مصدرٍ بترتيب أيّامه. والمبلغُ نصٌّ بخاناته على المحرّكين */
    private function standing(ConnectSource $source, string $dataset): array
    {
        $scales = ['money' => 6, 'rate' => 12, 'quantity' => 4, 'decimal' => 8];
        $fields = Datasets::get($dataset)->fields;

        return DB::table('fabric_'.$dataset)->where('company_id', $source->company_id)->where('connect_source_id', $source->id)->whereNull('gone_at')->orderBy('on_day')->orderBy('id')->get()
            ->map(static function (object $one) use ($fields, $scales): object {
                foreach ($fields as $name => $field) if (isset($one->{$name}, $scales[$field->type])) $one->{$name} = self::amount($one->{$name}, $scales[$field->type]);

                return $one;
            })->all();
    }

    private static function assertRefused(string $why, Closure $ask): void
    {
        try {
            $ask();
        } catch (ImportRefused $refused) {
            self::assertSame([$why], $refused->problems);

            return;
        }
        self::fail("لم يُرفض: {$why}");
    }

    /** ما وُجد بهذا الرمز، وما معه */
    private static function with(ConnectImport $import, string $code): ?array
    {
        foreach ($import->found['findings'] ?? [] as $one) if ($one['code'] === $code) return $one['with'];

        return null;
    }

    /**
     * كشفٌ بحروف بنكٍ مخترع.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $entries  اليوم، والمبلغُ بإشارته، ورقمُ البنك
     */
    private static function mt940(string $from, string $opening, string $to, string $closing, array $entries, string $account = '0100200300', string $currency = 'KWD', string $number = '1'): string
    {
        $day = static fn (string $on): string => substr(str_replace('-', '', $on), 2);
        $amount = static fn (string $one): string => str_replace('.', ',', ltrim($one, '-'));
        $side = static fn (string $one): string => str_starts_with($one, '-') ? 'D' : 'C';
        $lines = [':20:INVENTED', ":25:{$account}", ":28C:{$number}/1", ':60F:'.$side($opening).$day($from).$currency.$amount($opening)];
        foreach ($entries as [$on, $moved, $reference]) {
            $lines[] = ':61:'.$day($on).substr($day($on), 2).$side($moved).$amount($moved).'NTRF'.($reference === '' ? 'NONREF' : $reference.'//'.$reference);
            $lines[] = ':86:Invented payment '.$reference;
        }

        return implode("\r\n", [...$lines, ':62F:'.$side($closing).$day($to).$currency.$amount($closing), '-'])."\r\n";
    }
}
