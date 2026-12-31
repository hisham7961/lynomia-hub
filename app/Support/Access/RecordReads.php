<?php

namespace App\Support\Access;

use App\Models\User;
use App\Support\Platform\Api;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\Approvals\LooserApproval;
use App\Support\Platform\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * **من قرأ السجلَّ الحساس** (D-032): شخصٌ وسجلٌّ وساعةٌ في قيدٍ واحد، من الأبواب المذكورة في `DOORS`.
 *
 * الوحداتُ المتتبَّعة إعدادٌ (`audit.read_modules`) افتراضُه لا شيء، فلا كتابةَ ولا استعلامَ حتى تُختار وحدة. والقيدُ
 * يحمل أسماءَ ما عُرض لا قيمَه، ويراه على صفحة السجل من له رايةُ التدقيق والسجلُّ في نطاقه. وما لا يشمله (`GAPS`)
 * يُقال حيث يُعرض السجلّ: خلوُّه ليس نفياً لكلِّ قراءة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/TrailReaders.php (قيدُ سجلٍّ يقرؤه من له السجل)
 */
final class RecordReads
{
    /** الأبوابُ بأسمائها، وترتيبُها ترتيبُ العرض */
    public const DOORS = [
        'page' => 'صفحة السجل', 'form' => 'نموذج التعديل', 'list' => 'القائمة', 'export' => 'التصدير', 'print' => 'المستند المطبوع',
        'team' => 'دليل الفريق', 'legal' => 'المركز القانوني', 'reports' => 'قسم التقارير', 'costs' => 'التكاليف والربحية', 'payroll' => 'مسيّر الرواتب',
        'file' => 'مرفق', 'reveal' => 'كشف السرّ', 'approval' => 'طلب الموافقة عليه', 'audit' => 'سجل التدقيق', 'mobile' => 'الجوال', 'api' => 'واجهة التكامل',
        'ask' => 'اسأل Hub', 'portal' => 'بوابة العميل',
    ];

    /** ما لا يُسجَّل: شاشاتٌ تلخّص أو تجمع. يُكتب على السجلّ نفسِه وفي صفحة اختيار الوحدات وفي وصف الإعداد وفي ردِّ الجوال */
    public const GAPS = 'ما يظهر من السجل في اللوحات والملخّصات والبحث والقوائم التي تجمع أكثر من وحدة، ولا اسمُه داخل سجلٍّ آخر';

    /** أبوابٌ ترسم السرَّ نقاطاً، فلا يُكتب أنّ قارئها رآه */
    private const MASKED = ['page', 'form', 'list', 'export', 'print', 'ask', 'approval', 'portal'];

    /** شاشاتٌ لها بابُها (رايةُ المالية، ووحدةُ الرواتب): من دخلها رأى القيمةَ، فلا يُسقط اسمَها قيدُ حقلها في وحدتها */
    private const OWN_GATE = ['costs', 'payroll'];

    /** أقلُّ ما يُحفظ القيد */
    public const KEEP_MIN = 30;

    private const CHUNK = 500;

    // ── ما يُتتبَّع ──

    /** @return array<string, array{since:string, until:?string}> الوحداتُ التي سُجّلت قراءتُها يوماً ولم يمضِ عمرُ قيودها */
    public static function modules(): array
    {
        $out = [];
        foreach ((array) setting('audit.read_modules', []) as $module => $m) {
            if (! is_array($m) || empty($m['since']) || ! hub_mod((string) $module)) continue;
            $until = $m['until'] ?? null;
            if ($until !== null && Carbon::parse($until)->lt(Carbon::now()->subDays(self::keepDays()))) continue;
            $out[(string) $module] = ['since' => (string) $m['since'], 'until' => $until === null ? null : (string) $until];
        }

        return $out;
    }

    /** تُنادى لكلِّ سجلٍّ في القائمة، فيُقرأ الإعدادُ مرّةً في الطلب */
    public static function tracks(string $module): bool
    {
        $turn = self::turn();
        $turn->on ??= array_filter(self::modules(), fn (array $m) => $m['until'] === null);

        return isset($turn->on[$module]);
    }

