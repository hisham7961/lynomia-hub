<?php

namespace Tests\Feature\Sealing;

use App\Casts\EncryptedOrPlain;
use App\Models\Approval;
use App\Models\Client;
use App\Models\PhoneNumber;
use App\Models\VaultSecret;
use App\Models\Webhook;
use App\Support\Documents\Sealing\SealedFile;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Platform\ApprovalService;
use App\Support\Platform\Settings;
use App\Support\Security\KeyRotation;
use App\Support\Security\SecurityPosture;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Platform/KeyRotationTest.php
 *
 * من بدّل مفتاحَ التطبيق لأنه تسرّب لا يأمن حتى يُنزع السابقُ من الخادم، ولا يُنزع وفيه ما لا يُفتح إلا به.
 */
class KeyRotationTest extends SealingCase
{
    private const SECRET = 'INVENTED-SECRET-NOBODY-PRINTS';

    /** صفٌّ في كلِّ جدولٍ فيه عمودٌ معمّى، وإعدادٌ، ولقطةُ سجلٍّ قديمة، وملفٌّ مختوم @return array<string, string> الجدولُ ⇒ معرّفُ صفّه */
    private function world(): array
    {
        // الصفوفُ للتعمية وحدَها: ما تشير إليه لا يلزم
        Schema::disableForeignKeyConstraints();
        $ids = [];
        foreach (KeyRotation::COLUMNS as $table => $columns) {
            $row = [];
            foreach (Schema::getColumns($table) as $c) {
                if ($c['nullable'] || $c['default'] !== null || $c['auto_increment']) continue;
                $row[$c['name']] = match (true) {
                    // رقمٌ يشير إلى صفٍّ رقمُه تزايديّ (`fabric_record_id`) ليس UUID
                    (bool) preg_match('/int|decimal|double|float|numeric/i', $c['type_name']) => 1,
                    $c['name'] === 'id', str_ends_with($c['name'], '_id') => (string) Str::uuid(),
                    (bool) preg_match('/date|time/i', $c['type_name']) => '2026-01-01 00:00:00',
                    default => Str::random(min(12, preg_match('/\((\d+)\)/', $c['type'], $m) ? (int) $m[1] : 12)),
                };
            }
            foreach ($columns as $c) $row[$c] = Crypt::encryptString(self::SECRET . "-{$table}-{$c}");
            if (isset($row['id'])) DB::table($table)->insert($row);
            $ids[$table] = (string) ($row['id'] ?? DB::table($table)->insertGetId($row));
        }
        Schema::enableForeignKeyConstraints();

        // من باب الإعدادات نفسِه: قيمتُه تُحفظ JSON لا نصاً
        Settings::put('mail.password', self::SECRET . '-mail', 'test');
        $this->assertStringStartsWith('"enc:', (string) DB::table('settings')->where('key', 'mail.password')->value('value'));
        DB::table('record_versions')->insert(['module' => 'vault', 'record_id' => $ids['vault_secrets'], 'version' => 1, 'created_at' => now(),
            'snapshot' => json_encode(['title' => 'الاسم', 'secret_cipher' => Crypt::encryptString(self::SECRET . '-snapshot'), 'notes' => null], JSON_UNESCAPED_UNICODE)]);
        $this->sealing();
        Storage::disk('local')->put('hub/att/contract.pdf', self::pdf());
        Storage::disk('local')->put('dataroom/deal.pdf', self::pdf());

        return $ids;
    }

    /** يُقرأ كلُّه بالمفتاح القائم وحدَه */
    private function assertAllReadable(array $ids): void
    {
        foreach (KeyRotation::COLUMNS as $table => $columns) {
            $row = (array) DB::table($table)->where('id', $ids[$table])->first();
            foreach ($columns as $c) $this->assertSame(self::SECRET . "-{$table}-{$c}", Crypt::decryptString($row[$c]), "{$table}.{$c}");
        }
        $this->assertSame(self::SECRET . '-mail', setting('mail.password'));
        $snapshot = json_decode((string) DB::table('record_versions')->sole()->snapshot, true);
        $this->assertSame(['الاسم', self::SECRET . '-snapshot', null], [$snapshot['title'], Crypt::decryptString($snapshot['secret_cipher']), $snapshot['notes']]);
        foreach (['hub/att/contract.pdf', 'dataroom/deal.pdf'] as $path) $this->assertSealed($path, self::pdf());
    }

