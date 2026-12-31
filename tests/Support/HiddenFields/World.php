<?php

namespace Tests\Support\HiddenFields;

use App\Models\Role;
use App\Models\User;
use App\Support\Platform\Modules\UndeclaredColumns;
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
    /** ما زُرع في كلِّ نسخة: [النسخة][الوحدة][المعرّف] ⇒ صفُّها @var array<int, array<string, array<string, array<string, mixed>>>> */
    private array $sides = [];
    /** @var list<int> */
    private array $primes = [];

    /** أتتبدّل في النسخة الثانية أصنافُ الحالات والتواريخ أيضاً (مفتوحٌ يُغلق وقادمٌ يمضي)؟ فيُرى العددُ والقائمةُ المبنيّان عليها */
    protected bool $shift = false;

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
        'acts.status' => ['مسودة', 'معتمد', 'ملغى'],
    ];

    /** قارئٌ بكلِّ الصلاحيات: محجوبٌ عنه كلُّ حقلٍ عدا عنوانِ سجلِّه، أو مكشوفٌ له كلُّ شيء */
    protected function makeReader(): User
    {
        $flags = array_fill_keys(array_keys(\App\Http\Controllers\Web\RoleController::FLAGS), 1);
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

    /** ما الذي يُحجَب؟ `all` كلُّ شيء · `values` القيمُ دون الحالات والمراجع · `none` لا شيء @param list<string> $but ويبقى هذا ظاهراً («الوحدة.الحقل») */
    protected function mask(string $what, array $but = []): void
    {
        $rules = [];
        foreach (hub_modules() as $m => $def) {
            foreach ($def['fields'] as $f) {
                if (self::isTitle($m, $f) || $what === 'none' || in_array("$m.{$f['key']}", $but, true) || ($what === 'values' && in_array($f['type'], ['sel', 'bool', 'ref'], true))) continue;
                $rules[$m][$f['key']] = 'hide';
            }
        }
        $ops = ['v' => 1, 'e' => 1, 'a' => 1, 'd' => 1, 'exp' => 1];
        foreach (array_keys(hub_fine_perms()) as $k) if ($k !== 'fieldsec' || $what === 'none') $ops[$k] = 1;
        $role = Role::findOrFail($this->reader->role_id);
        // وما أُبقي ظاهراً قد يكون حسّاساً: تُمنح وحدتُه «الحقول الحساسة»، وبقيّةُ حقولها محجوبةٌ بقيدها
        $open = array_flip(array_map(fn ($f) => explode('.', $f)[0], $but));
        $role->matrix = collect(array_keys(hub_modules()))->mapWithKeys(fn ($m) => [$m => $ops + (isset($open[$m]) ? ['fieldsec' => 1] : [])])->all() + ['custody' => $ops];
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
        $row += $this->shadows($m, $row, $r, $side, $prime);
        foreach (['created_at', 'updated_at'] as $ts) if (\App\Support\Platform\SchemaCache::hasColumn($table, $ts)) $row[$ts] = now()->subDay()->setTime(12 - $r, 0);   // أمس: ليس تاريخَ أيِّ حقلٍ مزروع
        if (\App\Support\Platform\SchemaCache::hasColumn($table, 'created_by')) $row['created_by'] = $this->ids['users'][$r];
        $this->sides[$side][$m][$row['id']] = $row;
        try {
            if (isset($this->sown[$row['id']])) DB::table($table)->where('id', $row['id'])->update(array_diff_key($row, ['id' => 1]));
            else DB::table($table)->insert($row);
            $this->sown[$row['id']] = true;
        } catch (\Throwable $e) {
            $this->seedErrors[] = "$m#$r " . Str::limit($e->getMessage(), 260);
        }
    }

    /**
     * الأعمدةُ التي لا يعلنها السجلُّ وتُشتقّ من حقوله (`UndeclaredColumns`): تتبدّل بتبدّلها، فلا تقولها شاشةٌ
     * ولا بابُ برمجةٍ لمن حُجب عنه أصلُها. وعمودٌ جديدٌ منها بلا زرعٍ هنا خطأُ زرع.
     *
     * @param array<string, mixed> $row @return array<string, mixed>
     */
    private function shadows(string $m, array $row, int $r, int $side, int $prime): array
    {
        $say = function (string $col, string $after = '') use ($m, $r, $side): string {
            $this->marks[$w = 'z' . 'qw'[$side] . base_convert((string) (crc32("$m.$col#$r") % 1679616 + 1679616), 10, 36) . 'z'][] = "$m.$col#$r";

            return $w . $after;
        };
        $at = fn (int $days) => now()->subDays($days + 3 * $r + $side)->setTime(8 + $r, 10 + 7 * $r + $side)->toDateTimeString();
        $day = substr((string) ($row['date'] ?? $row['work_date'] ?? ''), 0, 10);
        $k = $r < 3 && $side && $this->shift ? ($r + 1) % 3 : $r;
        $out = match ($m) {
            'projects' => ['source_quote_id' => $this->ids['quotes'][$r === 3 && $side ? 2 : $r]],
            'services' => ['company_id' => $r === 0 ? $this->ids['companies'][0] : null],   // المنافسُ لشركته عن طريق خدمتها
            'websites' => ['site_host' => "w{$r}v{$side}.example.test", 'host_key' => "w{$r}v{$side}.example.test"],
            'tasks' => ['completed_at' => $k === 2 ? $at(5) : null, 'assignee_deployment_id' => null],   // وظيفتُه الرقميّة في `PremierEntriesTest`: لا موظفَ رقميّاً في العالَم
            'approvals' => $k === 2
                ? ['decision_note' => $say('decision_note'), 'closed_as' => \App\Support\Platform\Approvals\ApprovalLife::WITHDRAWN, 'closed_at' => $at(4), 'closed_by' => $this->others[$side]->id, 'closed_note' => $say('closed_note'), 'superseded_by' => $this->ids['approvals'][3], 'turn_id' => null]
                : ['decision_note' => null, 'closed_as' => null, 'closed_at' => null, 'closed_by' => null, 'closed_note' => null, 'superseded_by' => null, 'turn_id' => $row['approver_id'] ?? null],
            'updates' => ['submitted_at' => "$day 17:0$side:00"],
            'vault' => ['rotated_at' => $at(40)],
            'visits' => ['territory_id' => $this->ids['territories'][$r === 3 && $side ? 2 : $r]],
            'assets' => ['specs' => json_encode(['cpu' => $say('specs')])],
            'endpoints' => ['public_key' => $say('public_key'), 'hw' => json_encode(['serial' => $say('hw')])],
            'okrs' => ['progress_at_risk' => [13, 17, 19, 23][$r] + $side],
            'quotes' => ['mrr' => $prime * (59 + $side), 'arr' => $prime * (67 + $side), 'tcv' => $prime * (73 + $side), 'sent_at' => $at(6),
                'accepted_at' => $k === 1 ? $at(4) : null, 'accepted_by' => $k === 1 ? $say('accepted_by') : null, 'contact_id' => $this->extraId('quotes', 10 * $r + $side)],
            'acts' => ['approved_at' => $k === 1 || $k === 2 ? $at(5) : null, 'approved_by' => $k === 1 || $k === 2 ? $this->others[$side]->id : null, 'cancelled_at' => $k === 2 ? $at(4) : null,
                'cancelled_by' => $k === 2 ? $this->others[1 - $side]->id : null, 'cancel_reason' => $k === 2 ? $say('cancel_reason') : null],
            'changeorders' => ['approved_at' => $k === 2 ? $at(5) : null, 'approved_by' => $k === 2 ? $say('approved_by') : null, 'applied_at' => $k === 2 ? $at(4) : null],
            'attend' => ['day_key' => $day, 'in_at' => "$day 08:1$side:00", 'out_at' => "$day 16:2$side:00", 'report_deadline_at' => "$day 23:5$side:00"]
                + ($r === 0 ? ['compliance_outcome' => ['excused', 'present'][$side], 'compliance_finalized_at' => $at(1), 'compliance_note' => $say('compliance_note'), 'compliance_finalized_by' => $this->others[$side]->id] : []),
            'payroll' => ['month_key' => sprintf('20%02d-%02d-01', 24 + $side, $r + 1)],
            'policyacks' => ['record_id' => $row['policy_id'], 'src_module' => 'policies', 'sign_request_id' => $this->extraId('sign_requests', 10 * $r + $side)],
            'entries' => ['source_module' => $say('source_module'), 'source_id' => $row['fin_id'], 'source_key' => $say('source_key')],
            default => [],
        };
        if ($left = array_diff(array_keys(UndeclaredColumns::FROM[$m] ?? []), array_keys($out))) $this->seedErrors[] = "$m: أعمدةٌ مشتقّةٌ بلا زرع: " . implode('، ', $left);
        foreach (['mrr', 'arr', 'tcv'] as $col) if (isset($out[$col])) $this->marks[(string) $out[$col]][] = "$m.$col#$r";

        return $out;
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
        if ("$m.$key" === 'stations.code') return "$word-1";   // عنوانُها، ومسارُها لا يقبله بلا شرطة
        $plain = $title || ($r === 1 && in_array($m, self::OWN, true));
        $mark = function (string $token) use ($name, $plain) { if (! $plain) $this->marks[strtolower($token)][] = $name; };
        $k = $r < 3 && $side && $this->shift ? ($r + 1) % 3 : $r;   // صنفُ الصفّ: قادمٌ مفتوحٌ، أو ماضٍ مفتوحٌ، أو قديمٌ مغلق
        if ($r < 3 && isset(self::KINDS["$m.$key"])) return self::KINDS["$m.$key"][$k];
        switch ((string) $f['type']) {
            case 'ref':
                $to = $f['ref'] ?? null;
                if ($to === 'roles' || $to === $m || ! isset($this->ids[$to])) return null;
                // موافقةُ الزميل تنتظر حسمَ القارئ، وهو مديرُه المباشر
                if (in_array("$m.$key", ['approvals.approverId', 'hr.managerId'], true) && $r === 0) return $this->reader->id;
                $id = $r === 3 && $side ? ($to === 'users' ? $this->others[1]->id : $this->ids[$to][2]) : $this->ids[$to][$r];

                return empty($f['multi']) ? $id : json_encode([$id]);
            case 'num':
                if (isset(self::SMALL["$m.$key"])) return self::SMALL["$m.$key"][$side ? ($r + 1) % 4 : $r] + ($side ? (is_float(self::SMALL["$m.$key"][0]) ? 0.05 : 1) : 0);

                return $prime * $times[$key];
            case 'date': case 'dt':
                $d = $this->day($k, $side);
                if (isset(self::TODAY["$m.$key"][$r])) return now()->addDays(self::TODAY["$m.$key"][$r][$side])->toDateString();
                if ($f['type'] === 'dt') $d->setTime(9 + ($i + $side) % 9, ($i * 7 + $side) % 60);
                $mark($d->toDateString());

                return $f['type'] === 'dt' ? $d->toDateTimeString() : $d->toDateString();
            case 'bool': return in_array("$m.$key", self::DECIDES, true) ? (int) ($r < 2) : ($r === 3 || $this->shift ? $side : 1);
            case 'sel':
                $opts = array_values(array_filter((array) ($f['options'] ?? []), 'is_string'));
                if (! $opts || $r === 3) { $mark($word); return $word; }
                if (($f['col'] ?? '') === hub_status_col($m)) {
                    $closed = hub_closed_states();
                    $pool = array_values(array_filter($opts, fn ($o) => in_array($o, $closed, true) === ($k === 2))) ?: $opts;
                } else $pool = $opts;

                return $pool[$k % count($pool)];
            case 'tags': $mark($word); return json_encode([$word]);
            case 'url': $mark($word); return "https://$word.example.com/";
            case 'sec': $mark($word); return Crypt::encryptString($word);
            case 'file': case 'img': $mark($word); return "uploads/$word." . ($f['type'] === 'img' ? 'png' : 'pdf');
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
                    // إضافةٌ وحذف: القيمُ كلُّها في فرقهما، صائرةً في الأوّل وذاهبةً في الثاني
                    ['after', 'before'][$r] => json_encode($diff, JSON_UNESCAPED_UNICODE)]);
                $insert('comments', ['id' => $this->extraId('comments', $n), 'module' => $m, 'record_id' => $row['id'], 'body' => 'تعليق', 'user_id' => $this->mate->id]);
            }
        }
        $this->copies($insert, $side);
        $insert('flows', ['id' => $this->extraId('flows', 1), 'name' => 'تدفّق', 'module' => 'tasks', 'event' => 'tasks.created', 'actions' => '[]', 'status' => 'مفعّل', 'created_by' => $this->reader->id]);
        $board = $insert('dashboards', ['id' => $this->extraId('dashboards', 1), 'name' => 'لوحة', 'owner_id' => $this->reader->id]);
        foreach (array_keys(\App\Support\Platform\WidgetRegistry::definitions()) as $i => $key) {
            $insert('dashboard_widgets', ['id' => $this->extraId('dashboard_widgets', $i), 'dashboard_id' => $board, 'widget_key' => $key, 'y' => $i, 'w' => 6, 'h' => 2]);
        }
        $conv = $insert('conversations', ['id' => $this->extraId('conversations', 1), 'kind' => 'channel', 'title' => 'قناة', 'name' => 'قناة', 'audience' => 'internal', 'created_by' => $this->reader->id, 'visibility' => 'public']);
        if ($conv) $insert('conversation_members', ['id' => $this->extraId('conversation_members', 1), 'conversation_id' => $conv, 'user_id' => $this->reader->id, 'role' => 'owner', 'joined_at' => now()]);
    }

    /**
     * جداولُ التوابع وما نُسخ إليها من حقول الوحدات: قسيمةُ الراتب وبنودُ العرض ودفعاتُه، وسلسلةُ المقياس، ولقطةُ
     * الجرد، ونصُّ الإشعار المخزون، والتزامُ التقرير. ما حُجب في أصله لا يُقرأ من نسخته.
     */
    private function copies(\Closure $insert, int $side): void
    {
        $row = fn (string $m, int $r = 0) => (array) DB::table((string) hub_mod($m)['table'])->where('id', $this->ids[$m][$r])->first();
        $n = 800000;
        $add = function (string $t, array $v) use ($insert, &$n): ?string { return $insert($t, ['id' => $this->extraId($t, ++$n)] + $v); };
        [$pay, $emp, $up] = [$row('payroll'), $row('hr'), $row('updates')];
        $add('payroll_lines', ['run_id' => $pay['id'], 'emp_id' => $emp['id'], 'base' => $emp['salary'], 'allow' => $emp['allow'], 'net' => $pay['total']]);
        foreach ([0, 1] as $r) {
            $q = $row('quotes', $r);
            $add('quote_lines', ['quote_id' => $q['id'], 'title' => 'بند', 'qty' => 1, 'unit_price' => $q['total'], 'unit_cost' => $q['cost'], 'line_total' => $q['total'], 'sort' => 1, 'included' => 1]);
            $add('quote_milestones', ['quote_id' => $q['id'], 'title' => 'دفعة', 'pct' => 100, 'amount' => $q['total'], 'sort' => 1, 'due_date' => $q['valid']]);
        }
        foreach (\App\Support\Ops\Metrics::MEASURED as $m => $metrics) foreach ($metrics as $metric => $col) {
            foreach ([1 => 1, 8 => 3] as $days => $part) $add('metric_points', ['module' => $m, 'record_id' => $this->ids[$m][0], 'metric' => $metric, 'value' => round($row($m)[$col] / $part, 2), 'at' => now()->subDays($days), 'source' => 'sync']);
        }
        $session = $insert('inventory_sessions', ['id' => $this->extraId('inventory_sessions', 1), 'company_id' => $this->ids['companies'][0], 'status' => \App\Models\InventorySession::OPEN, 'by_id' => $this->mate->id]);
        foreach ($this->ids['assets'] as $id) {
            $add('inventory_items', ['session_id' => $session, 'asset_id' => $id, 'verdict' => \App\Models\InventoryItem::PENDING,
                'snapshot' => json_encode(\App\Support\Assets\InventorySessions::snapshotOf(\App\Models\Asset::findOrFail($id)), JSON_UNESCAPED_UNICODE)]);
        }
        foreach ([['quotes', 'quote.won', 'total', 'فاز العرض بقيمة %s د.ك'], ['quotes', 'approval', 'total', 'عرضٌ بقيمة %s د.ك ينتظر اعتمادك'], ['fin', 'recur', 'total', 'وُلّد مستندٌ دوريّ بمبلغ %s د.ك'],
            ['recur', 'recur-manual', 'next', 'حان موعدُ الدوريّ %s'], ['budgets', 'budget:80', 'amount', 'بلغ الصرفُ حدَّه من %s د.ك'], ['contracts', 'contract-exp:30', 'end', 'ينتهي العقد في %s']] as [$m, $kind, $key, $text]) {
            $v = $row($m)[collect(hub_mod($m)['fields'])->firstWhere('key', $key)['col']];
            $add('notifications_hub', ['user_id' => $this->reader->id, 'module' => $m, 'record_id' => $this->ids[$m][0], 'kind' => $kind, 'text' => sprintf($text, is_numeric($v) ? number_format((float) $v, 3) : substr((string) $v, 0, 10)), 'read' => 0]);
        }
        $assets = $row('assets');
        $add('asset_project_assignments', ['asset_id' => $assets['id'], 'project_id' => $this->ids['projects'][0], 'active_flag' => 1, 'assigned_at' => now()->subDay()]);
        $add('asset_custody', ['asset_id' => $assets['id'], 'user_id' => $this->mate->id, 'action' => \App\Support\Assets\Custody::PERMITS[0], 'at' => now()->subDay()->toDateString(), 'permit_no' => 'P-1', 'status' => 'ساري']);
        $add('station_assignments', ['station_id' => $this->ids['stations'][0], 'user_id' => $this->mate->id, 'action' => 'assign', 'at' => now()->subDay()]);
        $add('track_sessions', ['emp_id' => $emp['id'], 'user_id' => $this->mate->id, 'field_day' => now()->toDateString(), 'status' => 'منتهية', 'started_at' => now()->subHour(), 'ended_at' => now(), 'simplified' => '[[29.1,47.1],[29.2,47.2]]']);
        $add('kpi_defs', ['name' => 'مؤشّر', 'unit' => 'قطعة', 'target' => 1, 'sort' => 1, 'formula' => json_encode(['a' => ['agg' => 'sum', 'module' => 'stock', 'col' => 'qty', 'st' => ''], 'combine' => 'none'])]);
        $add('security_findings', ['code' => 'w1', 'title' => 'نتيجة', 'severity' => 'high', 'first_seen_at' => now()->subDay(), 'last_seen_at' => now()->subDay()]);
        $tpl = $add('sign_templates', ['name' => 'قالب', 'kind' => 'خدمات', 'body' => 'نصّ']);
        $add('sign_requests', ['title' => 'طلب توقيع', 'template_id' => $tpl, 'contract_id' => $this->ids['contracts'][0], 'body' => 'نصّ', 'pass' => 'x', 'token' => 'w1', 'status' => 'بانتظار التوقيع', 'verify_code' => 'W1', 'created_by' => $this->reader->id]);
        // على مهمّة القارئ: مهمّةُ الزميل خاصّةٌ به
        $add('ai_proposals', ['kind' => 'task_progress', 'module' => 'tasks', 'record_id' => $this->ids['tasks'][1], 'field' => 'progress', 'current_value' => (string) $row('tasks', 1)['progress'], 'proposed_value' => '99', 'confidence' => 90, 'status' => 'open',
            'rationale' => 'قال: ' . $up['problems'], 'evidence' => json_encode([['module' => 'updates', 'record_id' => $up['id'], 'quote' => $up['problems']]], JSON_UNESCAPED_UNICODE)]);
        // وما كتبه الذكاءُ من تقاريره: ملخّصُ مشروعٍ وتقريرُ أداء
        $add('project_report_digests', ['project_id' => $this->ids['projects'][0], 'sections' => json_encode(['overview' => $up['problems'], 'blockers' => [$up['next']]], JSON_UNESCAPED_UNICODE), 'members' => '[]', 'reports_count' => 1, 'status' => 'ok', 'generated_at' => now()->subDay()]);
        $add('employee_performance_reports', ['employee_id' => $emp['id'], 'period' => now()->format('Y-m'), 'period_kind' => 'month', 'narrative' => json_encode(['summary' => $up['problems']], JSON_UNESCAPED_UNICODE),
            'facts' => json_encode(['work' => ['reported_hours' => $up['hours']]]), 'status' => 'ok', 'generated_at' => now()->subDay()]);
        // حسابُ عميلٍ عضوٍ في عميله، وجلسةُ جوالٍ للزميل
        $guest = $insert('users', ['id' => $this->extraId('users', 1), 'name' => 'عضو', 'email' => 'z' . 'qw'[$side] . 'mail2@t.local', 'account_type' => 'client', 'status' => 'نشط', 'password' => 'x', 'role_id' => $this->reader->role_id]);
        $this->marks['z' . 'qw'[$side] . 'mail2@t.local'][] = 'users.email#عضو';
        $add('client_memberships', ['client_id' => $this->ids['clients'][0], 'user_id' => $guest, 'role' => 'viewer', 'status' => 'active', 'activated_at' => now()->subDay()]);
        $add('mobile_sessions', ['user_id' => $this->mate->id, 'installation_id' => $this->extraId('mobile_installations', 1), 'family_id' => $this->extraId('mobile_installations', 2), 'access_hash' => 'w1', 'refresh_hash' => 'w1', 'access_expires_at' => now()->addYear(), 'refresh_expires_at' => now()->addYear(), 'last_used_at' => now()->subDay(), 'platform' => 'ios']);
        // قيودُ تدقيقٍ يكتب اسمُها قيمةَ حقل
        foreach ([['دفعة', 'fin', 'مستند — ' . number_format((float) $row('fin')['paid'], 3) . ' د.ك'], ['قرار إجازة', 'leaves', $row('leaves', 3)['type'] . ' ← معتمد'], ['تعديل', 'tasks', 'status → ' . $row('tasks', 3)['status']],
            ['تعديل مسيّر', 'payroll', 'مسيّر — ' . number_format((float) $pay['total'], 3)]] as [$action, $m, $name]) {
            $insert('audits', ['id' => ++$n + 200000, 'action' => $action, 'module' => $m, 'record_id' => $this->ids[$m][0], 'name' => $name, 'user_id' => $this->mate->id, 'company_id' => $this->ids['companies'][0], 'request_id' => 'trace-0', 'ip' => '127.0.0.1']);
        }
        // وقيدُ طلبِ تعديلٍ يحمل سببَه وحقولَ سجلٍّ من وحدةٍ أخرى نصّاً، وقيدٌ فيه تفاصيلُ العملية
        $text = fn (array $v) => (string) json_encode($v, JSON_UNESCAPED_UNICODE);
        foreach (['approvals' => ['mod' => 'hr', 'payload' => $text(['salary' => $emp['salary'], 'iban' => $emp['iban']])], 'fin' => ['meta' => $text(['payments' => [['amount' => $row('fin')['paid']]]])]] as $m => $after) {
            $insert('audits', ['id' => ++$n + 200000, 'action' => 'تعديل', 'module' => $m, 'record_id' => $this->ids[$m][0], 'name' => 'قيد', 'reason' => $row($m)['reason'] ?? null, 'user_id' => $this->mate->id, 'company_id' => $this->ids['companies'][0], 'after' => $text($after)]);
        }
        $add('ai_commitments', ['user_id' => $this->mate->id, 'what' => $up['doing'], 'quote' => $up['next'], 'source_module' => 'updates', 'source_id' => $up['id'], 'said_on' => substr((string) $up['work_date'], 0, 10),
            'due_on' => now()->subDay()->toDateString(), 'status' => 'open', 'dedupe' => 'w1']);
    }

    /**
     * قيمُ هذه الحقول من نسخةٍ بعينها وبقيّةُ العالَم كما هو. يُستدعى بعد زرع النسختين.
     *
     * @param list<string> $fields «الوحدة.الحقل» في صفوفها كلِّها، أو «الوحدة.الحقل#الصفّ» في صفٍّ واحد
     */
    protected function restage(array $fields, int $side): void
    {
        $cols = [];
        foreach ($fields as $field) {
            [$m, $key, $r] = preg_split('/[.#]/', $field) + [2 => null];
            $set = [(string) collect(hub_mod($m)['fields'])->firstWhere('key', $key)['col'] => 1];
            // ومعه ما اشتُقّ منه في سجلِّه
            foreach (UndeclaredColumns::FROM[$m] ?? [] as $col => $from) if (in_array($key, $from, true)) $set[$col] = 1;
            foreach ($r === null ? $this->ids[$m] : [$this->ids[$m][(int) $r]] as $id) $cols[$m][$id] = ($cols[$m][$id] ?? []) + $set;
        }
        foreach ($cols as $m => $rows) foreach ($rows as $id => $set) {
            if ($new = array_intersect_key($this->sides[$side][$m][$id] ?? $this->sides[0][$m][$id] ?? [], $set)) DB::table((string) hub_mod($m)['table'])->where('id', $id)->update($new);
        }
        // وقيدُ إضافته يحمل قيمَه: من يحسب من السجلّ متى دخل مرحلتَه يقرأ الحالةَ نفسَها
        foreach ($cols as $m => $rows) foreach (DB::table('audits')->where('module', $m)->whereIn('record_id', array_keys($rows))->orderBy('id')->get(['id', 'record_id', 'before', 'after']) as $a) {
            $new = array_intersect_key($this->sides[$side][$m][$a->record_id] ?? $this->sides[0][$m][$a->record_id] ?? [], $rows[$a->record_id]);
            foreach (['before', 'after'] as $w) if (is_array($was = json_decode((string) $a->{$w}, true))) DB::table('audits')->where('id', $a->id)->update([$w => json_encode(array_replace($was, array_intersect_key($new, $was)), JSON_UNESCAPED_UNICODE)]);
        }
        // وسلسلةُ المقياس نسخةٌ من حقله فتتبعه
        if (array_intersect_key($cols, \App\Support\Ops\Metrics::MEASURED)) $this->extras(1);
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
        preg_match_all('/z[qw](?:mail[12]@t\.local|title1z|1[0-9a-z]{4}z)|\+96599917\d+|10\.77\.88\.\d+|\d{4}-\d{2}-\d{2}|\d[\d,]*(?:\.\d+)?/i', $b, $hits);
        foreach (array_unique($hits[0]) as $h) {
            $k = strtolower($h);
            if (! isset($this->marks[$k])) $k = (string) preg_replace('/\.\d+$/', '', str_replace(',', '', $k));
            foreach ($this->marks[$k] ?? [] as $n) $out[$n] = 1;
        }

        return array_keys($out);
    }
}
