<?php

namespace App\Support\Ops;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **ما أُوقف على هذا الخادم بعد النسخة يبقى موقوفاً حين تعود.** رابطٌ يرسل بيانات المنشأة أُوقف لأنه تسرّب، وجهازٌ قُفل لأنه ضاع:
 * كانت الاستعادةُ تعيدها كلَّها إلى العمل ولا تقول. فيعود السجلُّ بما في النسخة، ويبقى إيقافُه كما هو الآن.
 *
 * وما حُذف بعدها يعود (استرجاعُ محذوفٍ سببُ أكثر الاستعادات) ويُسمّى. وعلى خادمٍ جديدٍ لا شيءَ هنا يُقارن به، فيعود كلُّه كما كان.
 */
final class BackupStopped
{
    /** الجدولُ ⇒ [مفتاحُه، القيمُ العاملة، ما يبقى مع الإيقاف وأوّلُه عمودُ الحالة، ما يُسمّى به، اسمُ الجدول للناس] */
    private const RUNS = [
        'inbound_hooks' => [['id'], ['1'], ['enabled'], 'name', 'الروابط الواردة'],
        'webhooks' => [['id'], ['1'], ['active'], 'name', 'الروابط الصادرة'],
        'flows' => [['id'], ['1'], ['enabled'], 'name', 'المسارات الآلية'],
        'odoo_connections' => [['id'], ['1'], ['active'], 'name', 'اتصالات أودو'],
        'ai_providers' => [['id'], ['1'], ['enabled'], 'label', 'مزوّدو الذكاء'],
        'endpoint_devices' => [['id'], ['active'], ['status'], 'hostname', 'أجهزة العمل'],
    ];

    /** يُسأل الإعدادُ هنا: مُشعَلٌ الآن فلا تطفئه نسخة */
    private const FREEZES = ['security.freeze_exports' => 'تجميدُ التصدير', 'security.freeze_tokens' => 'تجميدُ سكّ المفاتيح'];

    private const RULES = 'document_access_rules';

    /** @var array<string, array<string, array<string, mixed>>> الجدولُ ⇒ مفتاحُ الصفّ ⇒ ما يبقى من إيقافه */
    private array $stopped = [];

    /** @var array<string, array<string, true>> الجدولُ ⇒ ما هو قائمٌ الآن بمفتاحه */
    private array $here = [];

    /** @var array<string, list<string>> */
    private array $kept = [];

    /** @var array<string, list<string>> */
    private array $came = [];

    /**
     * يُقرأ كلُّه قبل أن يُكتب شيء: `--truncate` يُفرغ جدولَ الأجهزة أولاً، وبعده لا يُعرف ما كان موقوفاً.
     *
     * @param array<string, mixed> $db ما في ملفّ النسخة
     * @param bool $same أهو الخادمُ الذي أُخذت منه؟ على غيره كلُّ صفٍّ غائب، ولم يحذفه أحد
     */
    public function __construct(private readonly array $db, private readonly bool $same)
    {
        foreach (self::RUNS as $table => [$key, $on, $keep]) {
            if ($this->rows($table) === [] || ! Schema::hasTable($table)) continue;
            $soft = Schema::hasColumn($table, 'deleted_at');
            foreach (DB::table($table)->orderBy('id')->lazy(500) as $r) {
                $r = (array) $r;
                if (! $soft || $r['deleted_at'] === null) $this->here[$table][self::key($key, $r)] = true;
                if (! in_array((string) $r[$keep[0]], $on, true)) $this->stopped[$table][self::key($key, $r)] = array_intersect_key($r, array_flip($keep));
            }
        }
    }

    /**
     * صفوفُ الجدول كما تُكتب: الموقوفُ هنا بإيقافه.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function keep(string $table, array $rows): array
    {
        if ($table === self::RULES && $this->same) {
            $gone = array_diff(array_map('strval', array_column($rows, 'id')), DB::table($table)->pluck('id')->map('strval')->all());
            if ($gone !== []) $this->came[$table] = array_values($gone);
        }
        if (! isset(self::RUNS[$table])) return $rows;

        [$key, $on, $keep, $name] = self::RUNS[$table];
        foreach ($rows as $i => $r) {
            $id = self::key($key, $r);
            $was = $this->stopped[$table][$id] ?? null;
            if ($was !== null) {
                // `true` من النماذج و`1` من الجدول واحد
                if (in_array((string) ($r[$keep[0]] ?? ''), $on, true)) $this->kept[$table][] = (string) $r[$name];
                $rows[$i] = $was + $r;
            }
            if ($this->same && ! isset($this->here[$table][$id]) && ($r['deleted_at'] ?? null) === null) $this->came[$table][] = (string) $r[$name];
        }

        return $rows;
    }

    /** إعدادُ طوارئٍ مُشعَلٌ هنا يبقى مُشعَلاً، ويُقال */
    public function frozen(string $key, mixed $value): ?string
    {
        if (! isset(self::FREEZES[$key]) || (string) setting($key, '0') !== '1' || (string) $value === '1') return null;

        return self::FREEZES[$key] . ' مُفعَّلٌ الآن ولم يكن يومَ النسخة: بقي مُفعَّلاً';
    }

    /** @return list<string> ما يُقال لمن استعاد */
    public function said(): array
    {
        $out = [];
        foreach ($this->kept as $table => $names) $out[] = self::RUNS[$table][4] . ': أُوقف بعد النسخة فبقي موقوفاً: ' . self::names($names);
        foreach ($this->came as $table => $names) {
            $out[] = $table === self::RULES
                ? 'قواعدُ وصول الوثائق: حُذف بعد النسخة وعاد: العدد ' . count($names) . '. راجِعها في الوثائق، فقد تفتح ملفاً أُغلق'
                : self::RUNS[$table][4] . ': حُذف بعد النسخة وعاد: ' . self::names($names) . '. احذفه إن لم تُرِده';
        }

        return $out;
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        $names = array_values(array_unique($names));

        return implode('، ', array_slice($names, 0, 10)) . (count($names) > 10 ? '، وغيرُها. العدد: ' . count($names) : '');
    }

    /** @return array<int, mixed> */
    private function rows(string $table): array
    {
        return (array) ($this->db[$table] ?? $this->db['_tables'][$table] ?? []);
    }

    /** @param list<string> $key @param array<string, mixed> $r */
    private static function key(array $key, array $r): string
    {
        return implode('|', array_map(fn ($c) => (string) ($r[$c] ?? ''), $key));
    }
}
