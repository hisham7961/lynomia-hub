<?php
/**
 * فحصُ الأسرار — ملفٌّ واحدٌ للقراءة فقط، يُشغَّل على خادم الإنتاج من مجلّد Hub:
 *
 *   php secret-scan.php
 *   php secret-scan.php --log=/path/to/litellm.log
 *
 * يطبع أعداداً ومعرّفاتٍ وأرقامَ أسطر، ولا يطبع سرّاً ولا سؤالاً ولا يكتب شيئاً. احذفه بعد التشغيل.
 */


use App\Models\Carrier;
use App\Models\PhoneNumber;
use App\Models\VaultSecret;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (! is_file(getcwd() . '/vendor/autoload.php')) exit("شغّله من مجلّد Hub على الخادم.\n");
require getcwd() . '/vendor/autoload.php';

/**
 * **أفي محادثاتِ «اسأل Hub» المحفوظةِ سرٌّ ما زال صالحاً؟** (أثرُ D-01 قبل إصلاحِه) — يشغّله المالك.
 *
 * يقرأ ولا يكتب، ويطبع **أعداداً ومعرّفاتِ أدوارٍ لا غير**: لا قيمةَ ولا اسمَ سجلٍّ ولا نصَّ سؤال.
 * والقيمُ القصيرة (رمزُ شريحةٍ من أربعِ خانات) تُعدّ وحدَها: مطابقتُها احتمالٌ لا يقين.
 */
final class SecretScan extends Command
{
    protected $signature = 'hub:ask-secret-exposure {--log=* : ملفُّ سجلِّ بوّابةِ النماذج (نصّيٌّ أو .gz) يُفحص سطراً سطراً}';
    protected $description = 'يعدّ أدوارَ «اسأل Hub» المحفوظةَ التي فيها قيمةٌ سرّيّةٌ حاليّةٌ من الخزنة أو الهواتف أو المزوّدين — أعدادٌ ومعرّفاتٌ فقط، بلا كتابة';

    /** دونها مطابقةٌ محتملة، ودون الثانية لا تُفحص أصلاً */
    private const CERTAIN = 8;

    private const SHORTEST = 4;

    /** سطرٌ من سرٍّ متعدّدِ الأسطر (مفتاحٌ خاصّ) يكفي وحدَه من هذا الطول */
    private const LINE = 24;

    /** @var array<string, class-string> */
    private const MODELS = ['الخزنة' => VaultSecret::class, 'الهواتف' => PhoneNumber::class, 'المزوّدون' => Carrier::class];

    public function handle(): int
    {
        $needles = ['certain' => [], 'possible' => []];
        foreach (self::MODELS as $label => $class) {
            if (! class_exists($class)) continue;   // نسخةٌ أقدمُ لا تعرف الوحدة
            [$n, $unread, $short] = $this->collect($class, $needles);
            $this->line("{$label}: {$n} قيمةً تُقرأ الآن" . ($unread ? "، {$unread} لا تُفكّ" : '') . ($short ? "، {$short} أقصرُ من أن تُفحص" : ''));
        }

        $hits = ['certain' => [], 'possible' => []];
        $turns = $broken = 0;
        if (! Schema::hasTable('ask_turns')) $this->line('لا محادثاتٍ محفوظةً في هذه النسخة.');
        else DB::table('ask_turns')->select(['id', 'question', 'answer'])->chunkById(200, function ($rows) use ($needles, &$hits, &$turns, &$broken) {
            foreach ($rows as $row) {
                $turns++;
                $text = '';
                foreach ([$row->question, $row->answer] as $cipher) {
                    if ($cipher === null) continue;
                    try {
                        $text .= "\n" . Crypt::decryptString($cipher);
                    } catch (\Throwable) {
                        $broken++;
                    }
                }
                foreach (['certain', 'possible'] as $kind) {
                    if (! self::holds($text, $needles[$kind], $kind === 'possible')) continue;
                    $hits[$kind][] = (string) $row->id;
                    break;
                }
            }
        });

        $this->line("أدوارٌ فُحصت: {$turns}" . ($broken ? "، ونصوصٌ لا تُفكّ: {$broken}" : ''));
        foreach (['certain' => 'فيها قيمةٌ سرّيّةٌ حاليّة', 'possible' => 'فيها ما يساوي قيمةً قصيرة (احتمال)'] as $kind => $says) {
            $this->line('أدوارٌ ' . $says . ': ' . count($hits[$kind]));
            if ($hits[$kind] !== []) $this->line('  المعرّفات: ' . implode(' ', $hits[$kind]));
        }
        $logged = 0;
        foreach ((array) $this->option('log') as $file) $logged += $this->scanLog((string) $file, $needles);
        if ($hits['certain'] !== [] || $logged > 0) $this->warn('بدّل هذه الأسرارَ أوّلاً، ثمّ امحُ ما حفظها — والمحوُ وحدَه لا يكفي.');

        return self::SUCCESS;
    }

