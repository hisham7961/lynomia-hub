<?php

namespace App\Support\Ops;

use App\Http\Controllers\Web\RoleController;
use App\Models\RecordVersion;
use App\Models\Setting;
use App\Support\Fabric\Keep\FactsReturn;
use App\Support\Platform\Modules\VersionRestore;
use App\Support\Workforce\PayrollMonth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **نسخةٌ احتياطيّةٌ تعود فوق قاعدةٍ كُتب فيها بعدها، أو على خادمٍ جديد.** النسخةُ هي الحقيقةُ لكلِّ ما تحمله، وما لا تحمله يبقى:
 *
 * - سجلٌّ كُتب بعدها بمفتاح سجلٍّ فيها يُخلي له مكانَه ويُسمّى (`BackupRoom`).
 * - سطورُ القيد والمسيّر والعرض جزءٌ منه لا تاريخٌ له: تعود كما كانت، ولا يبقى معها ما كُتب بعدها فيُجمع المبلغُ مرّتين.
 * - سجلٌّ له نسخٌ أحدثُ ممّا عاد إليه يأخذ رقماً فوقها، فلا يُنسب ما يُكتب غداً إلى لقطةٍ كُتبت قبل الاستعادة.
 * - ومفتاحٌ أو جلسةٌ على هذا الخادم تبقى كما هي الآن: ما أُبطل بعد النسخة لا تُعيده استعادةٌ إلى العمل. وما أُوقف كذلك (`BackupStopped`).
 * - وحقائقُ المصادر يشير بعضُها إلى بعض فتعود معاً، ومن نُسي بعدها يبقى منسيّاً (`FactsReturn`).
 * - ونسخةٌ اعتُمدت بعدها (خطّةٌ أو إجراء) تبقى هي النافذة وحدَها.
 */
final class BackupReturn
{
    public const AUDIT_ACTION = 'استعادة نسخة احتياطية';

    /** وقتُ آخر استعادة */
    public const AT = 'heartbeat.restored_at';

    /** سطورٌ هي السجلُّ نفسُه: الجدولُ ⇒ [عمودُ السجلّ، وحدتُه أو جدولُه] */
    private const PARTS = [
        'journal_lines' => ['entry_id', 'entries'],
        'payroll_lines' => ['run_id', 'payroll'],
        'quote_lines' => ['quote_id', 'quotes'],
        'quote_milestones' => ['quote_id', 'quotes'],
        'strategic_points' => ['version_id', 'strategic_plan_versions'],
        'strategic_goals' => ['version_id', 'strategic_plan_versions'],
        'strategic_measures' => ['version_id', 'strategic_plan_versions'],
        'strategic_initiatives' => ['version_id', 'strategic_plan_versions'],
        'decision_options' => ['round_id', 'decision_rounds'],
    ];

    /** أسماءُ ما ليس وحدة */
    private const CALLED = ['strategic_plan_versions' => 'نسخ الخطط', 'decision_rounds' => 'جولات القرارات'];

    /** ما لا ينفذ منه إلا واحد: الجدولُ ⇒ [ما تتبعه النسخ، رقمُها، حالتُها النافذة، ما يحلّ محلَّها من الأحدث، جدولُ الاسم وعمودُه، ما يُقال] */
    private const ONE = [
        'strategic_plan_versions' => [['plan_id'], 'version', 'in_force', ['in_force'], 'strategic_plans', 'name', 'خططٌ اعتُمدت لها بعد هذه النسخة نسخةٌ أحدث، فبقيت الأحدثُ نافذة'],
        'written_versions' => [['module', 'record_id'], 'number', 'in_force', ['in_force'], 'policies', 'title', 'إجراءاتٌ اعتُمد لها بعد هذه النسخة نصٌّ أحدث، فبقي الأحدثُ نافذاً'],
        // إعادةُ الفتح وحدَها تُخرج الجولةَ السابقة من النفاذ
        'decision_rounds' => [['decision_id'], 'round', 'agreed', null, 'decisions', 'title', 'قراراتٌ أُعيد فتحُها بعد هذه النسخة، فبقيت مفتوحةً على جولتها الأحدث'],
    ];

