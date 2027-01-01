<?php

namespace Tests\Feature\Platform;

use App\Models\AuditEntry;
use App\Support\Platform\Approvals\LooserApproval;
use App\Support\Platform\Settings;
use App\Support\Security\IdentityNeeded;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\AsksWhoIsThere;
use Tests\TestCase;

/**
 * **إضعافُ الاعتماد يسأل من هو، وتشديدُه لا يسأل، والاثنان في التدقيق.** قاعدةٌ واحدة (`LooserApproval`) لكلِّ إعدادٍ
 * يحرس الاعتماد، على كلِّ بابٍ يكتب الإعدادات.
 */
class LooserApprovalTest extends TestCase
{
    use AsksWhoIsThere;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->forgetIdentity();
        $this->actingAs($this->owner)->from(route('settings.edit'));
    }

    private function now(string $key): string
    {
        return (string) DB::table('settings')->where('key', $key)->value('value');
    }

    /** إطفاءُ مفتاحٍ من الشاشة: علامتُه وحدَها بلا قيمته @return array<string, string> */
    private static function off(string $key): array
    {
        return [str_replace('.', '_', $key) . '__sent' => '1'];
    }

    public static function guards(): array
    {
        return ['تأكيدُ الهوية' => ['approval.stepup'], 'من فتح الحساب' => ['approval.makers_apart'], 'الترتيب' => ['approval.chain_ordered'], 'ما تغيّر بعد القرار' => ['approval.reopen_on_change']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('guards')]
    public function test_switching_a_guard_off_from_the_screen_asks_who_it_is(string $key): void
    {
        $this->hubSetting($key, '1');
        $in = self::off($key) + ['app_company' => 'شركةٌ كتبتها للتوّ'];

        $to = (string) $this->post(route('settings.update'), $in)->assertRedirectContains('/stepup')->headers->get('Location');
        $this->assertSame(['"1"', ''], [$this->now($key), $this->now('app.company')], 'لا يُحفظ شيءٌ قبل أن يُعرف من هو، ولا نصفُه');
        $this->assertSame(0, DB::table('setting_changes')->count());

        // يعود إلى الشاشة وقد بقي ما كتبه، والمربّعُ الذي أطفأه مطفأ
        $html = $this->get($this->confirmAt($to))->assertOk()->assertSee('شركةٌ كتبتها للتوّ')->getContent();
        $this->assertDoesNotMatchRegularExpression('/type="checkbox" name="' . str_replace('.', '_', $key) . '"[^>]*checked/u', (string) $html);

        $this->post(route('settings.update'), $in)->assertRedirect()->assertSessionHas('ok');
        $this->assertSame('"0"', $this->now($key));
        $this->recorded($key, '1', '0', 'screen');
    }

    /** في التدقيق وفي تاريخ الإعداد: من ومتى ومن ماذا إلى ماذا */
    private function recorded(string $key, string $was, string $now, string $door): void
    {
        $row = DB::table('setting_changes')->where('key', $key)->orderByDesc('id')->first();
        $this->assertSame([$was === '' ? null : json_encode($was), json_encode($now), $door, $this->owner->id], [$row->before, $row->after, $row->source, $row->user_id]);
        $a = AuditEntry::findOrFail($row->audit_id);
        $this->assertSame([$was, $now, $this->owner->id], [(string) $a->before[$key], (string) $a->after[$key], $a->user_id]);
    }

    public function test_making_it_stricter_does_not_ask_and_is_recorded(): void
    {
        foreach (array_column(self::guards(), 0) as $key) {
            $in = str_replace('.', '_', $key);
            $this->post(route('settings.update'), [$in . '__sent' => '1', $in => '1'])->assertRedirect(route('settings.edit'))->assertSessionHas('ok');
            $this->assertSame('"1"', $this->now($key));
            $this->recorded($key, '', '1', 'screen');
        }
        $this->post(route('settings.update'), ['approval_rules' => 'vault:ed', 'quotes_approve_amount' => '1000', 'security_stepup_minutes' => '5'])->assertRedirect(route('settings.edit'))->assertSessionHas('ok');
        // وحفظُ الشاشة كلِّها كما هي لا يسأل
        $this->post(route('settings.update'), ['approval_stepup__sent' => '1', 'approval_stepup' => '1', 'approval_rules' => 'vault:ed', 'app_company' => 'اسم'])->assertRedirect(route('settings.edit'));
        $this->assertSame('اسم', json_decode($this->now('app.company')));
    }

    public function test_a_plan_that_was_previewed_asks_when_it_is_applied(): void
    {
        $this->hubSetting('approval.stepup', '1');
        $this->post(route('settings.preview'), self::off('approval.stepup'))->assertRedirect(route('settings.edit'));
        $this->post(route('settings.update'), ['_preview' => '1'])->assertRedirectContains('/stepup');
        $this->assertSame('"1"', $this->now('approval.stepup'));

        $this->identityConfirmed()->post(route('settings.update'), ['_preview' => '1'])->assertRedirect(route('settings.edit'))->assertSessionHas('ok');
        $this->assertSame('"0"', $this->now('approval.stepup'), 'بقيت الخطّةُ حتى أكّد هويّتَه');
    }

    public function test_going_back_to_the_default_asks_for_one_key_and_for_its_group(): void
    {
        $group = collect(Settings::catalog())->search(fn ($items) => isset($items['approval.stepup']));
        foreach ([['key' => 'approval.stepup'], ['group' => $group]] as $in) {
            $this->hubSetting('approval.stepup', '1');
            $this->forgetIdentity();
            $this->post(route('settings.restore'), $in)->assertRedirectContains('/stepup');
            $this->assertSame('"1"', $this->now('approval.stepup'));
            $this->identityConfirmed()->post(route('settings.restore'), $in)->assertRedirect(route('settings.edit'))->assertSessionHas('ok');
            $this->assertSame('"0"', $this->now('approval.stepup'));
            $this->recorded('approval.stepup', '1', '0', 'restore');
        }
        // والعودةُ إلى افتراضيٍّ أشدّ، أو لا أثرَ له في الاعتماد، لا تسأل
        $this->forgetIdentity();
        $this->hubSetting('approval.expire_days', '9');
        $this->post(route('settings.restore'), ['key' => 'approval.expire_days'])->assertRedirect(route('settings.edit'))->assertSessionHas('ok');
    }

    public function test_a_settings_file_asks_before_it_is_applied(): void
    {
        $file = fn (string $v) => UploadedFile::fake()->createWithContent('s.json', (string) json_encode(['settings' => ['approval.chain_ordered' => $v]]));
        $this->post(route('settings.import'), ['file' => $file('1')])->assertRedirect(route('settings.edit'));
        $this->post(route('settings.import.apply'))->assertRedirect(route('settings.edit'));
        $this->assertSame('"1"', $this->now('approval.chain_ordered'), 'التشديدُ لا يُسأل عنه');

        $this->post(route('settings.import'), ['file' => $file('0')])->assertRedirect(route('settings.edit'));
        $this->post(route('settings.import.apply'))->assertRedirectContains('/stepup');
        $this->assertSame('"1"', $this->now('approval.chain_ordered'));
        $this->identityConfirmed()->post(route('settings.import.apply'))->assertRedirect(route('settings.edit'))->assertSessionHas('ok');
        $this->assertSame('"0"', $this->now('approval.chain_ordered'));
        $this->recorded('approval.chain_ordered', '1', '0', 'import');
    }

    public function test_whoever_may_not_change_settings_is_told_so_and_not_asked(): void
    {
        $this->hubSetting('approval.stepup', '1');
        $this->actingAs($this->employee);
        $this->post(route('settings.update'), self::off('approval.stepup'))->assertForbidden();
        $this->post(route('settings.restore'), ['key' => 'approval.stepup'])->assertForbidden();
        $this->post(route('settings.import.apply'))->assertForbidden();
    }

    /** البابُ الذي لم يُكتب بعد: الكاتبُ الواحد يسأل ولو نسيه المتحكّم */
    public function test_the_one_writer_asks_even_when_its_door_forgot(): void
    {
        $this->hubSetting('approval.stepup', '1');
        $r = Request::create('/');
        $r->setLaravelSession(app('session.store'));
        $this->app->instance('request', $r);
        foreach ([fn () => Settings::put('approval.stepup', '0', 'ops'), fn () => Settings::forget('approval.stepup', 'ops')] as $door) {
            try {
                $door();
                $this->fail('كُتب بلا سؤال');
            } catch (IdentityNeeded) {
                $this->assertSame('"1"', $this->now('approval.stepup'));
            }
        }
    }

    /** سطرُ الأوامر بلا جلسةٍ تجيب: يكتب ويُسجَّل بمصدره */
    public function test_the_command_line_has_nobody_to_ask_and_is_recorded(): void
    {
        $this->hubSetting('approval.stepup', '1');
        app('auth')->forgetGuards();
        $this->artisan('hub:set', ['key' => 'approval.stepup', 'value' => '0'])->assertSuccessful();
        $row = DB::table('setting_changes')->where('key', 'approval.stepup')->orderByDesc('id')->first();
        $this->assertSame(['"0"', 'cli', null], [$this->now('approval.stepup'), $row->source, $row->user_id]);
        $this->assertNotNull($row->audit_id);
    }

    public function test_what_weakens_and_what_does_not(): void
    {
        $steps = fn (array ...$s) => json_encode(array_map(fn ($x) => ['kind' => $x[0], 'min_value' => $x[1], 'approver_id' => $x[2] ?? '', 'label' => $x[3] ?? ''], $s), JSON_UNESCAPED_UNICODE);
        $two = $steps(['مالية', 1000, 'u1'], ['قانونية', 500]);
        $cases = [
            ['approval.rules', 'vault:ed fin:d', ['vault:ed', 'vault:e fin:d', '', 'fin:d'], ['vault:ed fin:d hr:e', 'fin:ed، vault']],
            ['security.stepup_minutes', '10', ['11', '600'], ['5', '10', '0']],
            ['security.stepup_minutes', '5', ['', '6'], ['5']],
            ['quotes.approve_amount', '1000', ['1001', '0', ''], ['999', '1000']],
            ['quotes.approve_amount', '0', [], ['1000', '']],
            ['quotes.approve_discount', '10', ['15', '0'], ['5']],
            ['quotes.margin_floor', '20', ['19', '0', ''], ['20', '30']],
            ['quotes.margin_floor', '0', [], ['10']],
            ['contracts.approval_steps', $two, ['', $steps(['مالية', 1000, 'u1']), $steps(['مالية', 2000, 'u1'], ['قانونية', 500]), $steps(['مالية', 1000, 'u2'], ['قانونية', 500]), '[]'],
                [$steps(['قانونية', 500], ['مالية', 1000, 'u1', 'اسمٌ آخر']), $steps(['مالية', 1, 'u1'], ['قانونية', 0], ['مالية', 9, 'u3'])]],
            // مرحلتان لمعتمِدٍ واحد لا تكفي عنهما واحدة
            ['contracts.approval_steps', $steps(['مالية', 10, 'u1'], ['مالية', 20, 'u1']), [$steps(['مالية', 5, 'u1'])], []],
            ['approval.stepup', '1', ['0', '', 'x'], ['1']],
            ['approval.stepup', '0', [], ['0', '1', '']],
            ['approval.expire_days', '5', [], ['0', '50']],
            ['app.company', 'أ', [], ['ب']],
        ];
        foreach ($cases as [$key, $was, $weaker, $not]) {
            $this->hubSetting($key, $was);
            foreach ($weaker as $v) $this->assertTrue(LooserApproval::by($key, $v), "{$key}: {$was} ← {$v} يُضعف");
            foreach ($not as $v) $this->assertFalse(LooserApproval::by($key, $v), "{$key}: {$was} ← {$v} لا يُضعف");
        }
    }

    /** حمايةُ الحسابات والشبكة: ما يُطفئ حراسةً أو يفتح باباً يسأل، وعكسُه لا يسأل */
    public function test_what_weakens_the_protection_of_accounts(): void
    {
        $on = fn (string $key) => [$key, '1', ['0', '', 'x'], ['1']];
        $off = fn (string $key) => [$key, '0', [], ['1', '0', '']];
        $guards = ['security.recovery_two', 'auth.2fa_required_priv', 'security.api_require_2fa', 'security.stepup_secrets', 'security.inbound_require_timestamp', 'security.autoblock_enabled'];
        $cases = [
            ...array_map($on, $guards), ...array_map($off, $guards),
            ['security.stepup_ops', '1', ['0'], ['1']], ['security.stepup_credentials', '1', ['0'], ['1']],
            ['auth.oidc_on', '0', ['1'], ['0', '']], ['auth.oidc_on', '1', [], ['0', '1', '']],
            ['monitor.allow_private', '0', ['1', 'yes'], ['0', '']], ['monitor.allow_private', '1', [], ['0', '', '1']],
            ['security.csp_script', 'enforce', ['report', 'off', 'x'], ['enforce', '']], ['security.csp_script', 'off', [], ['report', 'enforce', '']],
            ...array_map($on, $more = ['auth.pw_hibp', 'files.sealed', 'backup.encrypt', 'security.lockdown', 'security.freeze_exports', 'security.freeze_tokens']),
            ...array_map(fn ($k) => [$k, '0', [], ['1', '0']], $more),
            // «مفعَّل» افتراضاً: إفراغُه لا يطفئه
            ...array_map(fn ($k) => [$k, '1', ['0', 'x'], ['1', '']], ['sec.hours_on', 'sec.strict_files', 'ask.guard']), ['auth.pw_reset_on', '0', ['1', ''], ['0']], ['auth.pw_reset_on', '1', [], ['0', '1']],
            // رقمٌ يضعف كلّما علا، والصفرُ بلا حدٍّ حيث كُتب كذلك
            ['auth.max_fail', '5', ['6', '999999'], ['3', '5', '']], ['security.autoblock_threshold', '10', ['11', '999999'], ['5', '0', '10', '']],
            ['sec.strict_minutes', '10', ['11'], ['5', '']], ['portal.activation_ttl_min', '60', ['61'], ['30', '']], ['endpoint.enroll_ttl_min', '15', ['60'], ['5', '']],
            ['mobile.access_ttl_min', '5', ['6', ''], ['1']], ['mobile.refresh_ttl_days', '30', ['31'], ['7', '']], ['mobile.mfa_challenge_min', '5', ['6'], ['1', '']],
            ['security.alert_cooldown_min', '60', ['61'], ['1', '']],
            ['security.export_stepup_rows', '1000', ['0', '', '1001'], ['999', '1000']], ['security.export_stepup_rows', '0', [], ['1000', '0', '']],
            ['api.token_max_days', '90', ['0', '', '91'], ['30']], ['api.token_max_days', '0', [], ['365', '']],
            ['auth.session_min', '60', ['61', '0', ''], ['30', '60']], ['auth.session_min', '0', ['999999'], ['5', '0', '']],
            // ورقمٌ يضعف كلّما نزل
            ['auth.pw_min', '12', ['11', ''], ['12', '14']], ['auth.pw_history', '5', ['0', '4'], ['6', '']], ['auth.lock_min', '15', ['1', '0'], ['30', '']],
            ['esign.pass_min', '8', ['4', ''], ['9']], ['security.autoblock_window_min', '60', ['1'], ['90', '']], ['security.sessions_keep_days', '180', ['30'], ['400', '']],
            ['security.ip_keep_days', '365', ['30'], ['400', '']], ['retention.visits_days', '90', ['30'], ['100', '']], ['retention.record_reads_days', '365', [], ['30']],   // ولا وحدةَ تُسجَّل قراءتُها
           
            // نافذةُ الليل، وسلّمُ الحظر، وما يخرج منه
            ['sec.strict_from', '17:00', ['18:00'], ['16:00', '']], ['sec.hours_start', '08:00', ['06:00'], ['09:00', '']],
            ['security.autoblock_steps', '15,60,1440', ['1,60,1440', '15', '1'], ['15,60,1440', '30,60,1440', '1440', '']],
            ['security.trusted_ips', '10.0.0.1', ['10.0.0.1, 10.0.0.2', '0.0.0.0/0'], ['10.0.0.1', '']],
            // ما تمرّ به الملفاتُ وروابطُ البريد
            ['files.scanner', 'tcp://a:1', ['', 'tcp://b:1'], ['tcp://a:1']], ['files.scanner', '', [], ['tcp://a:1']],
            ['mail.host', 'a.example', ['', 'b.example'], ['a.example']],
            // ما لا يحرس أحداً يبقى كما كان
            ['auth.oidc_name', 'أ', [], ['ب', '']], ['auth.passkeys_on', '1', [], ['0']],
        ];
        foreach ($cases as [$key, $was, $weaker, $not]) {
            $this->hubSetting($key, $was);
            foreach ($weaker as $v) $this->assertTrue(LooserApproval::by($key, $v), "{$key}: {$was} ← {$v} يُضعف");
            foreach ($not as $v) $this->assertFalse(LooserApproval::by($key, $v), "{$key}: {$was} ← {$v} لا يُضعف");
        }
        // ومن يُسجَّل من يقرؤها: إيقافُها وتقصيرُ حفظها
        $on = ['since' => '2026-01-01 00:00:00', 'until' => null];
        \App\Models\Setting::updateOrCreate(['key' => 'audit.read_modules'], ['value' => ['hr' => $on]]);
        \Illuminate\Support\Facades\Cache::forget('settings:all');
        $this->assertTrue(LooserApproval::by('audit.read_modules', ['hr' => ['until' => '2026-02-01 00:00:00'] + $on]));
        $this->assertFalse(LooserApproval::by('audit.read_modules', ['hr' => $on, 'banks' => $on]));
        $this->assertTrue(LooserApproval::by('retention.record_reads_days', '30'));
        // حراسةٌ تعمل ولم تُكتب قطّ
        DB::table('settings')->where('key', 'security.stepup_ops')->delete();
        \Illuminate\Support\Facades\Cache::forget('settings:all');
        $this->assertTrue(LooserApproval::by('security.stepup_ops', '0'));
        // ومن يشهد للداخل من الخارج: تبديلُه وهو يعمل، لا إعدادُه أوّلَ مرّة
        $this->hubSetting('auth.oidc_on', '0');
        $this->hubSetting('auth.oidc_issuer', 'https://a.example');
        $this->assertFalse(LooserApproval::by('auth.oidc_issuer', 'https://b.example'));
        $this->hubSetting('auth.oidc_on', '1');
        $this->assertTrue(LooserApproval::by('auth.oidc_issuer', 'https://b.example'));
        $this->assertFalse(LooserApproval::by('auth.oidc_client_id', 'first'));
    }

    public function test_the_screen_asks_before_a_protection_is_loosened_and_not_before_it_is_tightened(): void
    {
        $sent = fn (string $key, bool $on) => ($in = str_replace('.', '_', $key)) ? [$in . '__sent' => '1'] + ($on ? [$in => '1'] : []) : [];
        $this->owner->forceFill(['totp_enabled' => true])->saveQuietly();
        foreach (['security.recovery_two' => true, 'auth.2fa_required_priv' => true, 'auth.oidc_on' => false, 'monitor.allow_private' => false] as $key => $guard) {
            $this->hubSetting($key, $guard ? '1' : '0');
            $this->forgetIdentity();
            $this->post(route('settings.update'), $sent($key, ! $guard))->assertRedirectContains('/stepup');
            $this->assertSame($guard ? '"1"' : '"0"', $this->now($key), $key);
            $this->identityConfirmed()->post(route('settings.update'), $sent($key, ! $guard))->assertSessionHas('ok');
            $this->assertSame($guard ? '"0"' : '"1"', $this->now($key), $key);

            $this->forgetIdentity();
            $this->post(route('settings.update'), $sent($key, $guard))->assertRedirect(route('settings.edit'))->assertSessionHas('ok');
            $this->assertSame($guard ? '"1"' : '"0"', $this->now($key), $key);
        }
    }
}
