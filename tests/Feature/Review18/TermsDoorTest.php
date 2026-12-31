<?php

namespace Tests\Feature\Review18;

use App\Support\Ai\Workforce\Staff;
use App\Support\Mobile\MobileOpenApi;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Workforce\DigitalCase;

/** بابُ حسم الشروط من الجوال: ترتيبُ الحقِّ مع تأكيد الهوية، وما تقوله المواصفةُ عن عنوانه */
class TermsDoorTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    private const M = '/api/mobile/v1/';

    public function test_من_لا_يعتمد_الشروطَ_تُطلب_كلمةُ_مروره_على_نسخةٍ_حُسمت_بدل_أن_يُقال_له_لا(): void
    {
        $d = $this->hired();
        $viewer = $this->person('ناظر', [$this->alpha->id], self::RIGHTS, ['aiView' => 1]);
        $h = $this->withHeaders($this->bearer($this->mobileLogin($viewer)['access_token']));
        $send = fn (string $version) => $h->postJson(self::M . "ops/workforce/{$d->id}/terms/{$version}", ['decision' => 'approve', 'seal' => 'x'])->getStatusCode();

        $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['name' => 'سعد الثاني']))['ok']);
        $this->assertSame(403, $send((string) Staff::waitingTerms($d)->id), 'على المنتظِرة: الحقُّ أوّلاً');
        $this->assertSame(403, $send((string) $d->version_id), 'وعلى المحسومة: 428 قبل الحقّ');
    }

    public function test_من_بنى_على_المواصفة_يرسل_رقمَ_نسخة_الشروط_فيُردّ_عليه_404(): void
    {
        $d = $this->hired();
        $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['name' => 'سعد الثاني']))['ok']);
        $draft = $this->withHeaders($this->bearer($this->mobileLogin($this->lead)['access_token']))->getJson(self::M . 'ops/workforce/' . $d->id)->assertOk()->json('data.draft');
        $op = collect(MobileOpenApi::spec()['paths'])->flatMap(fn (array $verbs) => array_values($verbs))->firstWhere('x-route-name', 'mobile.ops.workforce.terms');
        // كان اسمُه `version` فصار `terms_id`: اسمُ المعامل يقول أيضاً ما هو
        $says = (string) collect($op['parameters'])->where('in', 'path')->last()['description'];
        $this->assertSame('terms_id', collect($op['parameters'])->where('in', 'path')->last()['name']);

        // «رقمُ النسخة» في المسار: `draft.number` لا `draft.id`
        $sent = str_contains($says, 'رقم') ? $draft['number'] : $draft['id'];
        $r = $this->withHeaders($this->bearer($this->mobileLogin($this->lead)['access_token']))->postJson(self::M . "ops/workforce/{$d->id}/terms/{$sent}", ['decision' => 'approve', 'seal' => $draft['seal']]);
        $this->assertSame(428, $r->getStatusCode(), "المواصفةُ تقول «{$says}»، والخادمُ يريد المعرّف");
    }
}