    /** مفاتيحُ دخولٍ وجلساتٌ وقواعدُ حظر: ما هو قائمٌ هنا أصدقُ ممّا في النسخة (رمزٌ أُبطل، وهاتفٌ أُخرج، ورابطٌ استُهلك) */
    private const AS_HERE = [
        'api_tokens', 'share_links', 'webauthn_credentials', 'sso_identities', 'user_devices', 'mobile_installations', 'mobile_sessions', 'mobile_stepup_grants',
        'push_tokens', 'account_activations', 'enrollment_tokens', 'endpoint_nonces', 'ip_rules',
        'outward_decisions',   // سجلٌّ يُضاف إليه ولا يُكتب فوقه
        'client_memberships', 'user_company_grants', 'user_company_permissions',   // عضويّةٌ أُوقفت، وشركةٌ أو صلاحيةٌ فيها سُحبت
        'legal_entity_grants',   // ووصولٌ إلى ملفٍّ قانونيٍّ سُحب، أو أُعطي بعدها
        'adviser_engagements', 'adviser_shares', 'adviser_questions', 'adviser_openings',   // وورقةٌ سُحبت من مستشارٍ أو ارتباطٌ أُنهي
        'law_qualified',   // وتأهيلُ مراجعٍ سُحب
        // وما قُرّر في القواعد بعدها: توقيعٌ أو اعتمادٌ أو نهايةٌ أو نظرٌ. ومصدرُها معها، فبصمتُها عليه
        'law_sources', 'law_rule_versions', 'law_source_watches', 'law_source_changes', 'law_source_moves', 'law_source_texts',
        // مفتاحُ مزوّدٍ سُحب، وعنوانُ رسائلَ أُغلق، ومضيفٌ رُفض، وحدُّ كلفةٍ أُنهي وما صُرف منه. والحسابُ مع مفتاحه: مفتاحُ متجرٍ لا يُرسَل إلى عنوان غيره
        'connect_accounts', 'connect_secrets', 'connect_hooks', 'connect_hosts', 'connect_storages', 'connect_budgets', 'connect_spendings',
    ];

    /** ما يفتح الحسابَ أو يوسّع ما يراه */
    private const DOORS = [
        'password' => 'كلمة المرور', 'totp_secret_cipher' => 'التحقق بخطوتين', 'totp_enabled' => 'التحقق بخطوتين', 'role_id' => 'الدور', 'companies' => 'الشركات', 'company_reach' => 'الشركات',
        'clients' => 'العملاء', 'account_type' => 'نوع الحساب', 'allowed_ips' => 'العناوين المسموحة', 'expires_at' => 'تاريخ الانتهاء',
    ];

    private const CHUNK = 500;

    /** @var list<string> ما يُقال لمن استعاد */
    public array $notes = [];

    /** سلسلةُ تدقيق هذا الخادم امتدادٌ لسلسلة النسخة: يبقى رأسُها حيث هو، وإلا قال الفحصُ «عبثٌ محتمل» ولا عبث */
    public readonly bool $sameChain;

    private readonly BackupRoom $room;

    private readonly BackupStopped $stopped;

    private readonly FactsReturn $facts;

    /** @var array{engagements: list<string>, shares: list<string>} ما أُغلق عن المستشارين قبل أن يُكتب شيء */
    private readonly array $shut;

    /** @var array<string, int>|null معرّفاتُ حسابات النسخة */
    private ?array $people = null;

    /** @param array<string, mixed> $db ما في ملفّ النسخة */
    public function __construct(private readonly array $db)
    {
        $this->room = new BackupRoom();
        $sealed = array_filter(array_column((array) ($db['_tables']['audits'] ?? []), 'hash'));
        $known = $sealed !== [] && DB::table('audits')->where('hash', end($sealed))->exists();
        $this->sameChain = $sealed === [] || $known;
        $this->stopped = new BackupStopped($db, $known);
        $this->facts = new FactsReturn((array) ($db['_tables'] ?? []), $known);
        $this->shut = \App\Support\Law\Advisers\AdviserDesk::shut();
    }