    /** @return array<string, array<string, string>> ما يجوز اختيارُه بمجموعات القائمة. الحساباتُ لا تمرّ بمحرّك الوحدات فلا يُوعَد بتتبّعها */
    public static function choices(): array
    {
        $left = array_map(fn (array $d) => (string) ($d['label'] ?? $d['key']), array_diff_key(hub_modules(), ['users' => 1]));
        $out = [];
        foreach ((array) config('hub_nav', []) as $g) {
            $in = array_intersect_key($left, array_flip((array) $g['items']));
            if ($in) $out[(string) $g['g']] = $in;
            $left = array_diff_key($left, $in);
        }

        return $left ? $out + ['أخرى' => $left] : $out;
    }

    public static function keepDays(): int
    {
        return max(self::KEEP_MIN, (int) setting('retention.record_reads_days', 365));
    }

    /**
     * يُحفظ متى بدأ التسجيلُ ومتى توقّف: خلوُّ السجل من القرّاء قبل البدء ليس دليلاً على أن أحداً لم يقرأه.
     *
     * @param  list<string>  $modules
     */
    public static function track(array $modules, int $keepDays): void
    {
        $now = Carbon::now()->toDateTimeString();
        $set = $was = self::modules();
        foreach ($was as $k => $m) if ($m['until'] === null && ! in_array($k, $modules, true)) $set[$k]['until'] = $now;
        foreach ($modules as $k) if (! isset($was[$k]) || $was[$k]['until'] !== null) $set[$k] = ['since' => $now, 'until' => null];
        // من يُطفئ تسجيلَ القراءة أو يقصّر حفظَه يؤكّد هويّتَه قبل أن يُكتب شيء
        LooserApproval::confirm(['audit.read_modules' => $set, 'retention.record_reads_days' => max(self::KEEP_MIN, $keepDays)]);
        Settings::batch('security', function () use ($set, $was, $keepDays) {
            Settings::put('retention.record_reads_days', max(self::KEEP_MIN, $keepDays), 'security');
            if ($set != $was) Settings::put('audit.read_modules', $set, 'security');      // ترتيبُ مفاتيح JSON ليس تغييراً
        });
        self::turn()->on = null;
    }

    // ── الكتابة ──

    /**
     * عُرض السجلُّ لصاحب الجلسة من هذا الباب. يُجمع هنا ويُكتب حين يكتمل الردّ ({@see settle()}): صفحةٌ سقطت لم يقرأها أحد.
     *
     * @param  iterable<mixed>|string  $ids
     * @param  list<string>            $fields  مفاتيحُ ما عُرض من حقول الوحدة؛ وفارغةٌ لصفحةٍ تعرض ما لا يُعدّ بالحقل
     */
    public static function saw(string $module, iterable|string $ids, string $door, array $fields = [], ?User $by = null, bool $ownGate = false): void
    {
        if (! self::tracks($module)) return;
        $by ??= auth()->user();
        if (! $by instanceof User || ! $by->id) return;
        // ما حُجب عن القارئ لم يُعرض له وإن كان من حقول الباب، إلا بابٌ له بوّابتُه (الرواتبُ في المسيّر): يسمّي هو ما عرضه
        if (! $ownGate) $fields = array_values(array_filter($fields, fn (string $f) => ! FieldMask::hidden($module, $f, $by)));

        $turn = self::turn();
        $key = implode('|', [$by->id, $module, $door, implode(',', $fields)]);
        $turn->seen[$key] ??= ['by' => $by, 'module' => $module, 'door' => $door, 'fields' => $fields, 'ids' => []];
        foreach (is_string($ids) ? [$ids] : $ids as $id) if (filled($id)) $turn->seen[$key]['ids'][(string) $id] = true;
    }

    /**
     * سجلٌّ خرج في ردٍّ برمجيّ: ما بقي فيه بعد القناع هو ما قُرئ.
     *
     * @param  bool  $picked  اختار الطالبُ حقولَه (`?fields=`)، فمفاتيحُ الردّ مفاتيحُ الحقول لا أعمدتُها
     */
    public static function handed(array $def, array $out, bool $picked): void
    {
        $module = (string) ($def['key'] ?? '');
        if (! self::tracks($module)) return;
        $names = array_column(array_filter($def['fields'], fn (array $f) => array_key_exists($f[$picked ? 'key' : 'col'], $out)), 'key');
        self::saw($module, (string) ($out['id'] ?? ''), Api::requestSource() === 'mobile' ? 'mobile' : 'api', $names);
    }