    public function test_everything_kept_under_the_old_key_moves_to_the_new_one_and_nothing_is_printed(): void
    {
        $ids = $this->world();
        $n = array_sum(array_map('count', KeyRotation::COLUMNS)) + 4;
        $this->travel(5)->minutes();
        $before = DB::table('vault_secrets')->where('id', $ids['vault_secrets'])->value('updated_at');
        $old = $this->newKey();

        $said = $this->said('hub:rekey', 1);
        $this->assertStringContainsString("ما زال بمفتاح سابق: {$n}.", $said);
        $this->assertSame(self::SECRET . '-mail', setting('mail.password'), 'لا يُقرأ ما عُمّي بالسابق وهو مذكور');
        $said .= $this->said('hub:rekey --write', 0);
        $this->assertStringContainsString('احذف السابق من APP_PREVIOUS_KEYS', $said);
        $this->assertStringContainsString("كل ما حُفظ معمّى فهو بالمفتاح القائم.", $said .= $this->said('hub:rekey', 0));
        foreach ([self::SECRET, self::LINE, base64_encode($old), base64_encode(Crypt::getKey()), 'contract.pdf'] as $never) $this->assertStringNotContainsString($never, $said);

        // ثم يُنزع السابق
        $this->keys(Crypt::getKey());
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertAllReadable($ids);
        $this->assertSame($before, DB::table('vault_secrets')->where('id', $ids['vault_secrets'])->value('updated_at'), 'قيل إن السجلَّ تغيّر');
        $row = DB::table('audits')->where('action', KeyRotation::AUDIT)->sole();
        $this->assertStringContainsString((string) $n, (string) $row->after);
        $this->assertStringNotContainsString(self::SECRET, json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, DB::table('record_versions')->count());
    }

    /** بلا مفتاحٍ سابقٍ مذكور: لا يُفتح شيء، ولا يُتلف ولا يُقال «اكتمل» */
    public function test_what_no_key_opens_stays_as_it_is_and_is_counted(): void
    {
        $ids = $this->world();
        $old = $this->newKey(older: false);
        $before = [DB::table('vault_secrets')->value('secret_cipher'), DB::table('settings')->where('key', 'mail.password')->value('value'), file_get_contents($this->at('hub/att/contract.pdf'))];
        $n = array_sum(array_map('count', KeyRotation::COLUMNS)) + 4;
        $this->assertStringContainsString("بقي كما هو: {$n}.", $this->said('hub:rekey --write', 1));
        $this->assertSame($before, [DB::table('vault_secrets')->value('secret_cipher'), DB::table('settings')->where('key', 'mail.password')->value('value'), file_get_contents($this->at('hub/att/contract.pdf'))]);

        // ومن ذكره بعد ذلك لم يفقد شيئاً
        $this->keys(Crypt::getKey(), [$old]);
        $this->said('hub:rekey --write', 0);
        $this->keys(Crypt::getKey());
        $this->assertAllReadable($ids);
    }