    /**
     * قبل كتابة صفوفِ جدول: ما يُكتب منها، وقد أُخلي مكانُه.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function ready(string $table, array $rows): array
    {
        if ($table === 'audit_chain' && $this->sameChain) return [];
        if ($table === 'outward_decisions') $rows = self::appended($rows);
        if (in_array($table, self::AS_HERE, true)) return BackupRoom::notHere($table, $this->stopped->keep($table, $rows));
        if (empty($this->db['_meta']['columns'])) $rows = self::derived($table, $rows);
        $rows = $this->stopped->keep($table, $rows);
        if (FactsReturn::holds($table)) return $this->facts->writes($table, $rows);
        $this->room->make($table, $rows);

        return $rows;
    }

    /**
     * سطورُ سجلٍّ تُضاف بترتيبها، ورقمُ ترتيبها يعطيه هذا الخادم: رقمُها هناك قد يكون هنا لغيرها.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function appended(array $rows): array
    {
        usort($rows, fn ($a, $b) => (int) ($a['seq'] ?? 0) <=> (int) ($b['seq'] ?? 0));

        return array_map(fn ($r) => array_diff_key($r, ['seq' => 1]), $rows);
    }

    /**
     * النسخُ الأقدمُ من v2.635.4 لا تحمل يومَ الحضور ولا شهرَ المسيّر مفتاحاً: بلا اشتقاقِه يعود المحذوفُ حيّاً ومعه ما كُتب بدلاً
     * منه لليوم نفسِه. ولا يُكتب إلا مرّةً لكلِّ يوم: في قاعدةٍ قديمةٍ قد يكون لليوم صفّان.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function derived(string $table, array $rows): array
    {
        [$column, $of, $key] = match ($table) {
            'attendance' => ['day_key', 'emp_id', fn ($r) => substr((string) ($r['date'] ?? ''), 0, 10)],
            'payroll_runs' => ['month_key', 'company_id', fn ($r) => (string) PayrollMonth::key((string) ($r['month'] ?? ''))],
            default => [null, null, null],
        };
        if ($column === null || ! Schema::hasColumn($table, $column)) return $rows;

        $seen = [];
        foreach ($rows as $i => $r) {
            $value = $key($r);
            $once = ($r[$of] ?? '') . '|' . $value;
            $rows[$i][$column] = $value === '' || isset($seen[$once]) ? null : $value;
            $seen[$once] = true;
        }

        return $rows;
    }

    /**
     * بريدُ الحساب الذي يعود. وإن صار بعد النسخة لحسابٍ ليس فيها: من هو قائمٌ هنا يبقى على بريده الآن فلا يفقد أحدٌ حسابَه،
     * وخادمٌ جديدٌ بُذر مالكُه بالبريد نفسِه يُخليه لصاحبه.
     */
    public function email(string $id, string $email, ?string $now): string
    {
        $this->people ??= array_flip(array_map('strval', array_column((array) ($this->db['users'] ?? []), 'id')));
        $other = DB::table('users')->where('email', $email)->where('id', '!=', $id)->orderBy('id')->first(['id', 'name', 'deleted_at']);
        if ($other === null) return $email;

        $at = DB::table('users')->where('id', $other->id);
        $free = mb_substr(substr((string) $other->id, 0, 8) . '.' . $email, 0, 190);
        if (isset($this->people[(string) $other->id])) {   // حسابان تبادلا بريديهما: لكلٍّ منهما صفُّه في النسخة
            $at->update(['email' => $free]);

            return $email;
        }
        if ($now !== null) {
            $this->notes[] = 'بريدُ حسابٍ في النسخة صار بعدها لحسابٍ آخر («' . $other->name . '»): بقي كلٌّ منهما على بريده الآن';

            return $now;
        }
        $at->update(['email' => $free, 'deleted_at' => $other->deleted_at ?? now()]);
        if ($other->deleted_at === null) $this->notes[] = 'حسابُ «' . $other->name . '» الذي كان على هذا الخادم نُقل إلى المحذوفات: بريدُه لحسابٍ عاد من النسخة، ويدخل صاحبُه بكلمة مروره يومَها';

        return $email;
    }

