<?php

namespace Tests\Feature\Mobile;

use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\ErrorEvent;
use App\Models\HubNotification;
use App\Models\User;
use App\Support\Ops\AppFault;
use App\Support\Ops\ErrorSnippet;
use App\Support\Ops\ErrorStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** عطلُ تطبيق الجوال يصل مركزَ الأخطاء بنوعه وموضعه، ولا يصل معه رمزٌ ولا نصُّ سجلّ. وله سقف */
class AppFaultReportsTest extends TestCase
{
    use InteractsWithMobileAuth, RefreshDatabase;

    private const HOME = '#0      _HomeState.build.<anonymous closure> (package:lynomia_hub_app/features/home/home_screen.dart:120:14)';

    private function report(array $body, ?string $token = null)
    {
        return $this->postJson('/api/mobile/v1/client-errors', $body + ['kind' => '_TypeError', 'release' => '1.5.0', 'platform' => 'android', 'os' => '14'],
            $token === null ? [] : $this->bearer($token));
    }

    public function test_a_fault_reaches_the_error_centre_with_its_place_screen_and_version(): void
    {
        $this->seedCore();
        $token = $this->mobileLogin($this->employee, 'inst-fault-1')['access_token'];

        $this->report(['message' => "type 'Null' is not a subtype of type 'String' in type cast", 'screen' => '/m/clients/3f2504e0-4f89-41d3-9a0c-0305e82c3301?tab=files',
            'trace' => ['#0      Object.noSuchMethod (dart:core-patch/object_patch.dart:38:5)', self::HOME]], $token)
            ->assertOk()->assertJsonPath('data.kept', true)->assertJsonPath('data.stop', false);

        $e = ErrorEvent::query()->where('kind', 'app')->sole();
        $this->assertSame("_TypeError: type 'Null' is not a subtype of type 'String' in type cast", $e->message);
        $this->assertSame(['package:lynomia_hub_app/features/home/home_screen.dart', 120], [$e->file, (int) $e->line], 'الموضعُ أوّلُ سطرٍ من شيفرة التطبيق');
        $this->assertSame('/m/clients/{id}', $e->route, 'الشاشةُ بلا معرّف السجلّ ولا ما بعد «؟»');
        $this->assertSame('1.5.0', $e->release, 'نسخةُ التطبيق لا نسخةُ الخادم');
        $this->assertNull($e->url, 'رابطُ البلاغ ليس رابطَ العطل');
        $this->assertSame($this->employee->id, $e->user_id);

        $o = DB::table('error_occurrences')->where('error_event_id', $e->id)->sole();
        $this->assertSame('android 14', json_decode((string) $o->safe_context, true)['device']);

        $this->actingAs($this->owner)->get(route('errors.index', ['k' => 'app']))->assertOk()
            ->assertSee('عطل تطبيق الجوال')->assertSee('home_screen.dart:120');
        $this->get(route('errors.show', $e->id))->assertOk()->assertSee('عطل تطبيق الجوال')->assertSeeInOrder(['نسخة التطبيق', 'android 14', '1.5.0'])->assertDontSee('معرّف الطلب</th>', false)
            ->assertSee('الموضع في شيفرة التطبيق، ولا نسخة منها على الخادم.')->assertSee('التطبيق لا يسجّل ما فُتح فيه قبل العطل.');
        $this->assertSame(1, ErrorStats::cards()['kinds']['app']);
    }

    /** ما يحمله نصُّ الخطأ من جوابٍ أو اسمٍ أو رمزٍ لا يُكتب في أيّ عمود */
    #[DataProvider('messagesThatCarryARecord')]
    public function test_no_token_and_no_record_text_is_kept(string $kind, string $message, string $kept): void
    {
        $this->seedCore();
        $token = $this->mobileLogin($this->employee, 'inst-fault-2')['access_token'];
        $this->report(['kind' => $kind, 'message' => $message, 'screen' => '/search?q=شركة النخبة',
            'trace' => ['شركة النخبة رقم 99887766', 'Receiver: "شركة النخبة"', self::HOME, 'Authorization: Bearer abcdefghijklmnop']], $token)->assertOk();

        $e = ErrorEvent::query()->where('kind', 'app')->sole();
        $this->assertSame($kept, $e->message);
        $all = json_encode([$e->getAttributes(), DB::table('error_occurrences')->where('error_event_id', $e->id)->get()], JSON_UNESCAPED_UNICODE);
        foreach (['النخبة', '99887766', 'abcdefghijklmnop', '12500', 'secret', 'Acme'] as $said) $this->assertStringNotContainsString($said, $all);
        $this->assertSame(self::HOME, $e->trace, 'سطورُ الأثر وحدَها، وما ليس أثراً يسقط');
    }