    /** لم يُذكر المفتاحُ السابق بعد: حفظُ السجل لا يمسّ سرَّه ولا يقول إنه بُدّل، فمن ذكره وجد السرَّ كما كان */
    public function test_saving_a_record_whose_secret_no_key_opens_leaves_the_secret(): void
    {
        $v = VaultSecret::create(['title' => 'خادم', 'secret_cipher' => self::SECRET]);
        DB::table('vault_secrets')->update(['rotated_at' => '2026-01-01 00:00:00']);
        $raw = DB::table('vault_secrets')->value('secret_cipher');
        $old = $this->newKey(older: false);

        VaultSecret::findOrFail($v->id)->update(['title' => 'خادم الإنتاج']);
        $this->assertStringContainsString('لا يفتحها مفتاحٌ على هذا الخادم: 1', $this->said('hub:encrypt-vault', 0));
        $now = DB::table('vault_secrets')->sole(['title', 'secret_cipher', 'rotated_at']);
        $this->assertSame(['خادم الإنتاج', $raw, '2026-01-01 00:00:00'], [$now->title, $now->secret_cipher, (string) $now->rotated_at]);

        $this->keys(Crypt::getKey(), [$old]);
        $this->assertSame(self::SECRET, VaultSecret::findOrFail($v->id)->secret_cipher);
    }

    /** سرٌّ كُتب وينتظر القرار: يُنقل مع غيره في الطلب ولقطتِه، ولا يُقال للمعتمِد إن الطلبَ تغيّر */
    public function test_a_secret_waiting_for_a_decision_moves_too_and_is_written_as_it_was_asked(): void
    {
        [$secret, $ap] = $this->asked(self::SECRET);
        [$other, $changed] = $this->asked('INVENTED-OTHER');
        DB::table('approvals')->where('id', $changed->id)->update(['payload_digest' => $strange = str_repeat('a', 64)]);
        $this->newKey();
        $this->assertStringContainsString('أسرار تنتظر الموافقة', $this->said('hub:rekey', 1));
        $this->said('hub:rekey --write', 0);
        $this->keys(Crypt::getKey());

        $kept = json_decode((string) DB::table('record_versions')->where('module', 'approvals')->where('record_id', $ap->id)->sole()->snapshot, true);
        $this->assertSame(self::SECRET, Crypt::decryptString(json_decode($kept['payload'], true)['secret']));
        $said = ApprovalService::decide($ap->fresh(), 'approve', $this->owner);
        $this->assertTrue($said->decided(), $said->message);
        $this->assertSame(self::SECRET, $secret->fresh()->secret_cipher);

        // وبصمةٌ لم تكن بصمةَ ما في الطلب لا تصير كذلك بتبديل المفتاح
        $this->assertSame($strange, $changed->fresh()->payload_digest);
        $this->assertFalse(ApprovalService::decide($changed->fresh(), 'approve', $this->owner)->decided());
        $this->assertSame('القديم', $other->fresh()->secret_cipher);
    }

    /** بُدّل المفتاحُ ولم يُذكر السابق: الطلبُ المنتظرُ مما يُعدّ ويُسمّى، فلا يُقال «احذف السابق» */
    public function test_a_waiting_secret_no_key_opens_is_counted_and_named(): void
    {
        [, $ap] = $this->asked(self::SECRET);
        $this->newKey(older: false);
        $said = $this->said('hub:rekey --write', 1);
        $this->assertStringContainsString('approvals ' . $ap->id, $said);
        $this->assertStringNotContainsString(self::SECRET, $said);
    }

    /** من لصق في السرّ نصّاً معمّى من قاعدة البيانات لا يفكّه له تبديلُ المفتاح: لا في الخزنة ولا في طلبٍ ينتظر */
    public function test_a_ciphertext_somebody_typed_as_a_secret_stays_what_was_typed(): void
    {
        $stolen = (string) DB::table('vault_secrets')->where('id', VaultSecret::create(['title' => 'سر غيره', 'secret_cipher' => self::SECRET])->id)->value('secret_cipher');
        $mine = VaultSecret::create(['title' => 'سري', 'secret_cipher' => $stolen]);
        [$waiting, $ap] = $this->asked($stolen);
        $this->newKey();
        $this->said('hub:rekey --write', 0);
        $this->keys(Crypt::getKey());
        $this->assertSame($stolen, $mine->fresh()->secret_cipher);
        $this->assertTrue(ApprovalService::decide($ap->fresh(), 'approve', $this->owner)->decided());
        $this->assertSame($stolen, $waiting->fresh()->secret_cipher);
    }

