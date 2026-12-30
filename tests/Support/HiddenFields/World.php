<?php

namespace Tests\Support\HiddenFields;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * عالَمٌ مزروعٌ في كلِّ وحدة، بنسختين لا تختلفان إلا في **القيم المحجوبة** عن القارئ.
 *
 * فالصفحةُ التي تتغيّر بين النسختين تفضح محجوباً: قيمةً، أو فرقاً، أو نسبةً، أو ترتيباً، أو نصَّ
 * تنبيه. ومعها علاماتٌ تسمّي الحقل: لكلِّ صفٍّ عددٌ أوّليٌّ خاصٌّ به تُضرَب فيه أرقامُه بأوّليّاتٍ
 * صغيرة، فيُعرف في أيِّ رقمٍ معروضٍ أهو قيمةٌ أم مجموعُ حقلين أم فرقُهما أم مجموعُ عمودٍ عبر الصفوف.
 *
 * أربعةُ صفوفٍ لكلِّ وحدة: الأوّلُ قادمٌ وللزميل، والثاني ماضٍ وللقارئ **نفسِه**، والثالثُ مغلقٌ قديم.
 * والحالاتُ والأنواعُ في هذه الثلاثة حقيقيّةٌ وثابتةٌ بين النسختين (بها تظهر الصفوفُ في شاشاتها)،
 * والرابعُ حالتُه ونوعُه كلمةٌ موسومةٌ وراعيه سجلٌّ آخر: فإن طُبع نوعٌ أو حالةٌ أو مرجعٌ محجوبٌ عُرف.
 */
trait World
{
    /** علامةٌ ⇒ أسماءُ ما تدلّ عليه («الوحدة.الحقل#الصفّ» أو «الوحدة.أ−ب») @var array<string, list<string>> */
    public array $marks = [];
    /** @var array<string, list<string>> معرّفاتُ الصفوف الأربعة لكلِّ وحدة */
    public array $ids = [];
    /** @var array<string, string> جدولٌ خارجَ السجلّ ⇒ معرّفُ صفٍّ فيه */
    public array $extra = [];
    /** @var list<string> */
    public array $seedErrors = [];

    public User $reader;
    public User $mate;
    /** صاحبا الصفِّ الرابع، واحدٌ لكلِّ نسخة @var array{0: User, 1: User} */
    private array $others;
    private int $dates = 0;
    /** @var array<string, true> */
    private array $sown = [];
    /** @var list<int> */
    private array $primes = [];

