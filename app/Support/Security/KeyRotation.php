<?php

namespace App\Support\Security;

use App\Support\Documents\Sealing\Resealing;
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
        'ai_run_steps' => ['result'],
        'ai_runs' => ['result'],
        'ask_threads' => ['title'],
        'ask_turns' => ['question', 'answer'],
        'carriers' => ['portal_password'],
        'connect_secrets' => ['sealed'],
        'fabric_ledger_entries' => ['about'],
        'fabric_movements' => ['about'],
        'fabric_person_keys' => ['secret'],
        'inbound_hooks' => ['secret'],
        'odoo_connections' => ['key_cipher'],
        'phone_numbers' => ['pin', 'puk'],
        'users' => ['totp_secret_cipher'],
        'vault_secrets' => ['secret_cipher'],
        'webhooks' => ['secret'],
    ];

    public const AUDIT = 'إعادة التعمية بمفتاح التطبيق القائم';

    /** ما بقي في آخر ليلة. ليومٍ واحد: من ذكر مفتاحاً سابقاً آخر لا يُقال له «اكتمل» بعدِّ ما قبله */
    private const LEFT = 'key-rotation:left:';

    public const CURRENT = 'current';

    /** بمفتاحٍ سابقٍ ما زال مذكوراً */
    public const OLDER = 'older';

    /** لا يفتحه مفتاحٌ على هذا الخادم. يبقى كما هو */
    public const UNREADABLE = 'unreadable';

    /** قُرئ ولم يُكتب. يبقى كما هو */
    public const UNWRITTEN = 'unwritten';

    private readonly Encrypter $current;

    public function __construct()
    {
        // بلا المفاتيح السابقة: فما فُتح به فهو تحت القائم
        $this->current = new Encrypter(Crypt::getKey(), (string) config('app.cipher'));
    }

    /**
     * ما هو تحت أيِّ مفتاح، بمكانه. وبـ`$write` يصير ما كان تحت مفتاحٍ سابقٍ تحت القائم.
     *
     * @return array<string, array{current: int, older: int, unreadable: int, unwritten: int}>
     */
    public function run(bool $write): array
    {
        $found = [];
        foreach (self::COLUMNS as $table => $columns) $found[$table] = $this->rows($table, 'id', $columns, $write, fn (array $row) => $this->renewed($row));
        $found['settings'] = $this->rows('settings', 'key', ['value'], $write, fn (array $row) => $this->setting((string) $row['value']));
        // لقطةُ سجلٍّ من قبل v2.335 تحمل سرَّه معمّى، والاستعادةُ تعيده
        $secrets = array_filter(array_map(fn (array $module) => self::COLUMNS[$module['table'] ?? ''] ?? null, (array) config('hub.modules')));
        $found['record_versions'] = $this->rows('record_versions', 'id', ['module', 'snapshot'], $write, fn (array $row) => $this->snapshot($row, $secrets[$row['module']]), fn ($q) => $q->whereIn('module', array_keys($secrets)));
        // الإعداداتُ مخبوءةٌ عشرَ دقائق: من نزع المفتاحَ السابق بعد هذا مباشرةً لا يقرأ منها ما عُمّي به
        if ($write) Cache::forget('settings:all');
        $found['files'] = $this->files($write);
        if ($write) Cache::put(self::memory(), self::sum($found, self::UNREADABLE) + self::sum($found, self::UNWRITTEN), now()->addHours(26));

        return $found;
    }

    /** أمذكورٌ في ملفّ البيئة مفتاحٌ سابق؟ */
    public static function hasOlderKey(): bool
    {
        return Crypt::getPreviousKeys() !== [];
    }

    /** ما بقي في آخر ليلة، ولا شيءَ إن لم تعمل بعد */
    public static function left(): ?int
    {
        $n = Cache::get(self::memory());

        return $n === null ? null : (int) $n;
    }

    /** @param array<string, array<string, int>> $found */
    public static function sum(array $found, string $what): int
    {
        return array_sum(array_column($found, $what));
    }

    private static function memory(): string
    {
        return self::LEFT . substr(hash_hmac('sha256', 'key rotation', Crypt::getKey()), 0, 16);
    }

    /**
     * @param list<string> $columns
     * @param \Closure(array<string, mixed>): array{0: list<string>, 1: array<string, string>} $each ما وُجد في الصفّ، وما يُكتب فيه
     * @return array{current: int, older: int, unreadable: int, unwritten: int}
     */
    private function rows(string $table, string $key, array $columns, bool $write, \Closure $each, ?\Closure $only = null): array
    {
        $found = self::none();
        $all = DB::table($table)->select([$key, ...$columns]);
        if ($only !== null) $only($all);
        $all->chunkById(200, function ($rows) use (&$found, $table, $key, $columns, $write, $each) {
            foreach ($rows as $row) {
                [$outcomes, $set] = $each((array) $row);
                foreach ($outcomes as $outcome) $found[$outcome]++;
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
    private function renewed(array $row): array
    {
        [$outcomes, $set] = [[], []];
        foreach ($row as $column => $value) {
            // ونصٌّ صريحٌ قديمٌ ليس من شأن المفتاح: `hub:encrypt-vault` يعمّيه
            if (! is_string($value) || ! Encrypter::appearsEncrypted($value)) continue;
            [$outcomes[], $again] = $this->again($value);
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
     * @param array<string, mixed> $row
     * @param list<string> $columns
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function snapshot(array $row, array $columns): array
    {
        $snapshot = json_decode((string) $row['snapshot'], true);
        if (! is_array($snapshot)) return [[], []];
        [$outcomes, $set] = $this->renewed(array_intersect_key($snapshot, array_flip($columns)));

        return [$outcomes, $set === [] ? [] : ['snapshot' => (string) json_encode($set + $snapshot, JSON_UNESCAPED_UNICODE)]];
    }

    /** @return array{current: int, older: int, unreadable: int, unwritten: int} */
    private function files(bool $write): array
    {
        $found = self::none();
        foreach (Resealing::files('report-exports/') as $path) {
            $is = Resealing::standing($path);
            if ($is === Resealing::PLAIN) continue;
            $found[match (true) {
                $is === Resealing::BROKEN => self::UNREADABLE,
                $is === Resealing::SEALED => self::CURRENT,
                default => ! $write || Resealing::seal($path) ? self::OLDER : self::UNWRITTEN,
            }]++;
        }

        return $found;
    }

    /** @return array{0: string, 1: ?string} تحت أيِّ مفتاح، وهو نفسُه تحت القائم إن لم يكن */
    private function again(string $sealed): array
    {
        try {
            $this->current->decryptString($sealed);

            return [self::CURRENT, null];
        } catch (DecryptException) {
            try {
                return [self::OLDER, $this->current->encryptString(Crypt::decryptString($sealed))];
            } catch (DecryptException) {
                return [self::UNREADABLE, null];
            }
        }
    }

    /** @return array{current: int, older: int, unreadable: int, unwritten: int} */
    private static function none(): array
    {
        return [self::CURRENT => 0, self::OLDER => 0, self::UNREADABLE => 0, self::UNWRITTEN => 0];
    }
}