    /** كلامُ الناس لا يُنظر إلى ما فيه: من ألصق في سؤاله نصّاً معمّى يبقى سؤالُه كما كتبه */
    public function test_encrypted_text_somebody_pasted_into_a_question_is_not_unwrapped(): void
    {
        $ids = $this->world();
        $pasted = Crypt::encryptString('INVENTED-PASTED');
        DB::table('ask_turns')->where('id', $ids['ask_turns'])->update(['question' => Crypt::encryptString($pasted)]);
        $this->newKey();
        $this->said('hub:rekey --write', 0);
        $this->keys(Crypt::getKey());
        $this->assertSame($pasted, Crypt::decryptString(DB::table('ask_turns')->where('id', $ids['ask_turns'])->value('question')));
    }

    /** نصٌّ صريحٌ من قبل التعمية ليس من شأن المفتاح، وعمودٌ فارغٌ ليس عطلاً */
    public function test_a_value_that_was_never_encrypted_is_left_alone(): void
    {
        $w = Webhook::create(['name' => 'صادر', 'url' => 'https://example.com/x', 'events' => 'clients.created', 'active' => true]);
        DB::table('webhooks')->where('id', $w->id)->update(['secret' => 'كلمةٌ قديمةٌ صريحة']);
        PhoneNumber::create(['number' => '+96500000000']);
        $this->newKey();
        $this->said('hub:rekey --write', 0);
        $this->assertSame('كلمةٌ قديمةٌ صريحة', DB::table('webhooks')->where('id', $w->id)->value('secret'));
    }

    /** من غيّر السرَّ أثناء الجولة لا يُعاد إلى ما كان */
    public function test_a_secret_changed_during_the_run_is_not_put_back(): void
    {
        $v = VaultSecret::create(['title' => 'خادم', 'secret_cipher' => self::SECRET]);
        $this->newKey();
        $new = null;
        DB::listen(function ($q) use ($v, &$new) {
            if ($new !== null || ! str_contains($q->sql, 'vault_secrets') || ! str_starts_with($q->sql, 'select')) return;
            $new = Crypt::encryptString('INVENTED-NEW-ONE');
            DB::table('vault_secrets')->where('id', $v->id)->update(['secret_cipher' => $new]);
        });
        $this->said('hub:rekey --write', 0);
        $this->assertNotNull($new);
        $this->assertSame($new, DB::table('vault_secrets')->where('id', $v->id)->value('secret_cipher'));
    }

    /** المذكورُ أكثرُ من مفتاح: ما بُدّل مرّتين قبل أن تكتمل الأولى */
    public function test_more_than_one_older_key_may_be_listed(): void
    {
        $this->sealing();
        Storage::disk('local')->put('hub/att/first.pdf', self::pdf());
        $first = Crypt::getKey();
        $second = random_bytes(32);
        $this->keys($second, [$first]);
        Storage::disk('local')->put('hub/att/second.pdf', self::pdf());
        $this->keys(random_bytes(32), [$second, $first]);
        foreach (['first', 'second'] as $name) $this->assertSame(self::pdf(), Storage::disk('local')->get("hub/att/{$name}.pdf"));
        $this->said('hub:rekey --write', 0);
        $this->keys(Crypt::getKey());
        foreach (['first', 'second'] as $name) $this->assertSame(self::pdf(), Storage::disk('local')->get("hub/att/{$name}.pdf"));
    }

    public function test_the_environment_file_lists_them_with_commas(): void
    {
        $read = function (string $v): array {
            putenv("APP_PREVIOUS_KEYS={$v}");
            $_ENV['APP_PREVIOUS_KEYS'] = $_SERVER['APP_PREVIOUS_KEYS'] = $v;
            try {
                return (require base_path('config/app.php'))['previous_keys'];
            } finally {
                putenv('APP_PREVIOUS_KEYS');
                unset($_ENV['APP_PREVIOUS_KEYS'], $_SERVER['APP_PREVIOUS_KEYS']);
            }
        };
        $this->assertSame([], $read(''));
        $this->assertSame(['base64:a', 'base64:b'], $read(' base64:a , base64:b,'));
    }

