<?php

namespace App\Console\Commands;

use App\Casts\EncryptedOrPlain;
use App\Support\Platform\Approvals\HeldSecrets;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** ترحيل لمرة واحدة: تشفير أسرار الخزنة القديمة المخزَّنة نصاً صريحاً */
class HubEncryptVault extends Command
{
    protected $signature = 'hub:encrypt-vault {--dry : عرض العدد دون كتابة}';
    protected $description = 'تشفير أسرار الخزنة وطلبات الموافقة غير المشفّرة (بيانات قديمة)';

    /** كم سرّاً يُسمّى */
    private const NAMED = 50;

    public function handle(): int
    {
        $n = $locked = 0;
        foreach (DB::table('vault_secrets')->whereNotNull('secret_cipher')->where('secret_cipher', '!=', '')->get(['id', 'secret_cipher']) as $row) {
            if (! EncryptedOrPlain::plain($row->secret_cipher)) {   // مشفّر أصلاً، ولو بمفتاحٍ ليس هنا
                $locked += (int) EncryptedOrPlain::locked($row->secret_cipher);

                continue;
            }
            $n++;
            if (! $this->option('dry')) {
                DB::table('vault_secrets')->where('id', $row->id)
                    ->update(['secret_cipher' => Crypt::encryptString($row->secret_cipher)]);
            }
        }

        $v = $this->option('dry') ? 0 : $this->scrubSnapshots();
        $held = HeldSecrets::sealKept(! $this->option('dry'));

        $this->info(($this->option('dry') ? 'سيُشفَّر: ' : 'شُفِّر: ') . $n . ' سجل'
            . ($v ? " · مُسح النصُّ الصريح من {$v} لقطة إصدار" : '')
            . ($held ? " · طلبات موافقة فيها سرٌّ بنصّه: {$held}" : ''));

        if ($locked > 0) $this->warn("أسرارٌ لا يفتحها مفتاحٌ على هذا الخادم: {$locked}. بقيت كما هي. إن بُدّل مفتاح التطبيق فاذكر السابق في APP_PREVIOUS_KEYS.");

        [$a, $used] = $this->plainInAudits();
        if ($a) {
            $this->warn("⚠ بقي نصٌّ صريحٌ في {$a} قيد تدقيق — ولا يُمحى: "
                . '`before`/`after` من أعمدة بصمة سلسلة التدقيق، فتعديلُهما يكسر السلسلةَ '
                . 'نفسَها. **العلاجُ تدويرُ تلك الأسرار** (تغييرُ قيمتها عند مصدرها) لا محوُ أثرها.');
        }
        if ($used !== []) {
            $this->warn('بدّلها عند مصدرها ثم هنا، فما في التدقيق هو قيمتُها الآن:');
            foreach (array_slice($used, 0, self::NAMED) as $name) $this->line('  ' . $name);
            if (count($used) > self::NAMED) $this->line('  وغيرها: ' . (count($used) - self::NAMED));
        }

        return self::SUCCESS;
    }