    public static function messagesThatCarryARecord(): array
    {
        $hidden = AppFault::WITHHELD;

        return [
            'جوابٌ لم يُفهم' => ['FormatException', "FormatException: Unexpected character (at character 1)\n{\"name\":\"شركة النخبة\",\"total\":12500}", 'FormatException: Unexpected character'],
            'مستقبِلُ النداء' => ['NoSuchMethodError', "NoSuchMethodError: Class 'String' has no instance getter 'total'.\nReceiver: \"شركة النخبة\"", "NoSuchMethodError: Class 'String' has no instance getter 'total'"],
            'نصٌّ حرّ بالعربية' => ['_Exception', 'Exception: تعذّر حفظ شركة النخبة', "_Exception: {$hidden}"],
            'واسمٌ بالإنجليزية' => ['ArgumentError', 'Invalid argument(s): Acme Trading 12500', "ArgumentError: {$hidden}"],
            'قيمةٌ خارج المدى' => ['RangeError', 'RangeError (index): Invalid value: Not in inclusive range 0..3: 12500', 'RangeError (index): Invalid value'],
            'عنوانٌ برمزه' => ['ClientException', 'ClientException with SocketException: Failed host lookup, uri=https://hub.example/api?token=secret', 'ClientException'],
            'رسالةُ منصّة' => ['PlatformException', 'PlatformException(sign_in_failed, شركة النخبة, null, null)', 'PlatformException(sign_in_failed'],
            'صنفٌ ليس اسمَ شيفرة' => ['شركة النخبة', 'Bad state: No element', 'Error: Bad state: No element'],
            'وبلا رسالة' => ['StateError', '', "StateError: {$hidden}"],
        ];
    }

    /** شاشةٌ تُرسم كلَّ لحظةٍ لا تملأ المركز: صفٌّ واحدٌ بعدّاده، ثم سقفُ اليوم */
    public function test_the_same_fault_is_one_row_and_a_day_has_a_ceiling(): void
    {
        $this->seedCore();
        $this->hubSetting('ops.jslog_daily_cap', '3');
        $token = $this->mobileLogin($this->employee, 'inst-fault-3')['access_token'];
        $body = ['message' => 'A RenderFlex overflowed by 42 pixels on the right.', 'kind' => 'FlutterError', 'trace' => [self::HOME]];

        $this->report($body, $token)->assertJsonPath('data.stop', false);
        $this->report(['message' => 'A RenderFlex overflowed by 42 pixels on the right.'] + $body, $token)->assertJsonPath('data.stop', false);
        $this->report($body, $token)->assertJsonPath('data', ['kept' => true, 'stop' => true]);
        $this->report($body, $token)->assertOk()->assertJsonPath('data', ['kept' => false, 'stop' => true]);

        $this->assertSame(3, (int) ErrorEvent::query()->where('kind', 'app')->sole()->count);
        $this->assertSame(0, HubNotification::query()->where('kind', 'error')->count(), 'ما يبلّغ عنه جهازٌ لا يُدفع إشعاراً');

        // والسقفُ لصاحبه: غيرُه يبلّغ
        $other = $this->mobileLogin($this->owner, 'inst-fault-4')['access_token'];
        $this->report($body, $other)->assertJsonPath('data.kept', true);
    }

    public function test_it_needs_a_session_and_a_client_account_may_send(): void
    {
        $this->seedCore();
        $this->report([])->assertUnauthorized();
        $this->assertSame(0, ErrorEvent::query()->where('kind', 'app')->count());
        $token = $this->mobileLogin($this->employee, 'inst-fault-5')['access_token'];
        $this->report(['kind' => str_repeat('x', 201)], $token)->assertStatus(422);
        $this->report(['trace' => [['nested' => 'array']]], $token)->assertStatus(422);

        $client = User::create(['name' => 'مندوبة العميل', 'email' => 'client@ext.local', 'password' => 'Secret!2026x', 'status' => 'نشط',
            'password_changed_at' => now(), 'account_type' => 'client', 'role_id' => $this->employee->role_id]);
        ClientMembership::create(['client_id' => Client::create(['name' => 'عميل ألف'])->id, 'user_id' => $client->id, 'role' => 'lead', 'status' => 'active', 'activated_at' => now()]);
        $this->report(['message' => 'Stack Overflow'], $this->mobileLogin($client, 'inst-fault-c')['access_token'])->assertOk()->assertJsonPath('data', ['kept' => true, 'stop' => false]);
    }