    /**
     * ما تعرضه بوّابةُ العميل: الأعمدةُ المنتقاة هي ما رآه. يعيد ما أُعطي، فيُلفّ به القارئُ حيث يُعرض لا حيث يُتحقَّق به.
     *
     * @template T
     * @param  T  $rows  سجلٌّ أو سجلّات
     * @return T
     */
    public static function shown(string $module, mixed $rows): mixed
    {
        if (self::tracks($module)) {
            foreach ($rows instanceof Model ? [$rows] : $rows as $row) {
                $cols = array_keys($row->getAttributes());
                $names = array_column(array_filter(hub_mod($module)['fields'] ?? [], fn (array $f) => in_array($f['col'], $cols, true)), 'key');
                self::saw($module, (string) $row->getKey(), 'portal', $names);
            }
        }

        return $rows;
    }

    /** قراءةٌ خارجَ ردٍّ واحد (أداةُ «اسأل Hub» داخل بثٍّ أو طابور) تُكتب لحظتَها */
    public static function note(string $module, iterable|string $ids, string $door, array $fields = [], ?User $by = null): void
    {
        self::saw($module, $ids, $door, $fields, $by);
        self::write();
    }

    /** اكتمل الردُّ ولم يُرسل بعد: يُكتب ما عُرض فيه، ويُترك إن كان خطأً */
    public static function settle(Response $res): void
    {
        $turn = self::turn();
        if ($res->getStatusCode() < 400) self::write();
        $turn->seen = [];
        $turn->on = null;      // الطلبُ التالي في العملية نفسِها يقرأ الإعدادَ من جديد
    }