    /**
     * عدُّ قيود التدقيق التي ما زالت تحمل سرّاً صريحاً — **بلاغٌ لا محو.**
     *
     * `before`/`after` من `AuditEntry::SEALED`، فأيُّ تعديلٍ عليهما يُبطل بصمةَ
     * القيد ويقطع السلسلة — أي يُتلف الضمانَ لإخفاء أثرِ خرقه، وهو أسوأُ من
     * الخرق. فالحدُّ هنا: يُقال للمشغّل ما وقع ويُوجَّه إلى العلاج الصحيح.
     * والمصدرُ نفسُه مسدود: `Auditable::auditRedact` تُبدّل قيمةَ عمودِ السرّ ببصمةٍ
     * قبل الكتابة (v2.335)، والسرُّ المنتظرُ في طلب موافقةٍ مشفَّرٌ فيه (v2.635.4).
     *
     * @return array{0: int, 1: list<string>} عددُ القيود، وأسماءُ ما بقي منها على قيمته التي في القيد
     */
    protected function plainInAudits(): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('audits')) return [0, []];

        $n = 0;
        $used = [];
        DB::table('audits')->whereIn('module', ['vault', 'approvals'])->orderBy('id')
            ->select(['id', 'module', 'record_id', 'before', 'after'])
            ->chunkById(500, function ($rows) use (&$n, &$used) {
                foreach ($rows as $r) {
                    $seen = false;
                    foreach (['before', 'after'] as $side) {
                        $d = json_decode((string) ($r->{$side} ?? ''), true);
                        if (! is_array($d)) continue;
                        [$module, $id, $values] = $r->module === 'vault'
                            ? ['vault', $r->record_id, $this->plainOf($d['secret_cipher'] ?? null)]
                            : [(string) ($d['mod'] ?? ''), $d['record_id'] ?? null, is_string($d['payload'] ?? null) ? HeldSecrets::readable((string) ($d['mod'] ?? ''), $d['payload']) : []];
                        foreach ($values as $key => $value) {
                            $seen = true;
                            if ($name = $this->stillUsed($module, (string) $id, (string) $key, $value)) $used[$module . $id] = $name;
                        }
                    }
                    if ($seen) $n++;   // القيدُ يُعدّ مرةً واحدة
                }
            });

        return [$n, array_values($used)];
    }

    /** @return array<string, string> */
    private function plainOf(mixed $value): array
    {
        return is_string($value) && $value !== '' && ! str_starts_with($value, 'sha256:') && EncryptedOrPlain::plain($value) ? ['secret' => $value] : [];
    }

    /** اسمُ السجل إن كان ما قُرئ في التدقيق هو سرَّه اليوم. وما قُصّ في القيد يُقارن بأوّله */
    private function stillUsed(string $module, string $id, string $key, string $value): ?string
    {
        $def = hub_mod($module);
        $field = collect((array) ($def['fields'] ?? []))->firstWhere('key', $key);
        $class = '\\App\\Models\\' . ($def['model'] ?? '');
        $record = $field && class_exists($class) ? $class::find($id) : null;
        if (! $record || ! str_starts_with((string) $record->{$field['col']}, $value)) return null;

        return $def['label'] . ': ' . $record->{hub_display_col($module)} . ($module === 'vault' ? '' : ' (' . $field['label'] . ')');
    }

    /**
     * **والنصُّ الصريح في اللقطات**: `record_versions` تحفظ لقطةَ كل تعديل
     * كاملةً — بما فيها `secret_cipher` قبل التعمية. فتشفيرُ الجدول وحده يترك
     * السرَّ مكشوفاً في تاريخِه، وفي **كل نسخةٍ احتياطية** تُؤخذ بعده: أمانٌ
     * مُعلَنٌ لا يقع.
     *
     * وحدَّان يحكمان العلاج، وكلاهما تعلَّمناه من عيبٍ وقع هنا:
     *
     *  ١) **الصريحُ وحده يُمسح.** لقطةٌ تحمل نصّاً **مشفَّراً** ليست تسريباً،
     *     ومسحُها يُتلف تاريخاً سليماً بلا مقابل.
     *  ٢) **يُنزَع المفتاح ولا يُستبدَل بعلامة**: الاستعادةُ (`VersionRestore`) تقول عن
     *     كلِّ سرٍّ في اللقطة يخالف الحاليَّ إنها لم تُعِده، وقيمةٌ نائبة تُنطقها بذلك
     *     كذباً. وغيابُ المفتاح يُبقي القيمةَ الحالية كما هي بلا ذكر.
     */
    protected function scrubSnapshots(): int
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('record_versions')) return 0;

        $n = 0;
        DB::transaction(function () use (&$n) {
            DB::table('record_versions')->where('module', 'vault')->orderBy('id')
                ->chunkById(200, function ($rows) use (&$n) {
                    foreach ($rows as $v) {
                        $snap = json_decode((string) $v->snapshot, true);
                        if (! is_array($snap) || ! array_key_exists('secret_cipher', $snap)) continue;

                        $val = (string) ($snap['secret_cipher'] ?? '');
                        // مشفَّرٌ أصلاً، ولو بمفتاحٍ ليس هنا: تاريخٌ سليم لا يُمَسّ
                        if ($val === '' || ! EncryptedOrPlain::plain($val)) continue;

                        unset($snap['secret_cipher']);
                        DB::table('record_versions')->where('id', $v->id)
                            ->update(['snapshot' => json_encode($snap, JSON_UNESCAPED_UNICODE)]);
                        $n++;
                    }
                });
        });

        return $n;
    }
}