    /**
     * أرقامُ أسطرٍ لا نصوصُها. والسطرُ في السجلّ JSON غالباً، فتُطابَق القيمةُ كما هي وكما تُكتب داخلَه.
     *
     * @param  array{certain: array<string, true>, possible: array<string, true>}  $needles
     */
    private function scanLog(string $file, array $needles): int
    {
        $in = is_file($file) && is_readable($file) ? @fopen('compress.zlib://' . $file, 'rb') : false;
        if ($in === false) {
            $this->error('لا يُقرأ ملفُّ السجلّ: ' . basename($file));

            return 0;
        }
        $certain = $needles['certain'];
        foreach (array_keys($certain) as $v) {
            foreach ([JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 0] as $flags) $certain[substr((string) json_encode((string) $v, $flags), 1, -1)] = true;
        }
        unset($certain['']);
        [$n, $found] = [0, []];
        while (($line = fgets($in)) !== false) {
            $n++;
            if (self::holds($line, $certain, false)) $found[] = $n;
        }
        fclose($in);
        $this->line('سجلُّ ' . basename($file) . ": أسطرٌ فُحصت: {$n}، وأسطرٌ فيها قيمةٌ سرّيّةٌ حاليّة: " . count($found));
        if ($found !== []) $this->line('  أرقامُ الأسطر: ' . implode(' ', array_slice($found, 0, 200)) . (count($found) > 200 ? ' …' : ''));

        return count($found);
    }

    /**
     * @param  class-string  $class
     * @param  array{certain: array<string, true>, possible: array<string, true>}  $needles
     * @return array{0:int, 1:int, 2:int} مقروءةٌ · لا تُفكّ · أقصرُ من أن تُفحص
     */
    private function collect(string $class, array &$needles): array
    {
        [$n, $unread, $short] = [0, 0, 0];
        $table = (new $class())->getTable();
        $columns = array_values(array_filter($class::AUDIT_SECRET, fn (string $c) => Schema::hasColumn($table, $c)));
        if ($columns === []) return [0, 0, 0];

        // المحذوفُ ناعماً داخلٌ: سرُّه قد يبقى صالحاً عند صاحبِه
        DB::table($table)->select(['id', ...$columns])->chunkById(200, function ($rows) use ($columns, &$needles, &$n, &$unread, &$short) {
            foreach ($rows as $row) foreach ($columns as $c) {
                $raw = (string) ($row->{$c} ?? '');
                if ($raw === '') continue;
                try {
                    $value = Crypt::decryptString($raw);
                } catch (\Throwable) {
                    // قديمٌ كُتب بلا تشفير يُقرأ كما هو، وحمولةٌ مشفّرةٌ بمفتاحٍ آخر لا تُقرأ
                    if (str_starts_with($raw, 'eyJpdiI')) {
                        $unread++;
                        continue;
                    }
                    $value = $raw;
                }
                $value = self::latin(trim($value));
                if (mb_strlen($value) < self::SHORTEST) {
                    $short++;
                    continue;
                }
                $n++;
                $needles[mb_strlen($value) >= self::CERTAIN ? 'certain' : 'possible'][$value] = true;
                foreach (preg_split('/\R/u', $value) ?: [] as $line) {
                    $line = trim($line);
                    if ($line !== $value && mb_strlen($line) >= self::LINE && ! str_starts_with($line, '-----')) $needles['certain'][$line] = true;
                }
            }
        });

        return [$n, $unread, $short];
    }

    /** @param array<string, true> $needles */
    private static function holds(string $text, array $needles, bool $whole): bool
    {
        $text = self::latin($text);
        foreach (array_keys($needles) as $needle) {
            $needle = (string) $needle;
            if ($whole ? preg_match('/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/u', $text) === 1 : str_contains($text, $needle)) return true;
        }

        return false;
    }

    private static function latin(string $s): string
    {
        return strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }
}

$app = require getcwd() . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$command = new SecretScan();
$command->setLaravel($app);
exit($command->run(new \Symfony\Component\Console\Input\ArgvInput(), new \Symfony\Component\Console\Output\ConsoleOutput()));