    /**
     * حسابٌ قائمٌ هنا رجع فيه ما يفتح باباً: كلمةُ مرورٍ بُدّلت بعد النسخة، أو حسابٌ أُوقف، أو دورٌ وشركاتٌ ضُيّقت. الاستعادةُ
     * تعيده كما كان، فيُسمّى ليُراجَع.
     *
     * @param array<string, mixed> $row ما سيُكتب
     */
    public function account(array $row, ?\stdClass $now): void
    {
        if ($now === null) return;
        if ($now->deleted_at !== null) {
            $this->notes[] = "راجِع الحساب: «{$row['name']}» حُذف بعد النسخة فيبقى محذوفاً";

            return;
        }
        $went = [];
        foreach (self::DOORS as $column => $label) {
            if (array_key_exists($column, $row) && self::value($row[$column]) != self::value($now->{$column} ?? null)) $went[$label] = $label;
        }
        $said = array_filter([
            $now->status !== $row['status'] ? "كان «{$now->status}» وعاد «{$row['status']}»" : null,
            $went === [] ? null : 'رجع إلى ما كان عليه يومَ النسخة: ' . implode('، ', $went),
        ]);
        if ($said !== []) $this->notes[] = "راجِع الحساب: «{$row['name']}» " . implode('، و', $said);
    }

    /** دورٌ ضُيّقت صلاحياتُه بعد النسخة يعود بها أوسع: يُسمّى @param array<string, mixed> $row ما سيُكتب */
    public function role(array $row, ?\stdClass $now): void
    {
        if ($now === null) return;
        $flags = array_intersect_key((array) self::value($now->flags), RoleController::FLAGS);
        $same = $flags == (array) self::value($row['flags']) && (bool) $now->is_owner === $row['is_owner'] && (string) $now->scope === (string) $row['scope']
            && (array) self::value($now->matrix) == (array) self::value($row['matrix']) && (array) self::value($now->field_rules) == (array) self::value($row['field_rules']);
        if (! $same) $this->notes[] = "راجِع الدور: «{$row['name']}» رجعت صلاحياتُه إلى ما كانت عليه يومَ النسخة";
    }

    /** القيمةُ كما تُقارن: قائمةُ JSON قائمةً بلا ترتيب، والفارغُ واحدٌ كيف كُتب */
    private static function value(mixed $v): mixed
    {
        $list = is_string($v) && $v !== '' && in_array($v[0], ['[', '{'], true) ? json_decode($v, true) : $v;
        if (is_array($list) && array_is_list($list)) sort($list);

        return $list === [] || $list === '' ? null : $list;
    }

    /** بعد كتابة الجداول كلِّها */
    public function settle(bool $truncate): void
    {
        $this->dropLaterParts($truncate);
        $this->numberAboveLater();
        $this->oneInForce();
        $this->oneOfEachSeed();
        $this->facts->settle();
        if (($n = \App\Support\Law\Advisers\AdviserDesk::keepShut($this->shut) + \App\Support\Law\Advisers\AdviserDesk::keepShut(\App\Support\Law\Advisers\AdviserDesk::shut())) > 0) $this->notes[] = "أُغلق عن المستشارين ما أُغلق بعد هذه النسخة أو بدّلته هي ({$n})، ولو عادت ورقتُه أو قضيتُه. يُسلَّم من جديد إن لزم";
        Cache::forget('webhooks:active');
        \App\Support\Platform\Outward\Outward::restored((array) ($this->db['_tables'] ?? []));
        array_push($this->notes, ...$this->stopped->said(), ...$this->facts->notes);
        $this->sayWhatMoved();
        if (! $truncate) return;

        $left = [];
        foreach (hub_modules() as $module => $def) {
            if ($module !== 'users' && ! array_key_exists($module, $this->db) && Schema::hasTable($def['table']) && DB::table($def['table'])->whereNull('deleted_at')->exists()) $left[] = self::called($module);
        }
        if ($left !== []) $this->notes[] = '‎--truncate لا يُفرغ وحدةً كانت فارغةً يومَ النسخة، فبقي ما كُتب بعدها في: ' . implode('، ', $left);
    }