    /** عمودٌ معمّى في نموذجٍ لم يُكتب في القائمة يبقى تحت المفتاح السابق، ويُنزع السابقُ فيضيع */
    public function test_every_encrypted_column_is_on_the_list(): void
    {
        $found = [];
        foreach ([...glob(app_path('Models/*.php')) ?: [], ...glob(app_path('Models/*/*.php')) ?: []] as $file) {
            $class = 'App\\' . strtr(substr($file, strlen(app_path()) + 1, -4), '/', '\\');
            if (! is_subclass_of($class, Model::class) || (new \ReflectionClass($class))->isAbstract()) continue;
            $m = new $class;
            foreach ($m->getCasts() as $column => $cast) if (str_starts_with((string) $cast, 'encrypted') || (string) $cast === EncryptedOrPlain::class) $found[$m->getTable()][] = $column;
        }
        // وما تختمه الحقائقُ بلا نموذج: كلُّ حقلٍ `private` في تعريفها
        foreach (Datasets::all() as $set) foreach ([$set, ...array_values($set->children)] as $one) foreach ($one->fields as $name => $field) if ($field->type === 'private') $found[$one->table()][] = $name;
        foreach ([...$found, ...KeyRotation::COLUMNS] as $table => $_) {
            [$casts, $listed] = [array_values(array_unique($found[$table] ?? [])), KeyRotation::COLUMNS[$table] ?? []];
            sort($casts);
            sort($listed);
            $this->assertSame($casts, $listed, "{$table}: ما في النموذج غيرُ ما في KeyRotation::COLUMNS");
        }
    }