    /** ما أصلُ قيمته صغيرٌ أو نسبةٌ مئويّة: لا علامةَ له، ويكشفه اختلافُ النسختين */
    private const SMALL = [
        'projects.progress' => [23, 47, 71, 37], 'tasks.progress' => [29, 53, 67, 41], 'updates.progress' => [31, 43, 73, 61], 'okrs.progress' => [37, 41, 79, 59], 'feats.progress' => [19, 59, 83, 43],
        'clients.prob' => [37, 61, 89, 53], 'budgets.alertPct' => [71, 83, 67, 59], 'websites.lighthouse' => [53, 61, 71, 47], 'apps.rating' => [3.1, 3.7, 4.3, 2.3], 'competitors.appRating' => [2.9, 3.3, 4.1, 1.9],
        'ideas.impact' => [3, 5, 7, 4], 'ideas.confidence' => [5, 7, 3, 6], 'ideas.ease' => [7, 3, 5, 8], 'servers.cores' => [11, 17, 13, 19], 'competitors.trialDays' => [11, 17, 23, 29],
        'facilities.lat' => [29.1234567, 29.2345678, 29.3456789, 29.4567891], 'facilities.lng' => [47.1234567, 47.2345678, 47.3456789, 47.4567891], 'files.alert' => [13, 19, 29, 37], 'domains.alert' => [17, 23, 31, 41], 'contracts.notice' => [19, 29, 37, 43],
    ];
    /** مضاعفاتٌ تجعل الصفَّ واقعيّاً حيث تشترط الشاشةُ ذلك (المدفوعُ دون الإجماليّ…) */
    private const TIMES = ['fin' => ['amount' => 7, 'tax' => 2, 'total' => 11, 'paid' => 3], 'stock' => ['qty' => 2, 'reorder' => 5], 'quotes' => ['total' => 13, 'cost' => 3]];
    private const Q = [2, 3, 5, 7, 11, 13, 17, 19, 23, 29, 31, 37, 41, 43, 47];
    /** يومُ اليوم في الشاشات اليوميّة: بصمةُ حضورٍ وتقريرٌ لليوم، وإجازةٌ تغطّيه. [صفّ ⇒ البُعدُ بالأيّام في كلِّ نسخة] */
    private const TODAY = ['attend.date' => [3 => [0, 0]], 'updates.workDate' => [3 => [0, 0]], 'leaves.from' => [0 => [-2, -3]], 'leaves.to' => [0 => [3, 4]]];
    /** ما يخصّ القارئَ نفسَه (صفُّه الثاني): ملفُّه وحضورُه وإجازتُه وتقريرُه. يراه في شاشاته وإن حُجب الحقلُ عن دوره، فلا يتبدّل ولا يُوسَم */
    private const OWN = ['hr', 'attend', 'leaves', 'updates', 'hrlog'];
    /**
     * ما لا يتبدّل بين النسختين لأنّه يقرّر **ما للقارئ** لا ما يُعرض عليه: مهمّةٌ خاصّةٌ بغيره لا يراها أصلاً،
     * وسياسةٌ أو مقالٌ مطلوبٌ منه إقرارُه أو قراءتُه يُطلب منه وإن حُجب الحقلُ عن دوره (`ExemptionsTest` يثبتها).
     */
    private const DECIDES = ['tasks.private', 'policies.ackRequired', 'kb.mustRead'];
    /** حالاتٌ وأنواعٌ تفتح الشاشاتِ التي تعرض الصفّ */
    private const KINDS = [
        'fin.kind' => ['فاتورة مبيعات', 'فاتورة مبيعات', 'مصروف'],
        'fin.state' => ['مرسلة', 'متأخرة', 'مدفوعة'],
        'quotes.status' => ['مُرسل', 'مقبول', 'منتهي'],
        'contracts.status' => ['ساري', 'قيد التوقيع', 'منتهي'],
        'leaves.status' => ['معتمد', 'مقدّم', 'مرفوض'],
        'policies.status' => ['سارية', 'سارية', 'مؤرشفة'],
        'purchases.status' => ['معتمد', 'مستلم', 'مرتجع'],
        'deploys.status' => ['ناجح', 'فشل', 'متراجع عنه'],
        'hr.status' => ['نشط', 'نشط', 'منتهية خدمته'],
        'approvals.status' => ['معلّق', 'معلّق', 'معتمد'],
    ];