    /** إعدادٌ من النسخة: أيُكتب، أم يبقى ما على هذا الخادم؟ */
    public function setting(string $key, mixed $value): bool
    {
        $why = $this->stopped->frozen($key, $value);
        if ($why !== null) $this->notes[] = $why;

        return $why === null;
    }

    /** أثرٌ للاستعادة في سجلّ التدقيق، ووقتُها: به يعرف التطبيقُ أن ما على الهاتف قد يكون ممّا كُتب بعد النسخة فيزامن من أوّله */
    public function mark(string $path, int $total): void
    {
        Setting::updateOrCreate(['key' => self::AT], ['value' => now()->toIso8601String()]);
        Cache::forget('settings:all');
        hub_audit(self::AUDIT_ACTION, null, null, basename($path), ['after' => ['السجلات' => $total] + ($this->notes === [] ? [] : ['ما قيل لمن استعاد' => implode("\n", $this->notes)])]);
    }

    /** سطورُ ما عاد هي ما في النسخة وحدَها. ومع التفريغ لا يبقى سطرٌ لسجلٍّ أُفرغ */
    private function dropLaterParts(bool $truncate): void
    {
        foreach (self::PARTS as $table => [$of, $module]) {
            $back = (array) ($this->db[$module] ?? $this->db['_tables'][$module] ?? []);
            // نسخةٌ لا تعرف هذا الجدول لا تقول إن السجلَّ كان بلا سطور
            $known = isset($this->db['_tables'][$table]) || in_array($table, (array) ($this->db['_meta']['tables'] ?? []), true);
            if (! $known || $back === [] || ! Schema::hasTable($table)) continue;
            $kept = array_flip(array_map('strval', array_column((array) ($this->db['_tables'][$table] ?? []), 'id')));
            $soft = Schema::hasColumn($table, 'deleted_at');
            $gone = 0;
            // والتفريغُ للوحدات وحدَها: نسخةُ خطّةٍ ليست في الملف باقيةٌ بما فيها
            foreach ($truncate && isset($this->db[$module]) ? [null] : array_chunk(array_column($back, 'id'), self::CHUNK) as $some) {
                $now = DB::table($table)->when($some !== null, fn ($q) => $q->whereIn($of, $some))->when($soft, fn ($q) => $q->whereNull('deleted_at'))->orderBy('id')->pluck('id');
                foreach ($now->map('strval')->reject(fn ($id) => isset($kept[$id]))->chunk(self::CHUNK) as $ids) {
                    $at = DB::table($table)->whereIn('id', $ids->all());
                    $gone += $soft ? $at->update(['deleted_at' => now()]) : $at->delete();
                }
            }
            if ($gone > 0) $this->notes[] = self::called($module) . ': أُزيل ما أُضيف إلى سطورها بعد هذه النسخة، فعاد كلُّ سجلٍّ بسطوره يومَها. ' . self::count($gone);
        }
    }

    /**
     * نسخةٌ كانت نافذةً يومَ النسخة الاحتياطية وحلّت محلَّها بعدها أحدث: كانت الاستعادةُ تعيدها نافذةً بجوارها فيُقرأ للخطة هدفان.
     * اعتمادُ الناس بعدها لا يضيع: الأحدثُ هي النافذة.
     */
    private function oneInForce(): void
    {
        foreach (self::ONE as $table => [$of, $number, $state, $by, $named, $name, $say]) {
            if (empty($this->db['_tables'][$table]) || ! Schema::hasTable($table)) continue;
            $late = DB::table("{$table} as was")->where('was.state', $state)->whereExists(function ($q) use ($table, $of, $number, $by) {
                $q->selectRaw('1')->from("{$table} as later")->whereColumn("later.{$number}", '>', "was.{$number}");
                foreach ($of as $c) $q->whereColumn("later.{$c}", "was.{$c}");
                if ($by !== null) $q->whereIn('later.state', $by);
            })->orderBy('was.id')->pluck('was.' . end($of), 'was.id')->all();
            if ($late === []) continue;
            foreach (array_chunk(array_keys($late), self::CHUNK) as $ids) DB::table($table)->whereIn('id', $ids)->update(['state' => 'replaced']);
            $names = DB::table($named)->whereIn('id', array_slice(array_unique(array_values($late)), 0, 10))->orderBy($name)->pluck($name)->all();
            $this->notes[] = $say . ': ' . implode('، ', $names) . '. ' . self::count(count($late));
        }
    }