    /** ولا يُسقط عطلُ القيد صفحةً ثبت حقُّ قارئها: يُبلَّغ إلى مركز الأخطاء */
    private static function write(): void
    {
        $turn = self::turn();
        $all = $turn->seen;
        if ($all === []) return;
        $turn->seen = [];

        try {
            if (! SchemaCache::hasTable('record_reads')) return;   // نُشرت الشيفرةُ ولم تُهاجَر القاعدة
            $now = Carbon::now();
            foreach ($all as $one) {
                $names = self::names($one['by'], $one['module'], $one['door'], $one['fields']);
                foreach (array_chunk(array_map('strval', array_keys($one['ids'])), self::CHUNK) as $ids) {
                    self::put((string) $one['by']->id, $one['module'], $ids, $one['door'], $names, $now);
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @param list<string> $ids @param list<string> $names */
    private static function put(string $user, string $module, array $ids, string $door, array $names, Carbon $now): void
    {
        $key = ['user_id' => $user, 'module' => $module, 'read_hour' => $now->copy()->startOfHour()->toDateTimeString()];
        $entries = fn () => DB::table('record_reads')->where($key)->whereIn('record_id', $ids)->orderBy('id')->get(['id', 'record_id', 'doors', 'fields']);

        $known = $entries();
        $new = array_values(array_diff($ids, $known->pluck('record_id')->all()));
        if ($new) {
            $made = DB::table('record_reads')->insertOrIgnore(array_map(fn (string $id) => $key + ['record_id' => $id,
                'first_at' => $now->toDateTimeString(), 'doors' => $door, 'fields' => json_encode($names, JSON_UNESCAPED_UNICODE)], $new));
            // سبق إليه طلبٌ موازٍ للشخص نفسِه: قيدُه قائمٌ فيُزاد عليه
            if ($made < count($new)) $known = $entries();
        }

        $grow = $known->filter(fn ($e) => self::grown($e, $door, $names) !== null)->pluck('id')->all();
        if ($grow) DB::transaction(function () use ($grow, $door, $names) {
            $sets = [];
            foreach (DB::table('record_reads')->whereIn('id', $grow)->orderBy('id')->lockForUpdate()->get(['id', 'doors', 'fields']) as $e) {
                if ($set = self::grown($e, $door, $names)) $sets[json_encode($set)][] = $e->id;
            }
            foreach ($sets as $set => $of) DB::table('record_reads')->whereIn('id', $of)->update(json_decode($set, true));
        });
    }

    /** ما يصير إليه القيدُ بعد هذه القراءة، أو null إن لم تزد عليه شيئاً @return array{doors:string, fields:string}|null */
    private static function grown(object $e, string $door, array $names): ?array
    {
        $doors = explode(',', (string) $e->doors);
        $had = (array) json_decode((string) $e->fields, true);
        if (in_array($door, $doors, true) && ! array_diff($names, $had)) return null;
        $all = array_values(array_unique([...$had, ...$names]));
        sort($all);

        return ['doors' => implode(',', array_keys(array_intersect_key(self::DOORS, array_flip([...$doors, $door])))),
            'fields' => json_encode($all, JSON_UNESCAPED_UNICODE)];
    }

    /** المحجوبُ عن القارئ لا يُكتب أنه رآه، ولا السرُّ حيث يُرسم نقاطاً @return list<string> */
    private static function names(User $by, string $module, string $door, array $fields): array
    {
        if ($fields === []) return [];
        $def = hub_mod($module) ?? ['fields' => []];
        $may = array_column(array_filter(in_array($door, self::OWN_GATE, true) ? $def['fields'] : hub_visible_fields($by, $module, $def),
            fn (array $f) => ($f['type'] ?? '') !== 'sec' || ! in_array($door, self::MASKED, true)), 'key');
        $names = array_values(array_unique(array_intersect($may, $fields)));
        sort($names);

        return $names;
    }

    /** ما يُتتبَّع في هذا الطلب وما عُرض ولم يُكتب بعد — في الحاوية لا في ثابت: عاملٌ طويلُ العمر لا يخلط طلباً بطلب */
    private static function turn(): \stdClass
    {
        return app('hub.record_reads');
    }

    // ── القراءة ──

    /**
     * قرّاءُ سجلٍّ واحد، الأحدثُ أولاً، لمن له رايةُ التدقيق والسجلُّ في نطاقه — أو null لمن ليس له أو لوحدةٍ لم تُتتبَّع.
     * وحقلٌ محجوبٌ عن الناظر لا يُذكر له اسمُه.
     *
     * @return array{since:string, until:?string, keep_days:int, more:bool, rows:list<array{user_id:string, name:string, at:string, doors:array<string,string>, fields:array<string,string>}>}|null
     */
    public static function of(User $viewer, string $module, string $id, int $limit = 15): ?array
    {
        if (! hub_flag($viewer, 'audit') || ! hub_can($viewer, $module, 'v')) return null;
        $on = self::modules()[$module] ?? null;
        if ($on === null || ! SchemaCache::hasTable('record_reads')) return null;

        $def = hub_mod($module);
        $class = '\\App\\Models\\' . $def['model'];
        $mine = hub_scope(method_exists($class, 'trashed') ? $class::withTrashed() : $class::query(), $module, $viewer)->whereKey($id)->select('id');
        $rows = DB::table('record_reads as r')->leftJoin('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.module', $module)->where('r.record_id', $id)->whereIn('r.record_id', $mine)
            ->orderByDesc('r.read_hour')->orderByDesc('r.id')->limit($limit + 1)
            ->get(['r.user_id', 'u.name', 'r.first_at', 'r.doors', 'r.fields']);
        $labels = array_column(hub_visible_fields($viewer, $module, $def), 'label', 'key');

        return $on + ['keep_days' => self::keepDays(), 'more' => $rows->count() > $limit,
            'rows' => $rows->take($limit)->map(fn ($r) => [
                'user_id' => (string) $r->user_id,
                'name' => (string) ($r->name ?? 'حسابٌ محذوف'),
                'at' => (string) $r->first_at,
                'doors' => array_intersect_key(self::DOORS, array_flip(explode(',', (string) $r->doors))),
                'fields' => array_intersect_key($labels, array_flip((array) json_decode((string) $r->fields, true))),
            ])->values()->all()];
    }

    /** @return int ما قُصّ بعد عمره المعلن */
    public static function prune(): int
    {
        if (! SchemaCache::hasTable('record_reads')) return 0;
        $n = 0;
        do {
            $gone = DB::table('record_reads')->where('read_hour', '<', Carbon::now()->subDays(self::keepDays())->toDateTimeString())->limit(5000)->delete();
            $n += $gone;
        } while ($gone >= 5000);

        return $n;
    }
}
