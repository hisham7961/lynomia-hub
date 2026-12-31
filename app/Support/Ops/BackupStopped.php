<?php

namespace App\Support\Ops;

use App\Support\Fabric\Datasets\Words;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **ما أُوقف على هذا الخادم بعد النسخة يبقى موقوفاً حين تعود.** رابطٌ يرسل بيانات المنشأة أُوقف لأنه تسرّب، وجهازٌ قُفل لأنه ضاع،
 * وملفٌّ وُجد مصاباً: كانت الاستعادةُ تعيدها كلَّها إلى العمل ولا تقول. فيعود السجلُّ بما في النسخة، ويبقى إيقافُه كما هو الآن.
 *
 * وما حُذف بعدها يعود (استرجاعُ محذوفٍ سببُ أكثر الاستعادات) ويُسمّى. وعلى خادمٍ جديدٍ لا شيءَ هنا يُقارن به، فيعود كلُّه كما كان.
 */
final class BackupStopped
{
    /** الجدولُ ⇒ [مفتاحُه، القيمُ العاملة، ما يبقى مع الإيقاف وأوّلُه عمودُ الحالة، ما يُسمّى به، اسمُ الجدول للناس] */
    private const RUNS = [
        // المصادرُ الخارجية. والحسابُ يبقى كلُّه كما هو هنا مع مفتاحه (`BackupReturn::AS_HERE`)، ويُسأل عنه هنا ليُسمّى
        'connect_accounts' => [['id'], ['active'], ['state'], 'name', 'حسابات المزوّدين'],
        'connect_sources' => [['id'], ['given'], ['state', 'live_key', 'ended_at', 'ended_by', 'ended_why', 'held_back_at', 'held_back_why'], 'name', 'مصادر المزوّدين'],
        'connect_streams' => [['connect_source_id', 'dataset'], ['1'], ['is_on', 'on_since', 'next_at', 'set_by'], 'dataset', 'ما يُقرأ من المصادر'],
        'inbound_hooks' => [['id'], ['1'], ['enabled'], 'name', 'الروابط الواردة'],
        'webhooks' => [['id'], ['1'], ['active'], 'name', 'الروابط الصادرة'],
        'flows' => [['id'], ['1'], ['enabled'], 'name', 'المسارات الآلية'],
        'odoo_connections' => [['id'], ['1'], ['active'], 'name', 'اتصالات أودو'],
        'ai_providers' => [['id'], ['1'], ['enabled'], 'label', 'مزوّدو الذكاء'],
        'ai_deployments' => [['id'], ['active'], ['state'], 'name', 'الموظفون الرقميون'],
        'endpoint_devices' => [['id'], ['active'], ['status'], 'hostname', 'أجهزة العمل'],
        'watched_pages' => [['id'], ['on'], ['state'], 'name', 'الصفحات المراقَبة'],
        'report_schedules' => [['saved_view_id'], ['1'], ['active'], 'saved_view_id', 'التقارير المجدولة'],
        'company_features' => [['company_id', 'feature_key'], ['1'], ['enabled', 'reason', 'decided_by', 'decided_at'], 'feature_key', 'قدرات الشركات'],
        // ربطٌ أُنهي أو رُدّ: عودتُه تفتح الملفَّ القانونيَّ لمن أُغلق عنهم
        'legal_entity_companies' => [['id'], ['proposed', 'verified'], ['state', 'live_key', 'ended_by', 'ended_at', 'end_reason'], 'company_id', 'ربط الملفات القانونية بالشركات'],
        // قاعدةٌ سُحبت أو حلّت غيرُها محلَّها: عودتُها حكمٌ قانونيٌّ نُقض
        'law_rule_versions' => [['id'], ['draft', 'signed', 'active'], ['state', 'ended_by', 'ended_at', 'end_reason', 'capped_to'], 'title', 'القواعد القانونية'],
        'law_source_watches' => [['id'], ['on'], ['state', 'set_by', 'next_at'], 'url', 'متابعة النصوص القانونية'],
        'file_scans' => [['path_hash'], ['clean', 'too_large'], ['state', 'finding', 'engine', 'version', 'scanned_at'], 'path', 'الملفات المصابة'],
    ];

    /** ورقةٌ وُسمت سريةً مهنياً بعد النسخة تبقى موسومة، وإلا فُتحت لكلِّ من يرى سجلَّها، ودليلٌ سُحب يبقى مسحوباً: الجدولُ ⇒ أعمدةُ وسمها وأوّلُها يومُه */
    private const MARKS = [
        'documents' => ['privileged_at', 'privileged_by', 'privilege_reason', 'privileged_for_case_id', 'privileged_sum'],
        'attachments' => ['privileged_at', 'privileged_by', 'privilege_reason', 'privileged_for_case_id'],
        // دليلٌ سُحب: عودتُه تقول «تمّ» لما لم يعد له دليل
        'evidence_links' => ['withdrawn_at', 'withdrawn_by'],
    ];

    /** حالتُه حالةُ ما يعمل، وهذا العمودُ يوقفه ما دام فيه وقت */
    private const HELD = ['connect_sources' => 'held_back_at'];

    /** يُسأل الإعدادُ هنا: مُشعَلٌ الآن فلا تطفئه نسخة */
    private const FREEZES = ['security.freeze_exports' => 'تجميدُ التصدير', 'security.freeze_tokens' => 'تجميدُ سكّ المفاتيح'];

    private const RULES = 'document_access_rules';

    /** @var array<string, array<string, array<string, mixed>>> الجدولُ ⇒ مفتاحُ الصفّ ⇒ ما يبقى من إيقافه */
    private array $stopped = [];

