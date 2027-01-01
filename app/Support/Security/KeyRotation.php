<?php

namespace App\Support\Security;

use App\Models\Setting;
use App\Support\Documents\Sealing\Resealing;
use App\Support\Platform\Approvals\HeldSecrets;
use App\Support\Platform\SchemaCache;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Platform/EncryptedAtRest.php
 *
 * **كلُّ ما يُعمّى بمفتاح التطبيق قبل أن يُحفظ، وكيف يُنقل إلى مفتاحٍ جديد.** بعد تغيير `APP_KEY` يبقى ما حُفظ قبله
 * مقروءاً ما دام المفتاحُ السابق في `APP_PREVIOUS_KEYS`. وهنا يُعاد تعميتُه بالقائم، ثم يُنزع السابقُ من الخادم.
 *
 * تُفتح القيمةُ لتُغلق وحدَه، ولا يخرج من هنا إلا أعداد. وتُكتب بجانب النموذج: السجلُّ لم يتغيّر، فلا نسخةَ ولا أثرَ
 * ولا تاريخَ تعديل. وكلُّ صفٍّ يُنهى وحدَه تحت قفله، فمن انقطع يُعاد تشغيلُه.
 */
final class KeyRotation
{
    /** أعمدةٌ قيمتُها كلُّها نصٌّ معمّى. ويسقط `KeyRotationTest` بعمودٍ مشفّرٍ في نموذجٍ لم يُكتب هنا */
    public const COLUMNS = [
        'account_recoveries' => ['secret'],
        'ai_run_steps' => ['result'],
        'ai_runs' => ['result'],
        'ask_threads' => ['title', 'file'],
        'ask_turns' => ['question', 'answer'],
        'carriers' => ['portal_password'],
        'connect_deliveries' => ['sealed'],
        'connect_hooks' => ['sealed', 'sealed_before'],
        'connect_secrets' => ['sealed'],
        'fabric_ledger_entries' => ['about'],
        'fabric_movements' => ['about'],
        'fabric_person_keys' => ['secret'],
        'inbound_hooks' => ['secret'],
        'legal_dividend_payments' => ['paid_identifier'],
        'legal_entity_facts' => ['value'],
        'odoo_connections' => ['key_cipher'],
        'phone_numbers' => ['pin', 'puk'],
        'users' => ['totp_secret_cipher'],
        'vault_secrets' => ['secret_cipher'],
        'webhooks' => ['secret'],
    ];

    /**
     * كان الحفظُ يعمّي المعمّى فيها ثانيةً إن غاب مفتاحُه (قبل v2.643.0)، فتُفكّ الطبقتان وتُكتب واحدة. وما عداها كلامُ
     * الناس: لا يُنظر إلى ما في داخله، فقد يكتب أحدُهم ما يشبه المعمّى.
     */
    private const TWICE = ['carriers', 'inbound_hooks', 'odoo_connections', 'phone_numbers', 'users', 'vault_secrets', 'webhooks'];

    public const AUDIT = 'إعادة التعمية بمفتاح التطبيق القائم';

    public const CURRENT = 'current';

    /** بمفتاحٍ سابقٍ ما زال مذكوراً */
    public const OLDER = 'older';

    /** لا يفتحه مفتاحٌ على هذا الخادم. يبقى كما هو */
    public const UNREADABLE = 'unreadable';

    /** قُرئ ولم يُكتب. يبقى كما هو */
    public const UNWRITTEN = 'unwritten';

    /** ملفٌّ لا يقرؤه مستخدمُ الأمر، فلا يُعرف بأيِّ مفتاحٍ هو */
    public const UNREAD = 'unread';

    /** كم موضعاً يُسمّى مما بقي */
    private const NAMED = 20;

    private readonly Encrypter $current;

    /** @var list<string> أوّلُ ما بقي كما هو: جدولُه ومعرّفُه، أو مسارُه. لا قيمتُه */
    private array $kept = [];

    public function __construct()
    {
        // بلا المفاتيح السابقة: فما فُتح به فهو تحت القائم
        $this->current = new Encrypter(Crypt::getKey(), (string) config('app.cipher'));
    }

