<?php

namespace App\Support\Sources\Odoo;

use App\Models\Mirror\OdooCheck;
use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\Mirror\OdooSyncReject;
use App\Models\Mirror\OdooSyncRun;
use App\Models\OdooConnection;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Redactor;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **محرّكُ الاستيراد** لحسابٍ واحد: محدودُ الزمن، يستأنف من موضعه، ولا يكرّر صفّاً.
 *
 * الدورةُ لكلِّ كيان: تُفتح (`cursor_write_utc` = لحظةُ بدئها، و`window_from_utc` = ما قبل آخر دورةٍ بعشر دقائق)،
 * ثم تُقلَّب الصفحاتُ بالمعرّف (`cursor_odoo_id`)، ثم تُغلق فيصير `complete_through_utc` لحظةَ بدئها. والصفحةُ
 * ومؤشّرُها في معاملةٍ واحدة: القطعُ في أيِّ موضعٍ يعيد آخرَ صفحةٍ فقط.
 *
 * وبنودُ المستند المعدَّل تُطابَق معه في الدورة نفسِها (`dropLines`): حذفُ بندٍ يعدّل مستندَه.
 * والمحذوفُ في أودو لا يظهر في نافذة التعديل، فيكشفه **التطابقُ الدوريّ** (`sweep`): أرقامُ السجلات وأوقاتُها
 * دون حقولها، على دفعاتٍ بمؤشّرٍ مستقلّ (`<الكيان>#ids`).
 *
 * **والمجالات** (الدفاتر والمخزون والمشتريات) بعد المبيعات في كلِّ تشغيلة، ولكلِّ شركةٍ مفعَّلةٍ فيها مؤشّرُها
 * (`ledger@3`): شركةٌ تُفعَّل لاحقاً تبدأ من أوّلها ولا يمسّ ذلك ما اكتمل لغيرها. وللدفتر بعد سطوره دورةٌ على
 * **القيود** التي تبدّلت (`ledger@3#moves`): تُعاد سطورُ القيد كلُّها معاً، فرجوعُه مسودةً وحذفُ سطرٍ منه يصلان معاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Sync/SyncRunner.php (أُعيدت كتابتُه: مؤشّرٌ محفوظ P4، وإمساكُ
 * البند اليتيم P3، وSQL محمول) و PostSyncPasses.php (حالُ القيد على سطوره)
 */
final class MirrorSync
{
    public const PAGE = 300;
    public const INDEX_PAGE = 1000;

    /** ما يختاره المالكُ لاتصالٍ بعينه: صفحةُ السجلات ومهلةُ النداء، وحدودُهما */
    public const PAGE_RANGE = [50, 1000];
    public const TIMEOUT_RANGE = [10, 60];

    public const OVERLAP_MINUTES = 10;
    public const SWEEP_HOURS = 20;
    public const KEEP_RUNS_DAYS = 14;

    /** لا يُوسم محذوفاً أكثرُ من هذا في دفعةِ تطابقٍ واحدة: صلاحيةٌ ضُيّقت تبدو حذفاً */
    private const REMOVAL_FLOOR = ['orders' => 10, 'invoices' => 10, 'accounts' => 10, 'journals' => 10, 'taxes' => 10, 'payments' => 10, 'purchases' => 10];
    private const REMOVAL_FLOOR_LINES = 50;

    /** أودو يحذف سطرَ الكميّة حين تنفد: ما يبقى عندنا بعده مخزونٌ لا وجودَ له */
    private const SWEEP_HOURS_OF = ['stock' => 1];

    private const MOVES_PAGE = 100;

    /** @var ?array{odoo: int, id: string} الشركةُ التي يُقرأ لها الآن، وnull = شركاتُ الحساب معاً (المبيعات) */
    private ?array $lane = null;

    /** @var array<int, list<int>> الشركةُ ⇒ ما فوقها */
    private array $above = [];

    private OdooReader $reader;

    private MirrorMapper $mapper;

    private float $deadline;

    private function __construct(private readonly OdooConnection $conn, int $seconds, private readonly bool $allowRemoval)
    {
        $this->reader = new OdooReader($conn, min(self::timeout($conn), max(self::TIMEOUT_RANGE[0], $seconds)));
        $this->mapper = new MirrorMapper();
        $this->deadline = microtime(true) + $seconds;
    }

    /** مهلةُ النداء الواحد في الاستيراد. والشاشاتُ على مهلتها القصيرة */
    private static function timeout(OdooConnection $c): int
    {
        return $c->timeout_seconds === null ? 30 : min(self::TIMEOUT_RANGE[1], max(self::TIMEOUT_RANGE[0], $c->timeout_seconds));
    }

    private function pageOf(string $entity): int
    {
        return $this->conn->page_size === null ? (ReadModels::spec($entity)['page'] ?? self::PAGE) : min(self::PAGE_RANGE[1], max(self::PAGE_RANGE[0], $this->conn->page_size));
    }

    /** هل لهذا الحساب شركةٌ مربوطةٌ مفعَّلة؟ وإلا فلا نداءَ ولا استيراد */
    public static function wanted(OdooConnection $c): bool
    {
        return $c->active && ! DefaultConnection::stopped($c) && OdooCompany::query()->where('connection_id', $c->id)->whereNull('removed_at')
            ->whereIn('company_id', CompanyFeatures::onlyEnabled(MirrorScope::FEATURE))->exists();
    }

    /**
     * @return array{status: string, error: ?string, entities: array<string, array{status: string, read: int, error: ?string}>}
     *         `status`: done · partial (نفد الوقت) · failed · absent (غيرُ مثبّتٍ في أودو، للكيان) · busy (تشغيلةٌ أخرى جارية) · off (لا شركةَ مفعَّلة)
     */
    public static function run(OdooConnection $c, int $seconds, ?string $entity = null, bool $allowRemoval = false): array
    {
        if ($entity !== null) ReadModels::spec($entity);
        $off = ['status' => 'off', 'error' => null, 'entities' => []];
        if (! self::wanted($c)) return $off;

        return self::locked($c->id, $seconds + max(180, 6 * self::timeout($c)), function () use ($c, $seconds, $entity, $allowRemoval, $off) {
            $c = self::current($c);

            return $c !== null && self::wanted($c) ? (new self($c, $seconds, $allowRemoval))->all($entity) : $off;
        });
    }

