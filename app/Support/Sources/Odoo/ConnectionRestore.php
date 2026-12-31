<?php

namespace App\Support\Sources\Odoo;

use App\Models\OdooConnection;
use App\Support\Ops\Odoo;
use App\Support\Platform\Settings;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **اتصالاتُ أودو حين تُستعاد نسخة** (`hub:import`). النسخةُ هي الحقيقة، والاستعادةُ تقابل بـ`id` وحده:
 *
 * - صفٌّ هنا بمفتاحٍ فريدٍ في النسخة ومعرّفٍ آخر يتنحّى لصفّها، وما يشير إليه يُنقل إلى معرّفها أو يُمحى.
 * - وما استُورد من خادمٍ غيرِ الذي يعود إليه الاتصال، أو قُطع مسحُه، يُمحى ويُعاد من أوّله: نصفُه رقمٌ ناقص.
 * - وإذنُ الوجهة الخاصة لا تفتحه نسخة ({@see PrivateRoute::returning()}).
 */
final class ConnectionRestore
{
    /** أطولُ ما يُنتظر استيرادٌ جارٍ: يتجاوز ما يبقى من قفل تشغيلةٍ مجدولةٍ قُتلت */
    private const WAIT_SECONDS = 900;

    /** ما أُضيف إلى الصفّ بعد `key_cipher`: نسخةٌ أقدمُ منه لا تذكره */
    private const LATER = ['protocol' => null, 'page_size' => null, 'timeout_seconds' => null, 'key_ends_on' => null, 'health' => null, 'failed_at' => null, 'failed_kind' => null,
        'failed_why' => null, 'rights' => null, 'rights_found' => null, 'rights_at' => null, 'purge_at' => null, 'purged_at' => null, 'purged_companies' => null];

    /** @var list<string> ما يلزم أن يعرفه من استعاد */
    public array $notes = [];

    /** @var list<string> اتصالاتٌ كانت وجهتُها الخاصة مفتوحةً هنا أو في النسخة */
    private array $open = [];

    /** مفتاحُ الاتصال الافتراضي قبل الاستعادة */
    private string $key = '';

    /** أُفرغت إعداداتُه هنا بعد النسخة، وهو الخادمُ نفسُه: يبقى متوقّفاً */
    private bool $paused = false;

    /** @var array<string, mixed>|null صفُّ اتصال الإعدادات في النسخة */
    private ?array $default = null;

    /**
     * @param  array<string, list<array<string, mixed>>>  $tables  الجداولُ الخام كما في النسخة
     * @param  array<string, mixed>  $settings  وإعداداتُها
     */
    public function __construct(private readonly array $tables, private readonly array $settings) {}

    /**
     * ينفّذ الاستعادةَ ولا استيرادَ ولا مسحَ معها: تشغيلةٌ جاريةٌ قرأت الاتصالَ كما كان، وتكتب به بعد أن عاد إلى غيره.
     *
     * @param  callable(): mixed  $work
     * @param  callable(string): mixed  $waiting  يُقال له اسمُ ما يُنتظر
     * @return bool false = لم ينتهِ الجاري، ولم يُكتب شيء
     */
    public static function alone(callable $work, callable $waiting): bool
    {
        $held = [];
        try {
            foreach (OdooConnection::withTrashed()->orderBy('id')->pluck('name', 'id') as $id => $name) {
                $lock = MirrorSync::lock((string) $id, 3600);
                if (! $lock->get()) {
                    $waiting((string) $name);
                    try {
                        $lock->block(self::WAIT_SECONDS);
                    } catch (LockTimeoutException) {
                        return false;
                    }
                }
                $held[] = $lock;
            }
            $work();

            return true;
        } finally {
            foreach ($held as $lock) $lock->release();
        }
    }