    /**
     * ما هو تحت أيِّ مفتاح، بمكانه. وبـ`$write` يصير ما كان تحت مفتاحٍ سابقٍ تحت القائم.
     *
     * @return array<string, array{current: int, older: int, unreadable: int, unwritten: int, unread: int}>
     */
    public function run(bool $write): array
    {
        [$found, $this->kept] = [[], []];
        foreach (self::COLUMNS as $table => $columns) $found[$table] = $this->rows($table, 'id', $columns, $write, fn (array $row) => $this->renewed($row, in_array($table, self::TWICE, true)));
        $found['settings'] = $this->rows('settings', 'key', ['value'], $write, fn (array $row) => $this->setting((string) $row['value']));
        $found['approvals'] = $this->rows('approvals', 'id', HeldSecrets::columns(), $write, fn (array $row) => $this->waiting($row, true), fn ($q) => $q->whereIn('mod', HeldSecrets::modules())->whereNotNull('payload'));
        // لقطةُ سجلٍّ من قبل v2.335 تحمل سرَّه معمّى، والاستعادةُ تعيده
        $of = array_filter(array_map(fn (array $module) => self::COLUMNS[$module['table'] ?? ''] ?? null, (array) config('hub.modules')));
        $found['record_versions'] = $this->rows('record_versions', 'id', ['module', 'snapshot'], $write, fn (array $row) => $this->snapshot($row, $of[$row['module']] ?? null), fn ($q) => $q->whereIn('module', [...array_keys($of), 'approvals']));
        $secrets = self::sum($found, self::UNREADABLE);
        $found['files'] = $this->files($write);
        $left = array_sum(array_map(fn (string $what) => self::sum($found, $what), [self::UNREADABLE, self::UNWRITTEN, self::UNREAD, ...($write ? [] : [self::OLDER])]));
        // في القاعدة لا في الخبيئة، ومعه بصمةُ المفتاح: من بدّله بعد هذا العدّ يُعرف قبل الليل
        Setting::updateOrCreate(['key' => 'heartbeat.rekey.left'], ['value' => ['key' => self::mark(), 'left' => $left, 'secrets' => $secrets, 'files' => $found['files'][self::UNREADABLE]]]);
        // الإعداداتُ مخبوءةٌ عشرَ دقائق: من نزع المفتاحَ السابق بعد هذا مباشرةً لا يقرأ منها ما عُمّي به
        Cache::forget('settings:all');

        return $found;
    }

    /** أين ما بقي كما هو، ليُصلَح. @return list<string> */
    public function kept(): array
    {
        return $this->kept;
    }

    /** أمذكورٌ في ملفّ البيئة مفتاحٌ سابق؟ */
    public static function hasOlderKey(): bool
    {
        return Crypt::getPreviousKeys() !== [];
    }

    /**
     * آخرُ عدّ: ما بقي كلُّه، وما لا يفتحه مفتاحٌ من أسرار القاعدة، ومن الملفات.
     *
     * @return array{same: bool, left: int, secrets: int, files: int}|null لم يُعدّ بعد. و`same` = لم يُبدَّل المفتاحُ بعده
     */
    public static function last(): ?array
    {
        $last = setting('heartbeat.rekey.left');

        return ! is_array($last) ? null : ['same' => ($last['key'] ?? '') === self::mark(), 'left' => (int) ($last['left'] ?? 0), 'secrets' => (int) ($last['secrets'] ?? 0), 'files' => (int) ($last['files'] ?? 0)];
    }

    /** @param array<string, array<string, int>> $found */
    public static function sum(array $found, string $what): int
    {
        return array_sum(array_column($found, $what));
    }

    /** بصمةٌ يُعرف بها المفتاحُ ولا يُعرف منها */
    private static function mark(): string
    {
        return substr(hash_hmac('sha256', 'key rotation', Crypt::getKey()), 0, 16);
    }

    private function keep(string $where): void
    {
        if (count($this->kept) < self::NAMED) $this->kept[] = $where;
    }