    /** ومن عمّى قيمةً بيده لا بنموذج يُكتب هنا أين تُحفظ */
    public function test_every_place_that_encrypts_by_hand_is_known(): void
    {
        $known = [
            'Casts/EncryptedOrPlain.php' => 'أعمدةُ النماذج، في COLUMNS',
            'Support/Security/KeyRotation.php' => 'هو',
            'Support/Platform/Settings.php' => 'الإعداداتُ السرية، بـ`enc:`',
            'Support/Ops/BackupStream.php' => 'نسخةُ القاعدة: تُفتح بمفتاح يومها (الكتيّب ١٨)',
            'Support/Push/FcmServiceAccount.php' => 'في الخبيئة ساعةً، وما لا يُفتح يُطلب من جديد',
            'Support/Connect/Way/Consent.php' => 'في الخبيئة عشرَ دقائق حتى يعود الشخصُ من صفحة المزوّد، ومرّةً واحدة',
            'Http/Controllers/Web/ProfileController.php' => 'في جلسة صاحبه حتى يرى رموزَه',
            'Console/Commands/HubEncryptVault.php' => 'أعمدةُ الخزنة، في COLUMNS',
            'Support/Platform/Approvals/HeldSecrets.php' => 'سرٌّ ينتظر القرار، في حمولة طلبه ولقطاته',
            'Support/Fabric/Intake/Reads.php' => 'بيانُ البنك والقيد، في COLUMNS',
        ];
        $seen = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() !== 'php') continue;
            $code = implode('', array_map(fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t, token_get_all((string) file_get_contents((string) $f))));
            if (preg_match('/(?<!openssl_)\bencrypt(?:String)?\(/', $code)) $seen[] = substr((string) $f, strlen(app_path()) + 1);
        }
        sort($seen);
        $listed = array_keys($known);
        sort($listed);
        $this->assertSame($listed, $seen);
    }

    public function test_the_security_centre_and_the_night_finish_it_without_a_terminal(): void
    {
        $row = fn () => collect(SecurityPosture::checks())->firstWhere('key', 'older_key');
        $job = collect($this->app->make(Schedule::class)->events())->sole(fn ($e) => str_contains((string) $e->command, 'hub:rekey --write'));
        $this->assertSame('ok', $row()['tone']);
        // وبلا مفتاحٍ سابقٍ مذكور: يعدّ كلَّ ليلةٍ ما لا يفتحه القائم، ولا يكتب
        $this->assertTrue($job->filtersPass($this->app));

        $this->world();
        $old = $this->newKey();
        $this->assertSame('wn', $row()['tone']);
        $this->assertStringContainsString('هذه الليلة', $row()['fix']);
        $this->said('hub:rekey --write', 0);
        // عدُّ الأمس لا يكفي ليُقال «احذف»: يُشغَّل الأمرُ أوّلاً، وهو يقول
        $this->assertStringContainsString('شغّل hub:rekey', $row()['fix']);

        // بُدّل مرّةً ثانية: ما قيل عن الأولى لا يُقال عن الثانية
        $this->keys(random_bytes(32), [Crypt::getKey(), $old]);
        $this->assertStringContainsString('هذه الليلة', $row()['fix']);
        DB::table('webhooks')->update(['secret' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('ضاع مفتاحُه')]);
        $this->said('hub:rekey --write', 1);
        $this->assertSame('1', (string) $row()['n']);
        $this->assertStringContainsString('لا تحذف السابق', $row()['fix']);
    }

    /** بُدّل المفتاحُ في ملفّ البيئة ولم يُكتب السابق: يُقال ساعتَها، لا بعد الليل، ولا يُقال «سليم» */
    public function test_a_key_replaced_without_listing_the_old_one_is_told_at_once(): void
    {
        $row = fn () => collect(SecurityPosture::checks())->firstWhere('key', 'older_key');
        $ids = $this->world();
        $this->said('hub:rekey --write', 0);
        $this->assertSame('ok', $row()['tone']);
        $old = $this->newKey(older: false);
        $this->assertSame('bad', $row()['tone']);
        $this->assertStringContainsString('APP_PREVIOUS_KEYS', $row()['fix']);

        // والأمرُ يقول أين ما لا يُفتح، بلا قيمتِه
        $said = $this->said('hub:rekey --write', 1);
        $this->assertStringContainsString('vault_secrets ' . $ids['vault_secrets'], $said);
        $this->assertStringNotContainsString(self::SECRET, $said);
        $this->assertSame('bad', $row()['tone']);
        $this->keys(Crypt::getKey(), [$old]);
        $this->said('hub:rekey --write', 0);
        $this->keys(Crypt::getKey());
        $this->assertSame('ok', $row()['tone']);
    }

    public function test_a_file_sealed_under_the_old_key_opens_only_while_it_is_listed(): void
    {
        $this->sealing();
        $a = $this->kept(Client::create(['name' => 'عميل']), self::pdf());
        $this->newKey();
        $this->assertTrue((new SealedFile($this->at($a->path)))->underOlderKey());
        $this->actingAs($this->owner)->get(route('att.dl', $a->id))->assertOk();
        $this->keys(Crypt::getKey());
        $this->get(route('att.dl', $a->id))->assertStatus(423);
    }

    /** موظفةٌ عدّلت سرّاً تحت قاعدة موافقة @return array{0: VaultSecret, 1: Approval} */
    private function asked(string $typed): array
    {
        $this->hubSetting('approval.rules', 'vault:e');
        $secret = VaultSecret::create(['title' => 'خادم', 'type' => 'كلمة مرور', 'secret_cipher' => 'القديم']);
        $this->actingAs($this->employee)->put("/m/vault/{$secret->id}", ['title' => 'خادم', 'type' => 'كلمة مرور', 'secret' => $typed])->assertRedirect();

        return [$secret, Approval::where('record_id', $secret->id)->sole()];
    }

    private function said(string $command, int $code): string
    {
        $this->assertSame($code, Artisan::call($command), $said = Artisan::output());

        return $said;
    }
}
