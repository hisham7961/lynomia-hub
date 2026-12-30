<?php

namespace Tests\Feature\Review17;

use App\Models\Client;
use App\Support\Documents\Sealing\Resealing;
use App\Support\Documents\Sealing\SealedFile;
use Illuminate\Support\Facades\DB;

/** ما يصل من فتح الملفّ: ناقصٌ أو معمّىً بردٍّ يقول إنه وصل كاملاً */
class ServingTest extends ReviewCase
{
    private const SEALED_PART = SealedFile::PART + 16;

    /** قطعتان كاملتان وذيلٌ قصير */
    private static function threeParts(): string
    {
        return "%PDF-1.4\n" . str_repeat('A', 2 * SealedFile::PART - 9) . str_repeat('Z', 1000);
    }

    /**
     * التقرير: «ما لا يُفتح (تغيّر، أو قُصّ …): 423 …، ولا يُقيَّد تنزيلاً». ولا يُفحص قبل الترويسة إلا أوّلُ 256 كيلوبايت.
     * وعلى الخادم الحيّ يُكتب HTML صفحة 423 في ذيل الملفّ، فإن كان الذيلُ أقصرَ منها وصل «كاملاً» بـ200 وهو تالف.
     */
    public function test_ملف_تلف_اخره_يرد_200_ويقيد_تنزيلا(): void
    {
        $this->sealing();
        $a = $this->kept(Client::create(['name' => 'عميل']), self::threeParts());
        $raw = (string) file_get_contents($this->at($a->path));
        $raw[strlen($raw) - 100] = $raw[strlen($raw) - 100] === 'x' ? 'y' : 'x';
        file_put_contents($this->at($a->path), $raw);

        $status = $this->actingAs($this->owner)->get(route('att.dl', $a->id))->getStatusCode();
        $this->assertSame([423, 0, 0], [$status, DB::table('download_log')->count(), (int) $a->fresh()->downloads]);
    }

    /** والأمرُ الليليُّ ومركزُ الأمان يعدّان ما ضاع نصفُه «مختوماً» سليماً */
    public function test_ملف_ضاع_اخره_يعد_مختوما_سليما(): void
    {
        $this->sealing();
        $a = $this->kept(Client::create(['name' => 'عميل']), self::threeParts());
        file_put_contents($this->at($a->path), substr((string) file_get_contents($this->at($a->path)), 0, 40 + 2 * self::SEALED_PART));
        [$code, $said] = $this->command('hub:seal-files --write');
        $this->assertStringContainsString('تغيّرت على القرص: 1', $said);
        $this->assertSame(1, $code);
    }

    /** خُتم الملفُّ بين تحضير الردّ وإرساله: يُفتح مسارُه من جديدٍ عند الإرسال، فيصل المعمّى بـ200 */
    public function test_ملف_ختم_بين_تحضير_الرد_وارساله_يصل_معمى(): void
    {
        $a = $this->kept(Client::create(['name' => 'عميل']), self::pdf());
        $this->sealing();
        $r = $this->actingAs($this->owner)->get(route('att.dl', $a->id))->assertOk();
        $this->assertTrue(Resealing::seal($this->at($a->path)));
        $this->assertSame(self::pdf(), self::sent($r));
    }

    /** والحزمةُ أوسعُ نافذةً: ما أُضيف إليها مقروءاً يُقرأ من مساره عند إغلاقها، بعد نسخ ما بعده كلِّه */
    public function test_حزمة_تبنى_والختم_الليلي_يعمل_تحمل_ملفا_معمى_باسمه(): void
    {
        $c = Client::create(['name' => 'عميل']);
        $one = $this->kept($c, self::pdf(), 'hub/att/one.pdf');
        $two = $this->kept($c, self::pdf(), 'hub/att/two.pdf');
        $two->forceFill(['created_at' => now()->addMinute()])->save();
        $this->sealing();

        // الختمُ يبلغ الأوّلَ وقد أُضيف، والبابُ يسأل عن إذن الثاني
        $sealed = null;
        DB::listen(function ($q) use (&$sealed, $one, $two) {
            if ($sealed === null && str_contains($q->sql, 'document_access_rules') && in_array($two->id, $q->bindings, true)) $sealed = Resealing::seal($this->at($one->path));
        });
        $r = $this->actingAs($this->employee)->get(route('att.zip', ['clients', $c->id]))->assertOk();
        $this->assertTrue($sealed, 'الاختبارُ لم يبلغ اللحظةَ المقصودة');
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($r->baseResponse->getFile()->getPathname()) === true);
        $this->assertSame(self::pdf(), $zip->getFromName('one.pdf'));
    }
}