    /**
     * @param list<string> $columns
     * @param \Closure(array<string, mixed>): array{0: list<string>, 1: array<string, string>} $each ما وُجد في الصفّ، وما يُكتب فيه
     * @return array{current: int, older: int, unreadable: int, unwritten: int, unread: int}
     */
    private function rows(string $table, string $key, array $columns, bool $write, \Closure $each, ?\Closure $only = null): array
    {
        $found = self::none();
        if (! SchemaCache::hasTable($table)) return $found;   // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: لا سرَّ فيه بعد
        // عمودٌ وصلت شيفرتُه قبل هجرته: لا سرَّ فيه بعد
        $columns = array_values(array_filter($columns, fn (string $c) => SchemaCache::hasColumn($table, $c)));
        if ($columns === []) return $found;
        $all = DB::table($table)->select([$key, ...$columns]);
        if ($only !== null) $only($all);
        // ونصُّ ملفٍّ مرفقٍ قد يبلغ ثلثَي ميغابايت
        $all->chunkById($table === 'ask_threads' ? 20 : 200, function ($rows) use (&$found, $table, $key, $columns, $write, $each) {
            foreach ($rows as $row) {
                [$outcomes, $set] = $each((array) $row);
                foreach ($outcomes as $outcome) $found[$outcome]++;
                if (in_array(self::UNREADABLE, $outcomes, true)) $this->keep($table . ' ' . $row->{$key});
                if (! $write || $set === []) continue;
                // ثم تحت القفل بما فيه الآن: من غيّره أثناء ذلك لا يُعاد إلى ما كان
                DB::transaction(function () use ($table, $key, $columns, $row, $each) {
                    $now = (array) DB::table($table)->where($key, $row->{$key})->lockForUpdate()->first($columns);
                    $set = $now === [] ? [] : $each($now)[1];
                    if ($set !== []) DB::table($table)->where($key, $row->{$key})->update($set);
                });
            }
        }, $key);

        return $found;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function renewed(array $row, bool $twice): array
    {
        [$outcomes, $set] = [[], []];
        foreach ($row as $column => $value) {
            // ونصٌّ صريحٌ قديمٌ ليس من شأن المفتاح: `hub:encrypt-vault` يعمّيه
            if (! is_string($value) || ! Encrypter::appearsEncrypted($value)) continue;
            [$outcomes[], $again] = $this->again($value, $twice);
            if ($again !== null) $set[$column] = $again;
        }

        return [$outcomes, $set];
    }

    /**
     * قيمةُ الإعداد تُحفظ JSON، فالمعمّاةُ نصٌّ بين علامتيه يبدأ بـ`enc:`
     *
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function setting(string $value): array
    {
        $value = json_decode($value, true);
        if (! is_string($value) || ! str_starts_with($value, 'enc:')) return [[], []];
        [$outcome, $again] = $this->again(substr($value, 4));

        return [[$outcome], $again === null ? [] : ['value' => (string) json_encode('enc:' . $again)]];
    }

    /**
     * سرٌّ ينتظر القرار داخل حمولة طلبه. وما كتبه صاحبُ الطلب لا يُنظر إلى ما في داخله.
     *
     * @param array<string, mixed> $approval صفُّ الطلب، أو لقطتُه
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function waiting(array $approval, bool $row): array
    {
        $payload = json_decode((string) ($approval['payload'] ?? ''), true);
        if (! is_array($payload)) return [[], []];
        [$outcomes, $set] = $this->renewed(array_intersect_key($payload, array_flip(HeldSecrets::keys((string) ($approval['mod'] ?? '')))), false);
        if ($set === []) return [$outcomes, []];
        $again = (string) json_encode(array_replace($payload, $set), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return [$outcomes, $row ? HeldSecrets::rewritten($approval, $again) : ['payload' => $again]];
    }

    /**
     * @param array<string, mixed> $row
     * @param ?list<string> $columns أعمدةُ السرّ في الجدول. وفراغُها لقطةُ طلب
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function snapshot(array $row, ?array $columns): array
    {
        $snapshot = json_decode((string) $row['snapshot'], true);
        if (! is_array($snapshot)) return [[], []];
        [$outcomes, $set] = $columns === null ? $this->waiting($snapshot, false) : $this->renewed(array_intersect_key($snapshot, array_flip($columns)), true);

        return [$outcomes, $set === [] ? [] : ['snapshot' => (string) json_encode($set + $snapshot, JSON_UNESCAPED_UNICODE)]];
    }

    /** @return array{current: int, older: int, unreadable: int, unwritten: int, unread: int} */
    private function files(bool $write): array
    {
        $found = self::none();
        foreach (Resealing::files() as $name => $path) {
            $is = Resealing::standing($path);
            if ($is === Resealing::PLAIN) continue;
            $outcome = match (true) {
                $is === Resealing::BROKEN => self::UNREADABLE,
                $is === Resealing::UNREAD => self::UNREAD,
                $is === Resealing::SEALED => self::CURRENT,
                default => ! $write || Resealing::seal($path) ? self::OLDER : self::UNWRITTEN,
            };
            $found[$outcome]++;
            if (in_array($outcome, [self::UNREADABLE, self::UNREAD, self::UNWRITTEN], true)) $this->keep($name);
        }

        return $found;
    }

    /** @return array{0: string, 1: ?string} تحت أيِّ مفتاح، وهو نفسُه تحت القائم إن لم يكن */
    private function again(string $sealed, bool $twice = false): array
    {
        [$is, $plain] = $this->opened($sealed);
        while ($twice && $is !== self::UNREADABLE && Encrypter::appearsEncrypted($plain)) {
            [$inside, $plain] = $this->opened($plain);
            $is = $inside === self::UNREADABLE ? $inside : self::OLDER;
        }

        return [$is, $is === self::OLDER ? $this->current->encryptString($plain) : null];
    }

    /** @return array{0: string, 1: string} تحت أيِّ مفتاح، وما في داخله */
    private function opened(string $sealed): array
    {
        try {
            return [self::CURRENT, $this->current->decryptString($sealed)];
        } catch (DecryptException) {
            try {
                return [self::OLDER, Crypt::decryptString($sealed)];
            } catch (DecryptException) {
                return [self::UNREADABLE, ''];
            }
        }
    }

    /** @return array{current: int, older: int, unreadable: int, unwritten: int, unread: int} */
    private static function none(): array
    {
        return [self::CURRENT => 0, self::OLDER => 0, self::UNREADABLE => 0, self::UNWRITTEN => 0, self::UNREAD => 0];
    }
}