    /**
     * الصفُّ كما هو **تحت القفل**: قد عُطّل أو مُسح أو بُدّل مفتاحُه بين قراءته وأخذ القفل. واتصالُ الإعدادات قد
     * تبدّل خادمُه من شاشتها، فيخرج ما استُورد من القديم قبل أن يُكتب عليه من الجديد.
     */
    private static function current(OdooConnection $c): ?OdooConnection
    {
        $c = OdooConnection::query()->where('active', true)->find($c->id);
        if ($c === null || ! $c->fromSettings() || ! DefaultConnection::moved($c)) return $c;
        self::retireSource(DefaultConnection::fresh($c));
        DefaultConnection::noteMoved();

        return $c;
    }

    /** يكتشف شركاتِ الحساب دون استيراد — للمالك قبل الربط. لا يحتاج تفعيلاً @return array{status: string, error: ?string, entities: array} */
    public static function discover(OdooConnection $c): array
    {
        return self::locked($c->id, 210, function () use ($c) {
            $c = self::current($c);
            if ($c === null) return ['status' => 'failed', 'error' => 'لم يعد الاتصالُ موجوداً، أو عُطّل', 'entities' => []];
            try {
                (new self($c, 30, false))->companies();
            } catch (OdooFailure $e) {
                return ['status' => 'failed', 'error' => $e->getMessage(), 'entities' => []];
            }

            return ['status' => 'done', 'error' => null, 'entities' => []];
        });
    }

    public static function hasData(string $connectionId): bool
    {
        return OdooCompany::query()->where('connection_id', $connectionId)->exists();
    }

    /**
     * يحفظ اتصالاً تبدّل خادمُه أو قاعدتُه: المعرّفاتُ نفسُها صارت لسجلاتٍ أخرى. تخرج الصفوفُ القديمة من الأرقام،
     * ويُلغى ربطُ الشركات، ويبدأ الاستيرادُ من أوّله. وتحت القفل، كي لا تكتب تشغيلةٌ جاريةٌ من الخادم القديم بعده.
     *
     * @return bool false = تشغيلةٌ جارية، ولم يُحفظ شيء
     */
    public static function moveSource(OdooConnection $c): bool
    {
        return self::locked($c->id, 240, function () use ($c) {
            self::retireSource($c);

            return ['status' => 'done', 'error' => null, 'entities' => []];
        })['status'] === 'done';
    }

    /** يُستدعى تحت القفل وحدَه */
    private static function retireSource(OdooConnection $c): void
    {
        DB::transaction(function () use ($c) {
            $c->save();
            $gone = ['removed_at' => now(), 'updated_at' => now()];
            foreach (ReadModels::FIGURES as $e) DB::table(ReadModels::spec($e)['table'])->where('connection_id', $c->id)->whereNull('removed_at')->update($gone);
            foreach (ReadModels::ofAreas() as $e) DB::table(ReadModels::spec($e)['table'])->where('connection_id', $c->id)->whereNull('removed_at')->update($gone);
            // والأسماءُ تُمحى: ليست أثراً لرقم، وبقاؤها يُلبس عميلَ الخادم الجديد اسمَ القديم
            foreach (['products', 'uoms', 'partners'] as $e) DB::table(ReadModels::spec($e)['table'])->where('connection_id', $c->id)->delete();
            OdooCompany::query()->where('connection_id', $c->id)->update($gone + ['company_id' => null, 'mapped_by' => null, 'mapped_at' => null]);
            OdooSyncCursor::query()->where('connection_id', $c->id)->delete();
            OdooSyncReject::query()->where('connection_id', $c->id)->delete();
            OdooCheck::query()->where('connection_id', $c->id)->delete();
        });
    }

    /** أيجري استيرادٌ لهذا الحساب الآن؟ يُسأل قبل ما لا يصحّ معه، والقفلُ نفسُه يحكم عند التنفيذ */
    public static function running(string $connectionId): bool
    {
        return self::locked($connectionId, 5, fn () => ['status' => 'done'])['status'] === 'busy';
    }