    /** قارئٌ بكلِّ الصلاحيات: محجوبٌ عنه كلُّ حقلٍ عدا عنوانِ سجلِّه، أو مكشوفٌ له كلُّ شيء */
    protected function makeReader(): User
    {
        $flags = collect(['secrets', 'approve', 'audit', 'exp', 'monitor', 'finAnalytics', 'users', 'ai', 'hrAnalytics', 'opsMonitor', 'orgAnalytics', 'secOps', 'opsAnalytics', 'dataroomShare', 'esign', 'viewAs'])
            ->mapWithKeys(fn ($f) => [$f => 1])->all();
        $role = Role::create(['name' => 'قارئ', 'scope' => 'all', 'flags' => $flags, 'matrix' => [], 'field_rules' => []]);
        $this->reader = User::create(['name' => 'قارئ', 'email' => 'reader@t.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->mask('all');

        return $this->reader;
    }

    /** أهذا الحقلُ عنوانُ سجلِّه؟ الشاشاتُ تسمّي السجلَّ به فلا يُحجَب في المسح */
    public static function isTitle(string $module, array $field): bool
    {
        return ($field['col'] ?? '') === hub_display_col($module);
    }

    /** ما الذي يُحجَب؟ `all` كلُّ شيء · `values` القيمُ دون الحالات والمراجع · `none` لا شيء */
    protected function mask(string $what): void
    {
        $rules = [];
        foreach (hub_modules() as $m => $def) {
            foreach ($def['fields'] as $f) {
                if (self::isTitle($m, $f) || $what === 'none' || ($what === 'values' && in_array($f['type'], ['sel', 'bool', 'ref'], true))) continue;
                $rules[$m][$f['key']] = 'hide';
            }
        }
        $ops = ['v' => 1, 'e' => 1, 'a' => 1, 'd' => 1, 'exp' => 1];
        foreach (array_keys(hub_fine_perms()) as $k) if ($k !== 'fieldsec' || $what === 'none') $ops[$k] = 1;
        $role = Role::findOrFail($this->reader->role_id);
        $role->matrix = collect(array_keys(hub_modules()))->mapWithKeys(fn ($m) => [$m => $ops])->all() + ['custody' => $ops];
        $role->field_rules = $rules;
        $role->save();
        $this->reader = $this->reader->fresh();
        $this->decodeRoleOnce((string) $role->id);
    }

    /**
     * قيودُ الدور مفكوكةً مرّةً واحدة: حجبُ كلِّ حقلٍ في كلِّ وحدةٍ JSON طويلٌ يفكّه النموذجُ عند كلِّ
     * سؤالٍ عن حقل، فكان أكثرُ وقت المسح فكَّ ترميز. الدورُ نفسُه والحُكمُ نفسُه.
     */
    private function decodeRoleOnce(string $roleId): void
    {
        $once = new class extends Role {
            protected $table = 'roles';
            /** @var array<string, mixed> */
            private array $seen = [];

            public function getAttributeValue($key)
            {
                return in_array($key, ['field_rules', 'matrix', 'flags'], true) ? $this->seen[$key] ??= parent::getAttributeValue($key) : parent::getAttributeValue($key);
            }
        };
        $role = $once->newQuery()->findOrFail($roleId);
        $this->reader->setRelation('role', $role);
        User::retrieved(fn (User $u) => (string) $u->role_id === $roleId ? $u->setRelation('role', $role) : null);
    }

    /** يزرع الوحداتِ كلَّها بالنسخة الأولى (0)، أو يبدّل قيمَها إلى الثانية (1) في مكانها */
    protected function seedWorld(int $side = 0): void
    {
        [$this->marks, $this->dates, $this->seedErrors] = [[], 0, []];
        if ($side === 0) $this->birth();
        $mi = -1;
        foreach (hub_modules() as $m => $def) {
            $mi++;
            if ($m === 'users' || ! Schema::hasTable((string) $def['table'])) continue;
            $nums = array_values(array_filter($def['fields'], fn ($f) => $f['type'] === 'num' && ! isset(self::SMALL["$m.{$f['key']}"])));
            $times = self::TIMES[$m] ?? [];
            $free = array_values(array_diff(self::Q, $times));
            foreach ($nums as $f) if (! isset($times[$f['key']])) $times[$f['key']] = array_shift($free);
            // وفي الثانية مضاعفاتٌ أخرى: فلو بقيت لثبتت النسبةُ بين الحقلين ولم يُرَ تسرّبُها
            $first = $times;
            if ($side) $times = array_map(fn ($q) => self::Q[(int) array_search($q, self::Q, true) + 1], $times);
            $primes = array_map(fn ($r) => $this->prime($side * 400 + ($side ? 399 - ($mi * 4 + $r) : $mi * 4 + $r)), [0, 1, 2, 3]);
            // صفُّ القارئ نفسِه بقيم النسخة الأولى دائماً
            $own = in_array($m, self::OWN, true);
            if ($own && $side) { $primes[1] = $this->prime($mi * 4 + 1); }
            for ($r = 0; $r < 4; $r++) $this->sow($m, $def, $r, $own && $r === 1 ? 0 : $side, $own && $r === 1 ? $first : $times, $primes[$r]);
            $this->markNumbers($m, $times, $primes, $own);
        }
        $this->usersRow($side);
        $this->extras($side);
    }

    private function birth(): void
    {
        $user = fn (string $name, string $mail) => User::create(['name' => $name, 'email' => "$mail@t.local", 'password' => 'Secret!2026x', 'role_id' => $this->reader->role_id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->mate = $user('زميل', 'mate');
        $this->others = [$user('سالم', 'salem'), $user('هيثم', 'haitham')];
        foreach (hub_modules() as $m => $def) for ($r = 0; $r < 4; $r++) {
            $this->ids[$m][$r] = $m === 'users' ? [$this->mate, $this->reader, $this->mate, $this->others[0]][$r]->id : (string) Str::uuid();
        }
    }

    /** @param array<string,int> $times */
    private function sow(string $m, array $def, int $r, int $side, array $times, int $prime): void
    {
        $table = (string) $def['table'];
        $row = ['id' => $this->ids[$m][$r]];
        foreach ($def['fields'] as $i => $f) {
            $col = (string) ($f['col'] ?? '');
            if ($col === '' || ! \App\Support\Platform\SchemaCache::hasColumn($table, $col)) continue;
            // العنوانُ وحدَه لا يتبدّل: ليس محجوباً
            $v = $this->value($m, $f, $i, $r, self::isTitle($m, $f) ? 0 : $side, $times, $prime);
            if ($v === null) continue;
            $row[$col] = $v;
        }
        foreach (['created_at', 'updated_at'] as $ts) if (\App\Support\Platform\SchemaCache::hasColumn($table, $ts)) $row[$ts] = now()->subDay()->setTime(12 - $r, 0);   // أمس: ليس تاريخَ أيِّ حقلٍ مزروع
        if (\App\Support\Platform\SchemaCache::hasColumn($table, 'created_by')) $row['created_by'] = $this->ids['users'][$r];
        try {
            if (isset($this->sown[$row['id']])) DB::table($table)->where('id', $row['id'])->update(array_diff_key($row, ['id' => 1]));
            else DB::table($table)->insert($row);
            $this->sown[$row['id']] = true;
        } catch (\Throwable $e) {
            $this->seedErrors[] = "$m#$r " . Str::limit($e->getMessage(), 260);
        }
    }

    /** @param array<string,int> $times */
    private function value(string $m, array $f, int $i, int $r, int $side, array $times, int $prime): mixed
    {
        $key = (string) $f['key'];
        $name = "$m.$key#$r";
        $title = self::isTitle($m, $f);
        $word = 'z' . 'qw'[$side] . base_convert((string) (crc32($name) % 1679616 + 1679616), 10, 36) . 'z';
        // الأكوادُ تُبحَث بحروفٍ كبيرة
        if (in_array($key, ['code', 'sku', 'serial', 'barcode'], true)) $word = strtoupper($word);
        $plain = $title || ($r === 1 && in_array($m, self::OWN, true));
        $mark = function (string $token) use ($name, $plain) { if (! $plain) $this->marks[strtolower($token)][] = $name; };
        if ($r < 3 && isset(self::KINDS["$m.$key"])) return self::KINDS["$m.$key"][$r];
        switch ((string) $f['type']) {
            case 'ref':
                $to = $f['ref'] ?? null;
                if ($to === 'roles' || $to === $m || ! isset($this->ids[$to])) return null;
                // موافقةُ الزميل تنتظر حسمَ القارئ
                if ("$m.$key" === 'approvals.approverId' && $r === 0) return $this->reader->id;
                $id = $r === 3 && $side ? ($to === 'users' ? $this->others[1]->id : $this->ids[$to][2]) : $this->ids[$to][$r];

                return empty($f['multi']) ? $id : json_encode([$id]);
            case 'num':
                if (isset(self::SMALL["$m.$key"])) return self::SMALL["$m.$key"][$side ? ($r + 1) % 4 : $r] + ($side ? (is_float(self::SMALL["$m.$key"][0]) ? 0.05 : 1) : 0);

                return $prime * $times[$key];
            case 'date': case 'dt':
                $d = $this->day($r, $side);
                if (isset(self::TODAY["$m.$key"][$r])) return now()->addDays(self::TODAY["$m.$key"][$r][$side])->toDateString();
                if ($f['type'] === 'dt') $d->setTime(9 + ($i + $side) % 9, ($i * 7 + $side) % 60);
                $mark($d->toDateString());

                return $f['type'] === 'dt' ? $d->toDateTimeString() : $d->toDateString();
            case 'bool': return in_array("$m.$key", self::DECIDES, true) ? (int) ($r < 2) : ($r === 3 ? $side : 1);
            case 'sel':
                $opts = array_values(array_filter((array) ($f['options'] ?? []), 'is_string'));
                if (! $opts || $r === 3) { $mark($word); return $word; }
                if (($f['col'] ?? '') === hub_status_col($m)) {
                    $closed = hub_closed_states();
                    $pool = array_values(array_filter($opts, fn ($o) => in_array($o, $closed, true) === ($r === 2))) ?: $opts;
                } else $pool = $opts;

                return $pool[$r % count($pool)];
            case 'tags': $mark($word); return json_encode([$word]);
            case 'url': $mark($word); return "https://$word.example.com/";
            case 'sec': $mark($word); return Crypt::encryptString($word);
            case 'file': case 'img': return null;
        }
        $mark($word);

        return $word . ' نص';
    }

    /** «الآن» في المسح: آخرُ يومٍ من شهرٍ وهو يومُ عمل، فما مضى خلاله يقع في «هذا الشهر» كلُّه وما يأتي في الذي بعده */
    protected const NOW = '2026-08-31 10:30:00';

    /** يومٌ من صنفِ صفِّه: قادمٌ خلال شهر، أو ماضٍ خلال شهر، أو قديم — والنسختان في الصنف نفسِه */
    private function day(int $r, int $side): Carbon
    {
        // لا تقع نسختا التاريخِ على جانبَي حدٍّ تعرفه الشاشات (٧ أيّامٍ و٣٠ يوماً)
        $n = [2, 4, 9, 11, 13, 16, 18, 20, 22, 24, 26, 28][$this->dates++ % 12] + $side;

        return match ($r) { 0, 3 => now()->startOfDay()->addDays($n), 1 => now()->startOfDay()->subDays($n), default => now()->startOfDay()->subDays(400 + $n) };
    }

    /** علاماتُ الأرقام: القيمةُ، ومجموعُ كلِّ حقلين وفرقُهما، وكلُّ ذلك مجموعاً عبر أيِّ صفوفٍ من الأربعة */
    private function markNumbers(string $m, array $times, array $primes, bool $own): void
    {
        $keys = array_keys($times);
        for ($set = 1; $set < 16; $set++) {
            if ($own && $set === 2) continue;   // رقمُه وحدَه له أن يراه، ومجموعٌ يدخله غيرُه لا
            $p = 0; $rows = [];
            for ($r = 0; $r < 4; $r++) if ($set >> $r & 1) { $p += $primes[$r]; $rows[] = $r; }
            $at = '#' . implode('+', $rows);
            foreach ($keys as $i => $a) {
                $this->marks[(string) ($p * $times[$a])][] = "$m.$a$at";
                foreach (array_slice($keys, $i + 1) as $b) {
                    $this->marks[(string) ($p * ($times[$a] + $times[$b]))][] = "$m.{$a}+{$b}$at";
                    $this->marks[(string) ($p * abs($times[$a] - $times[$b]))][] = "$m.{$a}−{$b}$at";
                }
            }
        }
    }

    private function prime(int $i): int
    {
        for ($n = $this->primes ? end($this->primes) + 1 : 100003; count($this->primes) <= $i; $n++) {
            for ($d = 2, $is = true; $d * $d <= $n; $d++) if ($n % $d === 0) { $is = false; break; }
            if ($is) $this->primes[] = $n;
        }

        return $this->primes[$i];
    }

    /** حسابُ الزميل: وحدةُ المستخدمين صفُّها حسابٌ لا يُزرع */
    private function usersRow(int $side): void
    {
        $x = 'qw'[$side];
        // والحسابُ يُقرأ في شاشاته من أعمدةٍ غيرِ أعمدة سجلِّ الوحدات (`job_title` لا `title`)، فتُزرع القيمةُ في الاثنين
        foreach (['email' => ['email'], 'phone' => ['phone'], 'title' => ['title', 'job_title'], 'allowedIp' => ['allowed_ip', 'allowed_ips'], 'expiry' => ['expiry', 'expires_at']] as $key => $cols) {
            $v = ['email' => "z{$x}mail1@t.local", 'phone' => '+9659991717' . $side, 'title' => "z{$x}title1z نص", 'allowedIp' => "10.77.88.9$side", 'expiry' => '2031-03-1' . $side][$key];
            DB::table('users')->where('id', $this->mate->id)->update(array_fill_keys($cols, $v));
            $this->marks[$key === 'title' ? "z{$x}title1z" : $v][] = "users.$key#0";
        }
    }

    /** ما يقرأ الحقولَ من خارج جداول الوحدات: لقطاتُ الإصدار وقيودُ التدقيق وتعليقٌ على كلِّ سجلّ */
    private function extras(int $side): void
    {
        $insert = function (string $t, array $row) use ($side): ?string {
            if (! Schema::hasTable($t)) return null;
            $cols = array_flip(Schema::getColumnListing($t));
            $row = array_intersect_key($row, $cols);
            foreach (['created_at', 'updated_at'] as $ts) if (isset($cols[$ts])) $row += [$ts => now()->subDay()];
            try {
                if ($side) DB::table($t)->where('id', $row['id'])->update(array_diff_key($row, ['id' => 1]));
                else DB::table($t)->insert($row);
            } catch (\Throwable $e) { $this->seedErrors[] = "$t " . Str::limit($e->getMessage(), 260); return null; }

            return $this->extra[$t] ??= (string) $row['id'];
        };
        $n = 900000;
        foreach (hub_modules() as $m => $def) {
            foreach ($m === 'users' ? [] : [0, 1] as $r) {
                $row = (array) DB::table($def['table'])->where('id', $this->ids[$m][$r])->first();
                if (! $row) continue;
                $n++;
                $snap = array_diff_key($row, array_flip(['meta', 'custom', 'search_vec']));
                $diff = array_diff_key($snap, array_flip(['id', 'created_at', 'updated_at', 'deleted_at', 'version']));
                $insert('record_versions', ['id' => $this->extraId('record_versions', $n), 'module' => $m, 'record_id' => $row['id'], 'version' => 1, 'snapshot' => json_encode($snap, JSON_UNESCAPED_UNICODE), 'changed_by' => $this->mate->id]);
                $insert('audits', ['id' => $n, 'action' => 'تعديل', 'module' => $m, 'record_id' => $row['id'], 'name' => (string) ($row[hub_display_col($m)] ?? ''), 'user_id' => $this->mate->id, 'company_id' => $this->ids['companies'][0],
                    'before' => json_encode($diff, JSON_UNESCAPED_UNICODE), 'after' => json_encode($diff, JSON_UNESCAPED_UNICODE)]);
                $insert('comments', ['id' => $this->extraId('comments', $n), 'module' => $m, 'record_id' => $row['id'], 'body' => 'تعليق', 'user_id' => $this->mate->id]);
            }
        }
        $insert('flows', ['id' => $this->extraId('flows', 1), 'name' => 'تدفّق', 'module' => 'tasks', 'event' => 'tasks.created', 'actions' => '[]', 'status' => 'مفعّل', 'created_by' => $this->reader->id]);
        $insert('dashboards', ['id' => $this->extraId('dashboards', 1), 'name' => 'لوحة', 'user_id' => $this->reader->id, 'created_by' => $this->reader->id]);
        $conv = $insert('conversations', ['id' => $this->extraId('conversations', 1), 'kind' => 'channel', 'title' => 'قناة', 'name' => 'قناة', 'audience' => 'internal', 'created_by' => $this->reader->id, 'visibility' => 'public']);
        if ($conv) $insert('conversation_members', ['id' => $this->extraId('conversation_members', 1), 'conversation_id' => $conv, 'user_id' => $this->reader->id, 'role' => 'owner', 'joined_at' => now()]);
    }

    /** معرّفٌ ثابتٌ بين النسختين، من نوع مفتاحِ الجدول */
    private function extraId(string $table, int $n): string|int
    {
        $int = in_array(strtolower((string) Schema::getColumnType($table, 'id')), ['integer', 'bigint', 'int', 'bigint unsigned'], true);

        return $int ? $n : (string) \Ramsey\Uuid\Uuid::uuid5('6ba7b810-9dad-11d1-80b4-00c04fd430c8', "$table:$n");
    }

    /** ما ظهر من العلامات في متنٍ: بمسحٍ واحدٍ للكلمات والأرقام لا ببحثٍ لكلِّ علامة @return list<string> */
    public function seen(string $body): array
    {
        $b = html_entity_decode(\Tests\TestCase::withoutOpaqueIds($body), ENT_QUOTES | ENT_HTML5);
        $b = strtr($b, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', "\u{066C}" => ',', "\u{066B}" => '.', '\u066c' => ',']);
        $out = [];
        preg_match_all('/z[qw](?:mail1@t\.local|title1z|[0-9a-z]{4}z)|\+96599917\d+|10\.77\.88\.\d+|\d{4}-\d{2}-\d{2}|\d[\d,]*(?:\.\d+)?/i', $b, $hits);
        foreach (array_unique($hits[0]) as $h) {
            $k = strtolower($h);
            if (! isset($this->marks[$k])) $k = (string) preg_replace('/\.\d+$/', '', str_replace(',', '', $k));
            foreach ($this->marks[$k] ?? [] as $n) $out[$n] = 1;
        }

        return array_keys($out);
    }
}
