<?php

namespace Tests\Feature;

use App\Casts\EncryptedOrPlain;
use App\Models\VaultSecret;
use App\Models\Webhook;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * من حصل على نسخةٍ من القاعدة يرى الأسرارَ معمّاة. وكان يكفيه حسابٌ يكتب سرّاً واحداً ليقرأ غيرَه: يلصق المعمّى فيُحفظ
 * كما هو، ثم يكشف سرَّه فيُفكّ له.
 */
class PastedCiphertextTest extends TestCase
{
    public function test_a_stolen_ciphertext_typed_as_a_secret_is_not_opened(): void
    {
        $this->seedCore();
        $theirs = VaultSecret::create(['title' => 'سرُّ غيره', 'type' => 'كلمة مرور', 'secret_cipher' => 'THEIR-SECRET-5521']);
        $stolen = (string) DB::table('vault_secrets')->where('id', $theirs->id)->value('secret_cipher');
        $this->actingAs($this->employee);

        $this->post('/m/vault', ['title' => 'سرّي', 'type' => 'كلمة مرور', 'secret' => $stolen])->assertRedirect();
        $mine = VaultSecret::where('title', 'سرّي')->sole();
        $this->assertSame($stolen, $mine->secret_cipher);

        $mine->update(['secret_cipher' => 'كلمةٌ أخرى']);
        $this->put("/m/vault/{$mine->id}", ['title' => 'سرّي', 'type' => 'كلمة مرور', 'secret' => $stolen])->assertRedirect();
        $this->assertSame($stolen, $mine->fresh()->secret_cipher);
        $this->assertSame('THEIR-SECRET-5521', $theirs->fresh()->secret_cipher);
    }

    public function test_every_column_kept_this_way_returns_what_was_typed(): void
    {
        $stolen = Crypt::encryptString('THEIR-SECRET-5521');
        $columns = [];
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\' . basename($file, '.php');
            if (! is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class) || (new \ReflectionClass($class))->isAbstract()) continue;
            foreach ((new $class)->getCasts() as $column => $cast) {
                if ($cast !== EncryptedOrPlain::class) continue;
                $columns[] = class_basename($class) . '.' . $column;
                foreach ([$stolen, 'نصٌّ عاديّ', "\0يبدأ بصفر", '0'] as $typed) {
                    $m = new $class;
                    $m->{$column} = $typed;
                    $this->assertNotSame($typed, $m->getAttributes()[$column], end($columns));
                    $this->assertSame($typed, $m->{$column}, end($columns));
                }
            }
        }
        $this->assertGreaterThanOrEqual(8, count($columns), implode('، ', $columns));
    }

    /** الحفظُ الذي لا يمسّ السرَّ لا يغيّر حرفاً منه، ولو غاب مفتاحُه */
    public function test_a_save_that_leaves_the_secret_alone_leaves_it_as_it_was_kept(): void
    {
        $this->seedCore();
        $secret = VaultSecret::create(['title' => 'لوحة', 'type' => 'كلمة مرور', 'secret_cipher' => 'KEEP-ME-1']);
        $kept = fn () => (string) DB::table('vault_secrets')->where('id', $secret->id)->value('secret_cipher');
        $was = $kept();

        $secret->fresh()->fill(['title' => 'لوحةٌ أخرى', 'secret_cipher' => $was])->save();
        $this->assertSame($was, $kept());

        $key = config('app.key');
        $this->useKey('base64:' . base64_encode(random_bytes(32)));
        $secret->fresh()->update(['title' => 'والمفتاحُ غائب']);
        $this->assertSame($was, $kept());
        $this->useKey($key);
        $this->assertSame('KEEP-ME-1', $secret->fresh()->secret_cipher);
    }

    /** وسجلٌّ من قبل التشفير يُشفَّر عند أوّل حفظ */
    public function test_an_old_plain_value_is_encrypted_the_first_time_it_is_saved(): void
    {
        $hook = Webhook::create(['name' => 'خطّاف', 'url' => 'https://example.com/h', 'secret' => 'x', 'events' => '*', 'active' => true]);
        DB::table('webhooks')->where('id', $hook->id)->update(['secret' => 'old-plain-' . ($tail = Str::random(6))]);

        $hook = $hook->fresh();
        $this->assertSame('old-plain-' . $tail, $hook->secret);
        $hook->forceFill(['secret' => $hook->secret])->save();

        $this->assertStringNotContainsString($tail, (string) DB::table('webhooks')->where('id', $hook->id)->value('secret'));
        $this->assertSame('old-plain-' . $tail, $hook->fresh()->secret);
    }

    private function useKey(string $key): void
    {
        config(['app.key' => $key, 'app.previous_keys' => []]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
    }
}