    /** قبل كتابة الجداول الخام، وفي معاملتها: يُفسح لصفوف النسخة @return array<string, list<array<string, mixed>>> ما يُكتب منها */
    public function rows(): array
    {
        $t = $this->tables;
        if (! OdooConnection::extended()) return $t;
        $this->key = Odoo::storedKey();
        $back = array_column($t['odoo_connections'] ?? [], null, 'id');
        foreach ($back as $b) if (($b['adopted_from'] ?? null) !== null) $this->default = $b;
        $ids = [];   // الاتصالُ ⇒ رقمُ الشركة في أودو ⇒ معرّفُ صفّها في النسخة
        foreach ($t['odoo_companies'] ?? [] as $r) $ids[(string) $r['connection_id']][(int) $r['odoo_id']] = (string) $r['id'];

        $now = DB::table('odoo_connections')->orderBy('id')->get()->map(fn (object $c) => (array) $c)->keyBy('id')->all();
        $mine = null;
        foreach ($now as $id => $c) {
            if ($c['adopted_from'] !== null) $mine = $c;
            $b = $back[$id] ?? ($c['adopted_from'] !== null ? $c : null);
            if ($b === null) continue;
            $half = $c['purge_at'] !== null && $c['purged_at'] === null;
            if ($half || ($b['purged_at'] ?? null) !== null || ! $this->same($c, $b)) $this->erase($c);
        }
        $this->paused = $mine !== null && Odoo::for(null)->incomplete() && ! in_array('', $this->told(['odoo.url', 'odoo.db', 'odoo.key']), true) && $this->same($mine, $mine);
        if ($mine !== null && $this->default !== null && $mine['id'] !== $this->default['id']) $this->stepAside($mine, $this->default, $ids, isset($back[$mine['id']]));
        $this->oneRowEach($ids);

        foreach ($t['odoo_connections'] ?? [] as $i => $b) {
            if (array_key_exists('purge_at', $b)) break;
            $c = $now[$b['id']] ?? null;
            $kept = $c !== null && $c['purge_at'] === null && $c['key_cipher'] === ($b['key_cipher'] ?? null) && $this->same($c, $b);
            $t['odoo_connections'][$i] = $b + ($kept ? array_intersect_key($c, self::LATER) : self::LATER);
        }
        $this->open = PrivateRoute::all()->whereNotNull('allowed_at')->keys()->all();
        if (isset($t['odoo_private_routes'])) {
            foreach ($t['odoo_private_routes'] as $r) if (($r['allowed_at'] ?? null) !== null) $this->open[] = (string) $r['connection_id'];
            $t['odoo_private_routes'] = PrivateRoute::returning($t['odoo_private_routes']);
        }

        return $t;
    }

    /** إعدادٌ من النسخة: أيُكتب؟ ما أُوقف هنا بعدها يبقى متوقّفاً، ومفتاحُه لا يعود وحدَه */
    public function setting(string $key): bool
    {
        return ! $this->paused || ! in_array($key, ['odoo.url', 'odoo.db', 'odoo.user', 'odoo.key'], true);
    }

    /** وبعد الإعدادات: ما يُعرف بعد أن عادت كلُّها */
    public function finish(): void
    {
        if (! OdooConnection::extended()) return;
        if ($this->paused) $this->notes[] = '«' . DefaultConnection::NAME . '» أُوقف هنا بعد هذه النسخة فبقي متوقّفاً. لتشغيله اكتب بياناتِه في الإعدادات';
        // مفتاحٌ عاد بلا رابطٍ ولا صفٍّ يقول خادمَه: لو بقي لأُرسل إلى أوّل خادمٍ يُكتب
        if ($this->default === null && Odoo::for(null)->host() === '' && Odoo::storedKey() !== '' && Odoo::storedKey() !== $this->key) {
            Settings::put('odoo.key', '', 'import');
            $this->notes[] = 'مفتاحُ «' . DefaultConnection::NAME . '» في النسخة بلا رابطِ خادمه، فلم يُحفظ: يُكتب مع الرابط';
        }
        // عاد مفتاحٌ آخر، ولا صفَّ في النسخة يقول تاريخَه: ما كُتب هنا كان لما قبله
        if ($this->default === null && $this->key !== Odoo::storedKey()) DefaultConnection::follow(['odoo.key']);

        foreach (PrivateRoute::all()->keys() as $id) {
            $url = $id === 'default' ? Odoo::for(null)->host() : (string) OdooConnection::query()->find($id)?->url;
            // إعداداتٌ فُرّغت توقّفٌ لا عنوانٌ آخر
            if ($id !== 'default' || $url !== '') PrivateRoute::dropUnless($id, $url);
        }
        foreach (array_diff(array_unique($this->open), PrivateRoute::all()->whereNotNull('allowed_at')->keys()->all()) as $id) {
            $name = $id === 'default' ? DefaultConnection::NAME : (string) OdooConnection::withTrashed()->find($id)?->name;
            $this->notes[] = 'وجهةُ «' . $name . '» الخاصة مغلقةٌ الآن: لم يُؤذن على هذا الخادم بالعنوان الذي عاد من النسخة. يأذن بها المالكُ من شاشة خوادم أودو';
        }

        // شركاتٌ أُفرغت مع `--truncate` ولا تحملها النسخة: لا يبقى ربطٌ بما لا وجودَ له
        $lost = DB::table('odoo_companies')->whereNotNull('company_id')->whereNotIn('company_id', DB::table('companies')->select('id'))
            ->update(['company_id' => null, 'mapped_by' => null, 'mapped_at' => null, 'updated_at' => now()]);
        if ($lost > 0) $this->notes[] = 'شركاتٌ من أودو فُكّ ربطُها، فشركاتُها هنا ليست في النسخة: ' . $lost;
    }