    /**
     * ينفّذ العملَ والحسابُ له وحدَه: لا استيرادَ ولا تبديلَ خادمٍ ولا مسحَ معه.
     *
     * @param  int  $seconds  أطولُ ما قد يبقى القفل: يتجاوز زمنَ العمل بما يكفي أطولَ خطوةٍ فيه، فقفلُ تشغيلةٍ قُتلت يزول وحدَه
     * @param  callable(): array  $work
     * @return array ما أعاده العمل، أو `status: busy`
     */
    public static function locked(string $connectionId, int $seconds, callable $work): array
    {
        $lock = self::lock($connectionId, $seconds);
        if (! $lock->get()) return ['status' => 'busy', 'error' => 'تشغيلةٌ أخرى جاريةٌ لهذا الحساب', 'entities' => []];
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /** قفلُ الحساب نفسُه لمن يُبقيه حول عملٍ أطول ({@see ConnectionRestore::alone()}) */
    public static function lock(string $connectionId, int $seconds): \Illuminate\Contracts\Cache\Lock
    {
        return Cache::lock('odoo-sync:' . $connectionId, $seconds);
    }

    private function all(?string $only): array
    {
        OdooSyncRun::query()->where('connection_id', $this->conn->id)->where('status', 'running')
            ->update(['status' => 'partial', 'error' => 'انقطعت التشغيلة', 'finished_at' => now()]);
        OdooSyncRun::query()->where('connection_id', $this->conn->id)->where('started_at', '<', now()->subDays(self::KEEP_RUNS_DAYS))->delete();

        $wanted = $only === null ? array_keys(ReadModels::SPECS) : [$only];
        $entities = array_values(array_intersect($wanted, self::shared($this->conn->id)));
        $out = $lanes = [];
        $stop = $this->record('companies', $out, fn (OdooSyncRun $run) => $this->companies($run));
        if ($stop === null && $out['companies']['status'] !== 'failed') {
            foreach ($entities as $e) {
                if ($this->late()) break;
                $stop = $this->record($e, $out, fn (OdooSyncRun $run) => $e === 'partners' ? $this->partners($run) : $this->pass($e, $run));
                if ($stop !== null) break;
            }
            $this->fillTotals();
            foreach ($stop === null ? array_intersect(ReadModels::FIGURES, $entities) : [] as $e) {
                if ($this->late()) break;
                if (($stop = $this->sweepIfDue($e, $out)) !== null) break;
            }
            $lanes = $this->lanes(array_values(array_intersect(ReadModels::ofAreas(), $wanted)));
            foreach ($stop === null ? $lanes : [] as [$e, $company]) {
                if ($this->late()) break;
                $stop = $this->lane($e, $company, $out);
                if ($stop !== null) break;
            }
        }
        $states = array_column($out, 'status');
        $error = $stop;
        foreach ($out as $r) $error ??= $r['error'];
        $all = [...$entities, ...array_map(fn (array $l) => $l[0] . '@' . $l[1]['odoo'], $lanes)];

        return ['status' => in_array('failed', $states, true) ? 'failed'
            : (in_array('partial', $states, true) || $this->unread($all, $out) ? 'partial' : 'done'), 'error' => $error, 'entities' => $out];
    }

    /** ما يُقرأ لشركات الحساب معاً. وما كان لمجالٍ لم يُفعَّل لأيٍّ منها لا يُسأل عنه @return list<string> */
    public static function shared(string $connectionId): array
    {
        return array_values(array_filter(array_diff(array_keys(ReadModels::SPECS), ReadModels::ofAreas()),
            fn (string $e) => ($for = ReadModels::spec($e)['for'] ?? null) === null || self::companiesOf($connectionId, $for)->isNotEmpty()));
    }

    /** أوامرُ لم يُحسب مجموعُ بنودها بعد (بلا بنود، أو من قبل هذا العمود) */
    private function fillTotals(): void
    {
        while (! $this->late()) {
            $ids = DB::table('odoo_sales_orders')->whereIn('odoo_company_id', array_column($this->mapper->companies, 'id'))->whereIn('state', ['sale', 'done'])->whereNull('lines_subtotal')
                ->limit(500)->pluck('id')->all();
            if ($ids === []) return;
            OrderTotals::of($ids);
        }
    }

    /** كياناتٌ لم يبلغها الوقت */
    private function unread(array $entities, array $out): bool
    {
        return array_diff($entities, array_keys($out)) !== [];
    }

    /**
     * ما يُقرأ من المجالات: كلُّ كيانٍ لكلِّ شركةٍ مفعَّلةٍ في مجاله. والمكتملُ أوّلاً، فتاريخُ شركةٍ جديدةٍ لا يؤخّر
     * تحديثَ غيرها.
     *
     * @param  list<string>  $entities
     * @return list<array{0: string, 1: array{odoo: int, id: string}}>
     */
    private function lanes(array $entities): array
    {
        $lanes = [];
        foreach ($entities as $i => $e) {
            foreach (self::companiesOf($this->conn->id, (string) (ReadModels::spec($e)['area'] ?? '')) as $c) $lanes[] = [$e, ['odoo' => (int) $c->odoo_id, 'id' => (string) $c->id], $i];
        }
        $done = OdooSyncCursor::query()->where('connection_id', $this->conn->id)->whereNotNull('first_completed_at')->pluck('entity')->flip();
        usort($lanes, fn (array $a, array $b) => [! isset($done["{$a[0]}@{$a[1]['odoo']}"]), $a[2], $a[1]['odoo']] <=> [! isset($done["{$b[0]}@{$b[1]['odoo']}"]), $b[2], $b[1]['odoo']]);

        return array_map(fn (array $l) => [$l[0], $l[1]], $lanes);
    }

    /** شركاتُ هذا الحساب المربوطةُ المفعَّلةُ في المجال، وقدرةُ المبيعات شرطٌ فيه كما في `MirrorScope` @return \Illuminate\Support\Collection<int, OdooCompany> */
    public static function companiesOf(string $connectionId, string $area): \Illuminate\Support\Collection
    {
        $on = CompanyFeatures::onlyEnabled(MirrorScope::AREAS[$area]['feature'], CompanyFeatures::onlyEnabled(MirrorScope::FEATURE));

        return OdooCompany::query()->where('connection_id', $connectionId)->whereNull('removed_at')->whereIn('company_id', $on)->orderBy('odoo_id')->get();
    }

    /**
     * دورةُ كيانٍ لشركةٍ واحدة وتطابقُه: كلُّ قراءةٍ وكتابةٍ فيها لها وحدَها.
     *
     * @param  array{odoo: int, id: string}  $company
     * @param  array<string, array{status: string, read: int, error: ?string}>  $out
     */
    private function lane(string $entity, array $company, array &$out): ?string
    {
        $this->lane = $company;
        $this->mapper->lane = $this->mapper->companies[$company['odoo']] ?? null;
        $this->reader->forCompanies([$company['odoo']], $this->above[$company['odoo']] ?? []);
        try {
            $stop = $this->record($this->key($entity), $out, fn (OdooSyncRun $run) => $this->pass($entity, $run));

            return $stop ?? ($this->late() ? null : $this->sweepIfDue($entity, $out));
        } finally {
            $this->lane = $this->mapper->lane = null;
            $this->reader->forCompanies(array_keys($this->mapper->companies));
        }
    }

    /** اسمُ مؤشّر الكيان في موضعنا الآن */
    private function key(string $entity): string
    {
        return $this->lane === null ? $entity : $entity . '@' . $this->lane['odoo'];
    }

    /**
     * يسجّل تشغيلةَ كيانٍ ونتيجتَها. والعطلُ يخصّ كيانَه وحده إلا عطلَ الاتصال: يعيد رسالتَه فتقف البقيّة.
     *
     * @param  array<string, array{status: string, read: int, error: ?string}>  $out
     * @param  callable(OdooSyncRun): bool  $work  true = اكتمل
     */
    private function record(string $entity, array &$out, callable $work): ?string
    {
        $run = new OdooSyncRun(['connection_id' => $this->conn->id, 'entity' => $entity, 'status' => 'running', 'started_at' => now(),
            'read_count' => 0, 'created_count' => 0, 'updated_count' => 0, 'skipped_count' => 0]);
        $run->save();
        $stop = null;
        try {
            $run->status = $work($run) ? 'done' : 'partial';
        } catch (\Throwable $e) {
            $ours = $e instanceof OdooFailure;
            if ($ours && $e->kind === OdooFailure::MISSING_MODEL) {
                $this->absent($entity, $run, $out);

                return null;
            }
            // رسالةُ قاعدة البيانات قد تحمل قيمَ الصفّ: لا يُحفظ منها إلا نوعُها، والتفصيلُ في مركز الأخطاء
            $message = $ours ? $e->getMessage() : 'خطأٌ داخليّ في الاستيراد (' . class_basename($e) . ')';
            if (! $ours) \App\Support\Ops\ErrorLog::capture('php', 'استيراد أودو ' . $entity . ': ' . Redactor::sql($e->getMessage()), $e->getFile(), $e->getLine());
            $run->status = 'failed';
            $run->error = mb_substr(Redactor::text($message), 0, 500);
            if ($entity !== 'companies') {
                $cur = $this->cursor($entity);
                $cur->forceFill(['failures' => $cur->failures + 1, 'last_error' => $run->error])->save();
            }
            if ($ours && $e->stopsTheConnection()) $stop = $run->error;
        }
        $run->finished_at = now();
        $run->save();
        $out[$entity] = ['status' => $run->status, 'read' => (int) $run->read_count, 'error' => $run->error];

        return $stop;
    }

    /**
     * نموذجٌ لا وجودَ له في تلك القاعدة: تطبيقُه غيرُ مثبّت. ليس عطلاً ولا «لا سجلات»، ويُسأل عنه من جديدٍ كلَّ مرّة.
     *
     * @param  array<string, array{status: string, read: int, error: ?string}>  $out
     */
    private function absent(string $entity, OdooSyncRun $run, array &$out): void
    {
        $this->cursor($entity)->forceFill(['absent_at' => now(), 'failures' => 0, 'last_error' => null])->save();
        $run->forceFill(['status' => 'absent', 'finished_at' => now()])->save();
        $out[$entity] = ['status' => 'absent', 'read' => 0, 'error' => null];
    }

    private function late(): bool
    {
        return microtime(true) >= $this->deadline;
    }

    /* ───────────── الشركات ───────────── */

    private function companies(?OdooSyncRun $run = null): bool
    {
        $rows = $this->reader->companies();
        $live = OdooCompany::query()->where('connection_id', $this->conn->id)->whereNull('removed_at')->pluck('odoo_id')->map('intval')->all();
        $ids = array_column($rows, 'id');
        $now = now()->format('Y-m-d H:i:s');
        $put = array_map(fn (array $r) => $this->envelope($r['id'], $now) + [
            'name' => OdooValue::string($r['name'] ?? null) ?? '#' . $r['id'],
            'currency_code' => OdooValue::currency($r['currency_id'] ?? null),
            'source_write_utc' => MirrorMapper::at($r['write_date'] ?? null),
        ], $rows);

        DB::transaction(function () use ($put, $ids, $live, $now) {
            $this->upsert('odoo_companies', $put);
            OdooCompany::query()->where('connection_id', $this->conn->id)->whereNotIn('odoo_id', $ids)->whereNull('removed_at')->update(['removed_at' => $now]);
            // شركةٌ ظهرت بعد أن بدأ الاستيراد: سجلاتُها القديمة خارج نافذة التعديل، فيُعاد من الأوّل.
            // وحتى يكتمل فالأرقامُ «غيرُ متاحة» لا ناقصة.
            if (array_diff($ids, $live) !== []) {
                OdooSyncCursor::query()->where('connection_id', $this->conn->id)->whereIn('entity', ReadModels::FIGURES)->update([
                    'cursor_write_utc' => null, 'cursor_odoo_id' => null, 'window_from_utc' => null, 'complete_through_utc' => null, 'first_completed_at' => null]);
            }
        });

        foreach (OdooCompany::query()->where('connection_id', $this->conn->id)->whereNull('removed_at')->orderBy('odoo_id')->get() as $c) {
            $this->mapper->companies[(int) $c->odoo_id] = ['id' => $c->id, 'currency' => $c->currency_code];
        }
        $this->reader->forCompanies(array_keys($this->mapper->companies));
        $up = array_column(array_map(fn (array $r) => [$r['id'], OdooValue::id($r['parent_id'] ?? null)], $rows), 1, 0);
        foreach (array_keys($up) as $id) {
            $this->above[$id] = [];
            // فرعٌ من شركة: حساباتُها حساباتُه. والحدُّ حارسٌ من دائرةٍ في البيانات
            for ($p = $up[$id]; $p !== null && $p !== $id && ! in_array($p, $this->above[$id], true) && count($this->above[$id]) < 20; $p = $up[$p] ?? null) $this->above[$id][] = $p;
        }
        $run?->forceFill(['read_count' => count($rows)]);

        return true;
    }

    /* ───────────── الدورة ───────────── */

    /** @param null|callable(list<array<string, mixed>>): list<array<string, mixed>> $keep  تصفيةٌ قبل الحفظ */
    private function pass(string $entity, OdooSyncRun $run, ?callable $keep = null): bool
    {
        $cur = $this->cursor($this->key($entity));
        $moves = $entity === 'ledger' ? $this->cursor($this->key($entity) . '#moves') : null;
        $size = $this->pageOf($entity);
        if ($cur->cursor_write_utc === null) {
            // قراءةٌ أقدمُ من حقولها الحاليّة تُعاد من أوّلها، ويبقى المكتملُ مكتملاً حتى تنتهي
            $again = $cur->complete_through_utc === null || (ReadModels::spec($entity)['whole'] ?? false) || (int) $cur->transform_version < ReadModels::version($entity)
                || $cur->lacks !== null && $this->lacks($entity) === null;
            $cur->forceFill([
                'cursor_write_utc' => self::nowUtc(), 'cursor_odoo_id' => 0,
                'window_from_utc' => $again ? null : self::back((string) $cur->complete_through_utc),
                // نسخةُ من فتحها لا من يختمها: دورةٌ بدأت قبل ترقيةٍ قرأت بحقولٍ أقدم، فتُعاد بعد أن تنتهي
                'transform_version' => ReadModels::version($entity),
            ] + (hub_has_col('odoo_sync_cursors', 'complete_version') ? ['complete_version' => $cur->complete_version ?? ($cur->complete_through_utc === null ? null : $cur->transform_version)] : []))->save();
            $moves?->forceFill(['cursor_write_utc' => null])->save();
        }
        $this->retryHeld($entity, $run);
        $close = fn (?int $total = null) => [
            'complete_through_utc' => $cur->cursor_write_utc, 'cursor_write_utc' => null, 'cursor_odoo_id' => null, 'window_from_utc' => null,
            'first_completed_at' => $cur->first_completed_at ?? now()->format('Y-m-d H:i:s'), 'absent_at' => null,
        ] + (hub_has_col('odoo_sync_cursors', 'complete_version') ? ['complete_version' => $cur->transform_version, 'lacks' => $this->lacks($entity)] : []) + ($total === null ? [] : ['source_count' => $total]);
        if ($moves !== null && $moves->cursor_write_utc !== null) return $this->movedEntries($cur, $moves, $close, $run);

        do {
            $records = $this->reader->page($entity, (int) $cur->cursor_odoo_id, $cur->window_from_utc, $size);
            $last = count($records) < $size;
            $total = $last && $cur->first_completed_at === null && $entity !== 'partners' ? $this->reader->count($entity) : null;
            $run->read_count += count($records);
            $next = $last && $moves === null ? $close($total) : ['cursor_odoo_id' => $records === [] ? (int) $cur->cursor_odoo_id : $records[array_key_last($records)]['id']]
                + ($total === null ? [] : ['source_count' => $total]);
            $gone = $cur->window_from_utc === null ? [] : ($entity === 'ledger' ? $this->unmatched(array_column($records, 'id')) : $this->droppedLines($entity, array_column($records, 'id')));
            $this->ingest($entity, $keep ? $keep($records) : $records, $run, function () use ($cur, $next, $gone, $last, $moves) {
                $this->retire($gone);
                // انتهت السطور: يبدأ دورُ القيود التي تبدّلت، وفي أوّل استيرادٍ ما تبدّل أثناءه
                if ($last) $moves?->forceFill(['cursor_write_utc' => $cur->cursor_write_utc, 'cursor_odoo_id' => 0,
                    'window_from_utc' => $cur->window_from_utc ?? self::back((string) $cur->cursor_write_utc)])->save();
                $cur->forceFill($next + ['failures' => 0, 'last_error' => null])->save();
            });
        } while (! $last && ! $this->late());

        return $last && ($moves === null || ! $this->late() && $this->movedEntries($cur, $moves, $close, $run));
    }

    /** حقلُ الربط بالأمر إن لم تعلنه هذه القاعدة */
    private function lacks(string $entity): ?string
    {
        $link = ReadModels::spec($entity)['link'] ?? null;

        return $link === null || $this->reader->has($entity, $link) ? null : $link;
    }

    /**
     * القيودُ التي تبدّلت: تُعاد سطورُ كلٍّ منها كاملةً في معاملةٍ واحدة، وما لم يعد فيه يخرج. حالُ القيد يُكتب عليه
     * هو، فلا يُعوَّل على أن أودو عدّل وقتَ السطر معه.
     *
     * @param  callable(): array<string, mixed>  $close
     */
    private function movedEntries(OdooSyncCursor $cur, OdooSyncCursor $moves, callable $close, OdooSyncRun $run): bool
    {
        do {
            $page = $this->reader->page('ledger_moves', (int) $moves->cursor_odoo_id, $moves->window_from_utc, self::MOVES_PAGE);
            $last = count($page) < self::MOVES_PAGE;
            $ids = array_column($page, 'id');
            $lines = [];
            $after = 0;
            while ($ids !== []) {
                $some = $this->reader->children('ledger', $ids, $after, self::INDEX_PAGE);
                $lines = [...$lines, ...$some];
                if (count($some) < self::INDEX_PAGE) break;
                $after = end($some)['id'];
            }
            $run->read_count += count($page) + count($lines);
            $here = $ids === [] ? [] : $this->mine('odoo_ledger_lines')->whereIn('move_odoo_id', $ids)->whereNull('removed_at')->pluck('id', 'odoo_id')->all();
            $gone = array_diff_key($here, array_flip(array_column($lines, 'id')));
            $drop = $this->unmatched(array_values(array_unique([...array_keys($here), ...array_column($lines, 'id')])));
            if (! $this->tooMany('ledger', count($gone), count($here))) $drop['odoo_ledger_lines'] = array_values($gone);
            $next = $last ? null : ['cursor_odoo_id' => end($ids)];
            $this->ingest('ledger', $lines, $run, function () use ($cur, $moves, $drop, $next, $close) {
                $this->retire($drop);
                $moves->forceFill($next ?? ['cursor_write_utc' => null, 'cursor_odoo_id' => null, 'window_from_utc' => null])->save();
                $cur->forceFill(($next === null ? $close() : []) + ['failures' => 0, 'last_error' => null])->save();
            });
        } while (! $last && ! $this->late());

        return $last;
    }

    /**
     * تسوياتٌ عندنا لهذه السطور فُكّت في أودو: التسويةُ المفكوكةُ تُحذف ولا يبقى منها ما يُقرأ في نافذة التعديل.
     *
     * @param  list<int>  $lines
     * @return array<string, list<string>>
     */
    private function unmatched(array $lines): array
    {
        $here = [];
        foreach (array_chunk($lines, 500) as $some) {
            foreach (['debit_line_odoo_id', 'credit_line_odoo_id'] as $side) {
                $here += $this->mine('odoo_reconciles')->whereIn($side, $some)->whereNull('removed_at')->pluck('id', 'odoo_id')->all();
            }
        }
        $gone = $here;
        foreach (array_chunk(array_keys($here), self::INDEX_PAGE) as $ids) {
            foreach ($this->reader->pick('reconciles', [['id', 'in', $ids]], [], 0, count($ids)) as $r) unset($gone[$r['id']]);
        }

        return $gone === [] || $this->tooMany('reconciles', count($gone), count($here)) ? [] : ['odoo_reconciles' => array_values($gone)];
    }

    /** غيابٌ يفوق الحدّ يبدو صلاحيةً ضُيّقت لا حذفاً */
    private function tooMany(string $entity, int $gone, int $of): bool
    {
        return ! $this->allowRemoval && $gone > max(self::REMOVAL_FLOOR[$entity] ?? self::REMOVAL_FLOOR_LINES, intdiv($of, 5));
    }

    /** @param array<string, list<string>> $gone الجدولُ ⇒ معرّفاتُ صفوفنا */
    private function retire(array $gone): void
    {
        foreach ($gone as $table => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) DB::table($table)->whereIn('id', $chunk)->update(['removed_at' => now(), 'updated_at' => now()]);
            if ($table === 'odoo_sales_order_lines') $this->totalsOfLines(DB::table($table), 'id', $ids);
        }
    }