    /** ما له نسخةٌ أحدثُ ممّا عاد إليه يأخذ رقماً فوقها ولقطةً بما عاد */
    private function numberAboveLater(): void
    {
        $raised = 0;
        foreach (hub_modules() as $module => $def) {
            $was = [];
            foreach ((array) ($this->db[$module] ?? []) as $r) if (isset($r['id'])) $was[(string) $r['id']] = (int) ($r['_v'] ?? 1);
            foreach (array_chunk($was, self::CHUNK, true) as $some) {
                $top = RecordVersion::query()->where('module', $module)->whereIn('record_id', array_keys($some))->groupBy('record_id')->selectRaw('record_id, max(version) as top')->pluck('top', 'record_id');
                foreach ($top as $id => $last) {
                    if ((int) $last <= $some[$id]) continue;
                    DB::table($def['table'])->where('id', $id)->update(['version' => (int) $last + 1]);
                    $m = self::model($def, (string) $id);
                    if ($m === null) continue;
                    DB::table('record_versions')->insertOrIgnore(['module' => $module, 'record_id' => $id, 'version' => (int) $last + 1,
                        'snapshot' => json_encode(VersionRestore::snapshot($m), JSON_UNESCAPED_UNICODE), 'changed_by' => null, 'created_at' => now()]);
                    $raised++;
                }
            }
        }
        if ($raised > 0) $this->notes[] = 'سجلاتٌ عُدّلت بعد هذه النسخة عادت كما كانت يومَها، وما كُتب بعدها باقٍ في «النسخ السابقة» لكلٍّ منها. ' . self::count($raised);

        // وقالبُ التوقيع مثلُها: تعديلُه بعد الاستعادة كان يسقط برقمٍ محجوز
        if (Schema::hasTable('sign_template_versions')) {
            foreach (DB::table('sign_template_versions')->groupBy('template_id')->selectRaw('template_id, max(version) as top')->pluck('top', 'template_id') as $id => $last) {
                DB::table('sign_templates')->where('id', $id)->where('version', '<=', (int) $last)->update(['version' => (int) $last + 1]);
            }
        }
    }