    /** @var array<string, array<string, array<string, mixed>>> الجدولُ ⇒ معرّفُ الورقة ⇒ وسمُها */
    private array $marked = [];

    /** @var array<string, int> الجدولُ ⇒ كم كان في النسخة بلا وسم */
    private array $unmarked = [];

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
            // نتيجةُ الفحص تُعاد كلَّ ليلة: لا يُقرأ منها إلا المصاب
            $all = DB::table($table)->when($table === 'file_scans', fn ($q) => $q->whereNotIn($keep[0], $on));
            foreach ($all->orderBy('id')->lazy(500) as $r) {
                $r = (array) $r;
                // مُسح ما استُورد لاتصالٍ فعُلّم صفُّه: ليس إيقافاً من أحد، والنسخةُ تعيد ما كان
                if (($r['purge_at'] ?? $r['purged_at'] ?? null) !== null) continue;
                if (! $soft || $r['deleted_at'] === null) $this->here[$table][self::key($key, $r)] = true;
                if (! self::runs($table, $r)) $this->stopped[$table][self::key($key, $r)] = array_intersect_key($r, array_flip($keep));
            }
        }
        foreach (self::MARKS as $table => $mark) {
            if (! Schema::hasColumn($table, $mark[0])) continue;
            foreach (DB::table($table)->whereNotNull($mark[0])->orderBy('id')->get(['id', ...$mark]) as $r) $this->marked[$table][(string) $r->id] = array_diff_key((array) $r, ['id' => 1]);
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
        foreach (isset($this->marked[$table]) ? $rows : [] as $i => $r) {
            if (null === $was = $this->marked[$table][(string) $r['id']] ?? null) continue;
            if (blank($r[self::MARKS[$table][0]] ?? null)) $this->unmarked[$table] = ($this->unmarked[$table] ?? 0) + 1;
            $rows[$i] = $was + $r;
        }
        if (! isset(self::RUNS[$table])) return $rows;

        $key = self::RUNS[$table][0];
        foreach ($rows as $i => $r) {
            $id = self::key($key, $r);
            $was = $this->stopped[$table][$id] ?? null;
            if ($was !== null) {
                // `true` من النماذج و`1` من الجدول واحد
                if (self::runs($table, $r)) $this->kept[$table][] = self::called($table, $r);
                $rows[$i] = $was + $r;
            }
            if ($this->same && $table !== 'file_scans' && ! isset($this->here[$table][$id]) && ($r['deleted_at'] ?? null) === null) $this->came[$table][] = self::called($table, $r);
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
        foreach ($this->kept as $table => $names) $out[] = self::RUNS[$table][4] . ': أُوقف بعد النسخة فبقي موقوفاً: ' . $this->names($table, $names);
        // بالعدد وحدَه: من يقرأ هذا قد لا يعرف بالورقة
        $papers = array_sum(array_diff_key($this->unmarked, ['evidence_links' => 1]));
        if ($papers > 0) $out[] = 'أوراقٌ وُسمت سريةً مهنياً بعد النسخة فبقيت سرية. العدد: ' . $papers;
        if (isset($this->unmarked['evidence_links'])) $out[] = 'أدلّةٌ سُحبت بعد النسخة فبقيت مسحوبة. العدد: ' . $this->unmarked['evidence_links'];
        foreach ($this->came as $table => $names) {
            $out[] = $table === self::RULES
                ? 'قواعدُ وصول الوثائق: حُذف بعد النسخة وعاد: العدد ' . count($names) . '. راجِعها في الوثائق، فقد تفتح ملفاً أُغلق'
                : self::RUNS[$table][4] . ': حُذف بعد النسخة وعاد: ' . $this->names($table, $names) . '. احذفه إن لم تُرِده';
        }

        return $out;
    }

    /** @param list<string> $names */
    private function names(string $table, array $names): string
    {
        $names = array_values(array_unique($names));
        if ($table === 'report_schedules') $names = DB::table('saved_views')->whereIn('id', $names)->orderBy('name')->pluck('name')->all() ?: ['تقريرٌ لم يعد محفوظاً'];

        if ($table === 'legal_entity_companies') $names = DB::table('companies')->whereIn('id', $names)->orderBy('name_ar')->pluck('name_ar')->all() ?: ['شركةٌ لم تعد هنا'];
        if ($table === 'connect_streams') $names = self::ofTheirSources($names);

        return implode('، ', array_slice($names, 0, 10)) . (count($names) > 10 ? '، وغيرُها. العدد: ' . count($names) : '');
    }

    /**
     * النوعُ وحدَه لا يقول من أين: «الطلبات» في كلِّ متجر.
     *
     * @param  list<string>  $names  المصدرُ|النوع
     * @return list<string>
     */
    private static function ofTheirSources(array $names): array
    {
        $its = array_map(static fn (string $one): array => explode('|', $one, 2), $names);
        $sources = DB::table('connect_sources')->whereIn('id', array_column($its, 0))->pluck('name', 'id');

        return array_map(static fn (array $one): string => Words::dataset($one[1]) . ' من «' . ($sources[$one[0]] ?? 'مصدرٍ لم يعد هنا') . '»', $its);
    }

    /** @param array<string, mixed> $r */
    private static function called(string $table, array $r): string
    {
        return $table === 'connect_streams' ? "{$r['connect_source_id']}|{$r['dataset']}" : (string) $r[self::RUNS[$table][3]];
    }

    /** أيعمل هذا الصفّ؟ @param array<string, mixed> $r */
    private static function runs(string $table, array $r): bool
    {
        [, $on, $keep] = self::RUNS[$table];

        return in_array((string) ($r[$keep[0]] ?? ''), $on, true) && (! isset(self::HELD[$table]) || ($r[self::HELD[$table]] ?? null) === null);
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