    /** @param list<int|string> $ids */
    private function totalsOfLines(\Illuminate\Database\Query\Builder $lines, string $col, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $some) OrderTotals::of((clone $lines)->whereIn($col, $some)->distinct()->pluck('order_id')->map('strval')->all());
    }

    /**
     * بنودٌ عندنا لهذه المستندات المعدَّلة ولم تعد في أودو. وما فاق حدَّ التطابق يُترك له: قد يكون صلاحيةً ضُيّقت.
     *
     * @param  list<int>  $changed
     * @return array<string, list<string>> الجدولُ ⇒ معرّفاتُ صفوفنا
     */
    private function droppedLines(string $entity, array $changed): array
    {
        [$lines, $ref] = ReadModels::LINES[$entity] ?? [null, null];
        if ($lines === null || $changed === []) return [];
        $table = ReadModels::spec($lines)['table'];
        $here = DB::table($table . ' as l')->join(ReadModels::spec($entity)['table'] . ' as d', 'd.id', '=', 'l.' . $ref)
            ->where('d.connection_id', $this->conn->id)->whereIn('d.odoo_id', $changed)->whereNull('l.removed_at')->pluck('l.id', 'l.odoo_id')->all();
        if ($here === []) return [];
        $there = [];
        $after = 0;
        do {
            $ids = $this->reader->linesOf($lines, $changed, $after, self::INDEX_PAGE);
            foreach ($ids as $id) $there[$id] = true;
            $after = $ids === [] ? $after : max($ids);
        } while (count($ids) === self::INDEX_PAGE);
        $gone = array_values(array_diff_key($here, $there));

        return $gone === [] || $this->tooMany($lines, count($gone), count($here)) ? [] : [$table => $gone];
    }

    /** ما أُمسك في تشغيلاتٍ سابقة: يُسأل عنه برقمه. وما لم يعد في أودو يسقط من القائمة */
    private function retryHeld(string $entity, OdooSyncRun $run): void
    {
        $ids = $this->rejects($entity)->orderBy('last_tried_at')->orderBy('odoo_id')->limit(min(self::PAGE, $this->pageOf($entity)))->pluck('odoo_id')->map('intval')->all();
        if ($ids === []) return;
        $records = $this->reader->byIds($entity, $ids);
        $run->read_count += count($records);
        $this->ingest($entity, $records, $run);
        $this->rejects($entity)->whereIn('odoo_id', array_diff($ids, array_column($records, 'id')))->delete();
    }

    /** ما أُمسك من الكيان في موضعنا: للمجالات صفوفُ شركتها وحدَها */
    private function rejects(string $entity): \Illuminate\Database\Eloquent\Builder
    {
        return OdooSyncReject::query()->where('connection_id', $this->conn->id)->where('entity', $entity)
            ->when($this->lane !== null, fn ($q) => $q->where('odoo_company_id', $this->lane['id'] ?? null));
    }

    /**
     * يحفظ دفعةً ومؤشّرَها معاً. والصفُّ المرفوضُ يُمسك وحده.
     *
     * @param  list<array<string, mixed>>  $records
     */
    private function ingest(string $entity, array $records, ?OdooSyncRun $run = null, ?callable $advance = null): void
    {
        $spec = ReadModels::spec($entity);
        if (isset($spec['parent'])) $this->bringParents($spec['parent'], $records, ReadModels::PARENT_FIELD[$entity], $run);
        if ($entity === 'ledger') $this->kindsOfMoves($records);
        if ($entity === 'reconciles') $this->daysOfLines($records);

        $now = now()->format('Y-m-d H:i:s');
        $rows = $held = $whose = [];
        foreach ($records as $r) {
            try {
                $rows[$r['id']] = $this->envelope($r['id'], $now, ReadModels::version($entity)) + $this->mapper->map($entity, $r);
            } catch (RowRejected $e) {
                $held[$r['id']] = $e->reason;
            }
        }
        foreach ($records as $r) $whose[$r['id']] = $rows[$r['id']]['odoo_company_id'] ?? $this->lane['id'] ?? $this->mapper->companies[OdooValue::id($r['company_id'] ?? null) ?? 0]['id'] ?? null;
        DB::transaction(function () use ($spec, $entity, $rows, $held, $whose, $now, $run, $advance) {
            $had = 0;
            $orders = [];   // أوامرُ هذه البنود قبل الكتابة وبعدها: البندُ قد ينتقل من أمرٍ إلى أمر
            foreach (array_chunk(array_keys($rows), 500) as $ids) {
                $had += $this->mine($spec['table'])->whereIn('odoo_id', $ids)->count();
                if ($entity === 'order_lines') array_push($orders, ...$this->mine($spec['table'])->whereIn('odoo_id', $ids)->distinct()->pluck('order_id')->map('strval')->all());
            }
            $held += $this->write($spec['table'], $rows);
            if ($entity === 'order_lines') OrderTotals::of([...$orders, ...array_column(array_diff_key($rows, $held), 'order_id')]);
            $this->hold($entity, $held, $whose, array_keys(array_diff_key($rows, $held)), $now);
            if ($run) {
                $run->updated_count += $had;
                $run->created_count += max(0, count($rows) - $had - count(array_intersect_key($held, $rows)));
                $run->skipped_count += count($held);
            }
            if ($advance) $advance();
        });
    }

    /** حتى أودو ١٥ لا يقول السطرُ نوعَ قيده، فيُسأل القيد @param list<array<string, mixed>> $lines */
    private function kindsOfMoves(array $lines): void
    {
        $this->mapper->moveTypes = [];
        if ($lines === [] || $this->reader->has('ledger', 'move_type')) return;
        $ids = array_values(array_unique(array_filter(array_map(fn ($r) => OdooValue::id($r['move_id'] ?? null), $lines))));
        foreach (array_chunk($ids, self::INDEX_PAGE) as $some) {
            foreach ($this->reader->byIds('ledger_moves', $some) as $m) $this->mapper->moveTypes[$m['id']] = OdooValue::string($m['move_type'] ?? null, 24);
        }
    }

    /** أيّامُ سطور التسويات التي لم يقل أودو تاريخَها @param list<array<string, mixed>> $records */
    private function daysOfLines(array $records): void
    {
        $ids = [];
        foreach ($records as $r) if (OdooValue::day($r['max_date'] ?? null) === null) array_push($ids, OdooValue::id($r['debit_move_id'] ?? null), OdooValue::id($r['credit_move_id'] ?? null));
        $this->mapper->lineDays = [];
        foreach (array_chunk(array_values(array_unique(array_filter($ids))), 500) as $some) {
            $this->mapper->lineDays += DB::table('odoo_ledger_lines')->where('connection_id', $this->conn->id)->whereIn('odoo_id', $some)->whereNotNull('entry_day')
                ->pluck('entry_day', 'odoo_id')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        }
    }

    /** صفوفُ هذا الحساب في جدول، وفي المجالات صفوفُ شركتها وحدَها */
    private function mine(string $table): \Illuminate\Database\Query\Builder
    {
        return DB::table($table)->where('connection_id', $this->conn->id)->when($this->lane !== null, fn ($q) => $q->where('odoo_company_id', $this->lane['id'] ?? null));
    }

    /** البندُ قد يسبق مستندَه إلى نافذتنا: يُجلب المستندُ برقمه الآن بدل أن يُتخطّى البند */
    private function bringParents(string $parent, array $records, string $ref, ?OdooSyncRun $run): void
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($r) => OdooValue::id($r[$ref] ?? null), $records))));
        $this->mapper->parents = $this->parents($parent, $ids);
        $missing = array_values(array_diff($ids, array_keys($this->mapper->parents)));
        if ($missing === []) return;
        $found = $this->reader->byIds($parent, $missing);
        if ($found === []) return;
        if ($run) $run->read_count += count($found);
        $this->ingest($parent, $found);
        $this->mapper->parents += $this->parents($parent, $missing);
    }

    /** @return array<int, array{id: string, company: string, currency: string}> */
    private function parents(string $entity, array $ids): array
    {
        return $ids === [] ? [] : DB::table(ReadModels::spec($entity)['table'])->where('connection_id', $this->conn->id)->whereIn('odoo_id', $ids)->whereNull('removed_at')
            ->get(['id', 'odoo_id', 'odoo_company_id', 'currency_code'])
            ->mapWithKeys(fn ($r) => [(int) $r->odoo_id => ['id' => $r->id, 'company' => $r->odoo_company_id, 'currency' => $r->currency_code]])->all();
    }

    /* ───────────── العملاء: من ورد في مستندٍ مستورد وحده ───────────── */

    /** لا تُنسخ دفترُ العناوين كلُّه: يُجلب من له أمرٌ أو فاتورة، ثم تُتابَع تعديلاتُ المعروفين */
    private function partners(OdooSyncRun $run): bool
    {
        while (($ids = $this->unknownPartners()) !== []) {
            if ($this->late()) return false;
            $records = $this->reader->byIds('partners', $ids);
            $run->read_count += count($records);
            $this->ingest('partners', $records, $run);
            // محذوفٌ أو محجوبٌ عن مستخدم القراءة: أثرٌ بلا اسم كي لا يُسأل عنه كلَّ مرّة
            $now = now()->format('Y-m-d H:i:s');
            $this->upsert('odoo_partners', array_map(fn ($id) => ['removed_at' => $now, 'name' => '#' . $id] + $this->envelope($id, $now),
                array_values(array_diff($ids, array_column($records, 'id')))));
        }
        $cur = $this->cursor('partners');
        if ($cur->first_completed_at === null) {
            $cur->forceFill(['first_completed_at' => now(), 'complete_through_utc' => self::nowUtc(), 'failures' => 0, 'last_error' => null])->save();

            return true;
        }

        return $this->pass('partners', $run, function (array $records) {
            $known = array_flip(DB::table('odoo_partners')->where('connection_id', $this->conn->id)
                ->whereIn('odoo_id', array_column($records, 'id'))->pluck('odoo_id')->map('intval')->all());

            return array_values(array_filter($records, fn ($r) => isset($known[$r['id']])));
        });
    }

    /** @return list<int> */
    private function unknownPartners(): array
    {
        $page = min(self::PAGE, $this->pageOf('partners'));
        $of = fn (string $table, string $col) => DB::table($table . ' as d')->where('d.connection_id', $this->conn->id)->whereNotNull('d.' . $col)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('odoo_partners as p')->whereColumn('p.connection_id', 'd.connection_id')->whereColumn('p.odoo_id', 'd.' . $col))
            ->distinct()->orderBy('d.' . $col)->limit($page)->pluck('d.' . $col)->map('intval')->all();
        // للدفتر ملايينُ السطور وأطرافٌ قليلة: الأطرافُ المختلفةُ أوّلاً من رؤوس الفهرس، ثم السؤالُ عمّن نجهله منهم
        $among = fn (string $table) => DB::query()->fromSub(DB::table($table)->where('connection_id', $this->conn->id)->whereNotNull('partner_odoo_id')->select('partner_odoo_id')->distinct(), 'd')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('odoo_partners as p')->where('p.connection_id', $this->conn->id)->whereColumn('p.odoo_id', 'd.partner_odoo_id'))
            ->orderBy('d.partner_odoo_id')->limit($page)->pluck('d.partner_odoo_id')->map('intval')->all();
        $ids = array_unique([...$of('odoo_sales_orders', 'partner_odoo_id'), ...$of('odoo_invoices', 'partner_odoo_id'), ...$of('odoo_partners', 'commercial_odoo_id'),
            ...$among('odoo_ledger_lines'), ...$among('odoo_payments'), ...$among('odoo_purchase_orders')]);

        return array_slice(array_values($ids), 0, $page);
    }

    /* ───────────── التطابقُ الدوريّ ───────────── */

    /** @param array<string, array{status: string, read: int, error: ?string}> $out */
    private function sweepIfDue(string $entity, array &$out): ?string
    {
        // غيرُ مثبّتٍ أو رُفضت قراءتُه الآن: عطلُه مسجَّل، ولا يُسأل مرّتين
        if (in_array($out[$this->key($entity)]['status'] ?? '', ['absent', 'failed'], true) || ! $this->sweepDue($entity)) return null;
        // رُفض تطابقُ المستندات فبنودُها تعود ولا تُحذف: الرقمُ يُجمع منها
        $parent = ReadModels::spec($entity)['parent'] ?? null;
        $keepAll = $parent !== null && ($out[$this->key($parent) . '#ids']['status'] ?? 'done') === 'failed';

        return $this->record($this->key($entity) . '#ids', $out, fn (OdooSyncRun $run) => $this->sweep($entity, $run, $keepAll));
    }

    private function sweepDue(string $entity): bool
    {
        if ($this->cursor($this->key($entity))->first_completed_at === null) return false;
        $s = $this->cursor($this->key($entity) . '#ids');

        return $s->cursor_write_utc !== null || $s->complete_through_utc === null
            || self::utc($s->complete_through_utc)->lt(CarbonImmutable::now('UTC')->subHours(self::SWEEP_HOURS_OF[$entity] ?? self::SWEEP_HOURS));
    }

    /**
     * يطابق أرقامَ السجلات: الغائبُ من أودو يُوسم `removed_at`، والناقصُ عندنا أو المختلفُ وقتُ تعديله
     * (أو العائدُ بعد غياب) يُعاد جلبُه.
     */
    private function sweep(string $entity, OdooSyncRun $run, bool $keepAll = false): bool
    {
        $spec = ReadModels::spec($entity);
        $size = $spec['index'] ?? self::INDEX_PAGE;
        $mine = fn () => $this->mine($spec['table'])->whereIn('odoo_company_id', array_column($this->mapper->companies, 'id'));
        $cur = $this->cursor($this->key($entity) . '#ids');
        if ($cur->cursor_write_utc === null) {
            $total = $this->reader->count($entity);
            if ($total === 0 && $mine()->whereNull('removed_at')->exists() && ! $this->allowRemoval && ! $this->ranOut($entity)) {
                throw new OdooFailure(OdooFailure::REJECTED, 'يقول أودو إنه لا سجلاتَ لديه ولدينا منها — لم يُحذف شيء. راجع صلاحياتِ مستخدم القراءة');
            }
            $cur->forceFill(['cursor_write_utc' => self::nowUtc(), 'cursor_odoo_id' => 0, 'source_count' => $total])->save();
            $this->cursor($this->key($entity))->forceFill(['source_count' => $total])->save();
        }
        do {
            $after = (int) $cur->cursor_odoo_id;
            $there = $this->reader->index($entity, $after, $size);
            $last = count($there) < $size;
            $upto = $last ? null : array_key_last($there);
            $here = $mine()->where('odoo_id', '>', $after)->when($upto !== null, fn ($q) => $q->where('odoo_id', '<=', $upto))
                ->get(['odoo_id', 'source_write_utc', 'removed_at'])->keyBy(fn ($r) => (int) $r->odoo_id);
            $alive = $here->whereNull('removed_at');
            $ranOut = (int) $cur->source_count === 0 && $there === [];   // بلغ هنا بعد أن قُبل الفراغ أعلاه
            $gone = $keepAll ? [] : $alive->keys()->reject(fn ($id) => isset($there[$id]))->values()->all();
            if (! $ranOut && $this->tooMany($entity, count($gone), $alive->count())) {
                throw new OdooFailure(OdooFailure::REJECTED, 'غاب من أودو ' . count($gone) . ' سجلاً دفعةً واحدة — لم يُحذف شيء. إن كان الحذفُ مقصوداً فشغّل hub:odoo-sync --allow-removal');
            }
            $again = array_keys(array_filter($there, fn ($w, $id) => ! ($h = $here->get($id)) || $h->removed_at !== null || $h->source_write_utc !== MirrorMapper::at($w), ARRAY_FILTER_USE_BOTH));
            $run->read_count += count($there);
            foreach (array_chunk($again, min(self::PAGE, $this->pageOf($entity))) as $chunk) $this->ingest($entity, $this->reader->byIds($entity, $chunk), $run);

            DB::transaction(function () use ($mine, $entity, $gone, $cur, $last, $upto) {
                foreach (array_chunk($gone, 500) as $chunk) $mine()->whereIn('odoo_id', $chunk)->update(['removed_at' => now(), 'updated_at' => now()]);
                if ($entity === 'order_lines') $this->totalsOfLines($mine(), 'odoo_id', $gone);
                $cur->forceFill(($last ? ['complete_through_utc' => $cur->cursor_write_utc, 'cursor_write_utc' => null, 'cursor_odoo_id' => null,
                    'first_completed_at' => $cur->first_completed_at ?? now()] : ['cursor_odoo_id' => $upto]) + ['failures' => 0, 'last_error' => null])->save();
            });
        } while (! $last && ! $this->late());

        return $last;
    }

    /**
     * نفد المخزونُ كلُّه، لا ضاقت الصلاحية؟ أودو يحذف صفَّ الكميّة حين تبلغ الصفر، وما خرج يبقى صفّاً في موقع العميل أو
     * الجرد. فمن يقرأ تلك الصفوفَ يقرأ النموذج، والفراغُ في المواقع الداخليّة فراغٌ حقّاً.
     */
    private function ranOut(string $entity): bool
    {
        return $entity === 'stock' && $this->reader->countAnywhere('stock', [['location_id.usage', '!=', 'internal']]) > 0;
    }

    /* ───────────── الكتابة ───────────── */

    /** @return array<string, mixed> */
    private function envelope(int $odooId, string $now, int $version = 1): array
    {
        return ['id' => (string) Str::uuid(), 'connection_id' => $this->conn->id, 'odoo_id' => $odooId, 'synced_at' => $now, 'removed_at' => null,
            'transform_version' => $version, 'created_at' => $now, 'updated_at' => $now];
    }

    private function upsert(string $table, array $rows): void
    {
        if ($rows === []) return;
        // الحسابُ الواحدُ تتشاركه شركاتٌ برقمٍ لكلٍّ منها، فهويّتُه معها
        $unique = $table === 'odoo_accounts' ? ['connection_id', 'odoo_company_id', 'odoo_id'] : ['connection_id', 'odoo_id'];
        $update = array_values(array_diff(array_keys(reset($rows)), ['id', 'created_at', ...$unique]));
        foreach (array_chunk(array_values($rows), 500) as $some) DB::table($table)->upsert($some, $unique, $update);
    }

    /** الدفعةُ معاً؛ فإن رفضت القاعدةُ صفّاً أُعيدت صفّاً صفّاً وأُمسك المرفوضُ وحده @return array<int, string> المرفوض */
    private function write(string $table, array $rows): array
    {
        try {
            DB::transaction(fn () => $this->upsert($table, $rows));

            return [];
        } catch (QueryException $e) {
            if (! $this->rowsFault($e)) throw $e;
        }
        $held = [];
        foreach ($rows as $id => $row) {
            try {
                DB::transaction(fn () => $this->upsert($table, [$row]));
            } catch (QueryException $e) {
                if (! $this->rowsFault($e)) throw $e;
                $held[$id] = 'write';
            }
        }

        return $held;
    }

    /** ‏22xxx قيمةٌ لا تصلح و23xxx قيدٌ خُرق: عيبُ الصفّ. وما سواهما عيبُ القاعدة أو المخطّط فلا يُلصق بالصفّ */
    private function rowsFault(QueryException $e): bool
    {
        return in_array(substr((string) $e->getCode(), 0, 2), ['22', '23'], true);
    }

    /** @param array<int, string> $held @param array<int, ?string> $whose السجلُّ ⇒ شركتُه @param list<int> $written */
    private function hold(string $entity, array $held, array $whose, array $written, string $now): void
    {
        $mine = fn () => OdooSyncReject::query()->where('connection_id', $this->conn->id)->where('entity', $entity);
        foreach (array_chunk($written, 500) as $ids) $mine()->whereIn('odoo_id', $ids)->delete();
        foreach ($held as $id => $code) {
            $r = $mine()->where('odoo_id', $id)->orderBy('id')->first() ?? new OdooSyncReject(['connection_id' => $this->conn->id, 'entity' => $entity, 'odoo_id' => $id, 'attempts' => 0]);
            $r->forceFill(['code' => $code, 'odoo_company_id' => $whose[$id] ?? null, 'attempts' => $r->attempts + 1, 'last_tried_at' => $now])->save();
        }
    }

    private function cursor(string $entity): OdooSyncCursor
    {
        $c = OdooSyncCursor::query()->firstOrCreate(['connection_id' => $this->conn->id, 'entity' => $entity], ['failures' => 0]);

        return $c->wasRecentlyCreated ? $c->refresh() : $c;
    }

    private static function nowUtc(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
    }

    /** قبل لحظةٍ محفوظةٍ بهامش التداخل */
    private static function back(string $stored): string
    {
        return self::utc($stored)->subMinutes(self::OVERLAP_MINUTES)->format('Y-m-d H:i:s');
    }

    private static function utc(string $stored): CarbonImmutable
    {
        return CarbonImmutable::parse($stored, 'UTC');
    }
}