    /**
     * خادمٌ جديدٌ بُذر قبل الاستعادة: رمزُ الحساب الواحد صار حسابين فيذهب نصفُ الترحيل إلى غير حسابه، والدورُ الواحد دورين
     * فيُسند المبذورُ مكان ما ضبطه أصحابُه. فما لم يُستعمل من الحسابات يُنقل إلى المحذوفات، والأدوارُ تُسمّى ليحذفها من يديرها.
     */
    private function oneOfEachSeed(): void
    {
        $chart = (array) ($this->db['accounts2'] ?? []);
        $mine = array_flip(array_map('strval', array_column($chart, 'id')));
        $codes = [];
        foreach ($chart as $a) if (filled($a['code'] ?? null)) $codes[(string) $a['code']][] = (string) ($a['_x']['company_id'] ?? $a['companyId'] ?? '');
        $uses = [['journal_lines', 'acc_id']];
        foreach (hub_modules() as $def) foreach ($def['fields'] as $f) if (($f['ref'] ?? null) === 'accounts2') $uses[] = [$def['table'], $f['col']];

        [$moved, $used] = [[], []];
        foreach (array_chunk(array_map('strval', array_keys($codes)), self::CHUNK) as $some) {
            foreach (DB::table('ledger_accounts')->whereNull('deleted_at')->whereIn('code', $some)->orderBy('code')->orderBy('id')->get(['id', 'code', 'company_id']) as $a) {
                if (isset($mine[(string) $a->id]) || ! in_array((string) $a->company_id, $codes[(string) $a->code] ?? [], true)) continue;
                if (array_filter($uses, fn ($u) => DB::table($u[0])->where($u[1], $a->id)->exists())) {
                    $used[] = $a->code;
                    continue;
                }
                DB::table('ledger_accounts')->where('id', $a->id)->update(['deleted_at' => now()]);
                $moved[] = $a->code;
            }
        }
        if ($moved !== []) $this->notes[] = 'دليلُ الحسابات: حساباتٌ كانت على هذا الخادم برموز ما في النسخة ولم تُستعمل، نُقلت إلى المحذوفات. ' . self::count(count($moved));
        if ($used !== []) $this->notes[] = 'دليلُ الحسابات: رمزٌ واحدٌ لحسابين كلاهما مستعمل: ' . implode('، ', array_slice($used, 0, 10)) . '. وحّدهما قبل ترحيل قيدٍ جديد';

        $roles = (array) ($this->db['roles'] ?? []);
        $twins = $roles === [] ? [] : DB::table('roles')->whereIn('name', array_column($roles, 'name'))->whereNotIn('id', array_column($roles, 'id'))
            ->whereNotIn('id', DB::table('users')->whereNull('deleted_at')->whereNotNull('role_id')->select('role_id'))->orderBy('name')->pluck('name')->unique()->all();
        if ($twins !== []) $this->notes[] = 'أدوارٌ كانت على هذا الخادم بأسماء أدوار النسخة ولا يحملها أحد: ' . implode('، ', $twins) . '. احذفها من «الأدوار» لئلا تُسنَد بدل العائدة';
    }

    /** ما أخلى مفتاحَه: يُقال جملةً، ولكلِّ سجلٍّ أثرُه في تدقيقه */
    private function sayWhatMoved(): void
    {
        $modules = array_column(array_map(fn ($key, $def) => [$def['table'], $key], array_keys(hub_modules()), hub_modules()), 1, 0);
        $system = 0;
        foreach ($this->room->moved as $table => $ways) {
            $module = $modules[$table] ?? null;
            foreach ($ways as $how => $rows) {
                if ($module === null && $how !== 'mark') {
                    $system += count($rows);
                    continue;
                }
                $which = array_values(array_unique(array_filter(array_column(array_slice($rows, 0, 50), 'was'))));
                $names = ($which === [] ? '. ' : ': ' . implode('، ', array_slice($which, 0, 5)) . (count($which) > 5 ? '، …' : '') . '. ') . self::count(count($rows));
                $this->notes[] = ($module === null ? $table : self::called($module)) . ': ' . ($how === 'mark'
                    ? 'رقمٌ واحدٌ لسجلّين، بقي كلاهما وأُلحق برقم ما ليس في النسخة «' . BackupRoom::MARK . '»' . $names . ' إن كانا شيئاً واحداً فاحذف أحدهما، وإلا فأعطه رقماً جديداً'
                    : 'عاد ما في النسخة، ونُقل إلى المحذوفات ما كُتب بعدها بدلاً منه' . $names);
                if ($module !== null) foreach ($rows as $r) hub_audit(self::AUDIT_ACTION, $module, $r['id'], $r['now'] ?? $r['was'], ['before' => ['المفتاح' => $r['was']], 'after' => ['المفتاح' => $r['now'] ?? 'أُخلي لسجلِّ النسخة، ونُقل هذا إلى المحذوفات']]);
            }
        }
        if ($system > 0) $this->notes[] = 'جداولُ النظام: ما كُتب بعد هذه النسخة لما هو فيها حلّ محلّه ما فيها. ' . self::count($system);
    }

    private static function called(string $module): string
    {
        return '«' . (hub_mod($module)['label'] ?? self::CALLED[$module] ?? $module) . '»';
    }

    private static function count(int $n): string
    {
        return "العدد: {$n}";
    }

    /** @param array<string, mixed> $def */
    private static function model(array $def, string $id): ?Model
    {
        $class = '\\App\\Models\\' . ($def['model'] ?? '');

        return class_exists($class) ? $class::query()->withoutGlobalScopes()->find($id) : null;
    }
}