    /**
     * أهو الخادمُ والقاعدةُ اللذان استُورد منهما ما هنا؟ ولاتصال الإعدادات ما في الإعدادات العائدة.
     *
     * @param  array<string, mixed>  $c  الصفُّ هنا
     * @param  array<string, mixed>  $b  وكما يعود
     */
    private function same(array $c, array $b): bool
    {
        [$url, $db] = [trim((string) $b['url']), trim((string) $b['db'])];
        if (($b['adopted_from'] ?? null) !== null) {
            $set = $this->told(['odoo.url', 'odoo.db']);
            if (! in_array('', $set, true)) [$url, $db] = $set;
        }

        return OdooAddress::same($url, (string) $c['url']) && $db === (string) $c['db'];
    }

    /** @param list<string> $keys @return list<string> إعداداتٌ كما هي في النسخة */
    private function told(array $keys): array
    {
        return array_map(fn (string $k) => trim((string) Settings::flat($this->settings[$k] ?? null)), $keys);
    }

    /** يُمحى ما استُورد له كلُّه، ومواضعُ استيراده: يبدأ من أوّله @param array<string, mixed> $c */
    private function erase(array $c): void
    {
        if (ConnectionData::any((string) $c['id'])) $this->notes[] = 'يُعاد استيرادُ «' . $c['name'] . '» من أوّله: ما كان هنا منه لا يطابق ما عاد من النسخة';
        foreach (array_keys(ConnectionData::TABLES) as $table) DB::table($table)->where('connection_id', $c['id'])->delete();
    }

    /**
     * صفُّ اتصال الإعدادات هنا يتنحّى لصفّه في النسخة. وشركاتٌ اكتُشفت بعدها تنتقل إليه بربطها، والباقي يُستورد من جديد.
     *
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $its
     * @param  array<string, array<int, string>>  $ids
     */
    private function stepAside(array $mine, array $its, array $ids, bool $inBackup): void
    {
        $companies = DB::table('odoo_companies');
        if ($this->same($mine, $its)) {
            $there = [...array_keys($ids[(string) $its['id']] ?? []), ...(clone $companies)->where('connection_id', $its['id'])->pluck('odoo_id')->all()];
            (clone $companies)->where('connection_id', $mine['id'])->whereNotIn('odoo_id', $there)->update(['connection_id' => $its['id']]);
        }
        $this->erase($mine);
        $row = DB::table('odoo_connections')->where('id', $mine['id']);
        $inBackup ? $row->update(['adopted_from' => null]) : $row->delete();
    }

    /** شركةٌ من أودو لها هنا معرّفٌ غيرُ معرّفها في النسخة: ما استُورد لها ينتقل إليه @param array<string, array<int, string>> $ids */
    private function oneRowEach(array $ids): void
    {
        $whose = array_filter(array_keys(ConnectionData::TABLES), fn (string $table) => Schema::hasColumn($table, 'odoo_company_id'));
        foreach (DB::table('odoo_companies')->whereIn('connection_id', array_keys($ids))->orderBy('id')->get(['id', 'connection_id', 'odoo_id']) as $y) {
            $x = $ids[$y->connection_id][(int) $y->odoo_id] ?? $y->id;
            if ($x === $y->id) continue;
            foreach ($whose as $table) DB::table($table)->where('odoo_company_id', $y->id)->update(['odoo_company_id' => $x]);
            DB::table('odoo_companies')->where('id', $y->id)->delete();
        }
    }
}