    /** ملفٌّ يكتبه جهازٌ لا يفتح ملفّاً على الخادم ولا يصل مزوّدَ ذكاء */
    public function test_a_reported_place_never_opens_a_file_on_the_server(): void
    {
        $this->seedCore();
        $token = $this->mobileLogin($this->employee, 'inst-fault-6')['access_token'];
        $this->report(['trace' => ['#0      main (/etc/passwd:1:1)', '#1      main (file:///home/dev/app.dart:1:1)', '#2      main (package:../../.env:1:1)']], $token)->assertOk();
        $e = ErrorEvent::query()->where('kind', 'app')->sole();
        $this->assertStringNotContainsString('passwd', (string) $e->trace . $e->file);
        $this->assertNull(ErrorSnippet::realPath($e));

        $e->file = base_path('app/Support/helpers.php');
        $this->assertNotNull(ErrorSnippet::realPath($e));
        $this->assertNull(ErrorSnippet::realPath($e, true), 'ما يبلّغ عنه جهازٌ لا يغادر إلى نموذج');
    }

    /** بناءٌ بلا أسماء: العنوانُ ومعرّفُ البناء يبقيان ليُستخرج منهما الاسم */
    public function test_a_stripped_build_keeps_the_addresses_that_name_it(): void
    {
        $id = "build_id: '6f1ed56b1b6f0c2a9d3e4f5a6b7c8d9e'";
        $f = AppFault::from(['kind' => 'minified:aB', 'message' => 'Null check operator used on a null value', 'trace' => ['*** *** ***', 'pid: 9912, tid: 9940, name 1.ui', $id,
            '    #00 abs 0000007f8c0d7a8b virt 00000000002a7a8b _kDartIsolateSnapshotInstructions+0x1d7a8b']]);
        $this->assertSame("{$id}\n#00 abs 0000007f8c0d7a8b virt 00000000002a7a8b _kDartIsolateSnapshotInstructions+0x1d7a8b", $f['trace']);
        $this->assertSame('Error: Null check operator used on a null value', $f['message']);
        $this->assertNull($f['file']);
    }

    /** أُصلح في نسخةٍ جديدة، وفي يد الناس القديمة: بلاغُها يُعدّ ولا يعيد فتحه ولا يُشعر. وعودتُه في ما بعدها عودة */
    public function test_an_old_app_still_reporting_a_solved_fault_does_not_reopen_it(): void
    {
        $this->seedCore();
        $token = $this->mobileLogin($this->employee, 'inst-fault-8')['access_token'];
        $body = ['message' => 'Stack Overflow', 'trace' => [self::HOME]];
        foreach (['1.9.0', '1.10.0', '1.5.0'] as $v) $this->report(['release' => $v] + $body, $token)->assertOk();
        $row = fn () => ErrorEvent::query()->where('kind', 'app')->sole();

        $this->actingAs($this->owner)->post(route('errors.status', $row()->id), ['to' => 'resolved'])->assertRedirect();
        $this->assertSame('1.10.0', $row()->resolved_release, 'يُختم بأحدث نسخةٍ وقع فيها، لا بنسخة الخادم ولا بآخر بلاغ');
        $this->get(route('errors.show', $row()->id))->assertOk()->assertSee('وما بعد النسخة');

        foreach (['1.5.0', '1.10.0', ''] as $v) $this->report(['release' => $v] + $body, $token)->assertOk();
        $this->assertSame(['محلول', 6], [$row()->status, (int) $row()->count]);
        $this->assertNull($row()->regressed_at);
        $this->assertSame(0, HubNotification::query()->where('kind', 'error')->count());

        $this->report(['release' => '1.11.0'] + $body, $token)->assertOk();
        $this->assertSame(['جديد', '1.11.0'], [$row()->status, $row()->regression_release]);
        $this->assertSame(1, HubNotification::query()->where('kind', 'error')->where('user_id', $this->owner->id)->count(), 'وعودةُ ما أُصلح تُقال مرّة');
    }

    /** عطلٌ بلا ملفٍّ ولا رابط لا يُنسب إليه كلُّ ما في المركز */
    public function test_a_fault_without_a_place_has_no_siblings(): void
    {
        $this->seedCore();
        \App\Support\Ops\ErrorLog::capture('php', 'عطلٌ لا صلةَ له', 'a.php', 1);
        $token = $this->mobileLogin($this->employee, 'inst-fault-7')['access_token'];
        $this->report(['kind' => 'StackOverflowError', 'message' => 'Stack Overflow'], $token)->assertOk();
        $e = ErrorEvent::query()->where('kind', 'app')->sole();
        $this->actingAs($this->owner)->get(route('errors.show', $e->id))->assertOk()->assertDontSee('عطلٌ لا صلةَ له')->assertSee('بلا موضعٍ في الشيفرة');
    }
}
