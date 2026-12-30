<?php

namespace Tests\Feature\Review17;

use App\Models\Attachment;
use App\Models\Client;
use Illuminate\Http\UploadedFile;

/** والإعدادُ مطفأ: ما كان يُفتح يبقى يُفتح، وما خُتم قبل الإطفاء لا يفكّه من ليس له */
class SwitchedOffTest extends ReviewCase
{
    private const LOOKS_SEALED = "LHSEAL1\n وهذا نصُّ ملاحظةٍ عاديةٍ أطولُ من ستٍّ وخمسين بايتاً، كتبها موظفٌ بيده";

    private function upload(string $name, string $bytes): Attachment
    {
        $c = Client::create(['name' => 'عميل ' . $name]);
        $this->actingAs($this->employee)->from('/')->post(route('att.store'), ['module' => 'clients', 'record_id' => $c->id, 'file' => UploadedFile::fake()->createWithContent($name, $bytes)])->assertSessionHasNoErrors();

        return Attachment::where('record_id', $c->id)->sole();
    }

    /** قبل هذه الدفعة يُنزَّل كما رُفع. وبعدها 423 «خُتم بمفتاح ليس على هذا الخادم»، والختمُ لم يُشغَّل قطّ */
    public function test_ملف_يبدا_بعلامة_الختم_والختم_مطفا_لا_يفتح_بعد_رفعه(): void
    {
        $a = $this->upload('ملاحظة.txt', self::LOOKS_SEALED);
        $r = $this->get(route('att.dl', $a->id));
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame(self::LOOKS_SEALED, self::sent($r));
    }

    /** ملفٌّ واحدٌ كهذا يرفعه أيُّ موظف، فلا يكتمل تبديلُ المفتاح أبداً، ولا يُقال أيُّ ملفٍّ هو */
    public function test_ملف_يرفعه_اي_موظف_يمنع_اكتمال_تبديل_المفتاح_ابدا(): void
    {
        $this->upload('ملاحظة.txt', self::LOOKS_SEALED);
        $this->newKey();
        [$code, $said] = $this->command('hub:rekey --write');
        $this->assertSame(0, $code, $said);
    }

    /**
     * من سرق نسخةَ القرص لا يقرؤها بلا المفتاح. ومعه حسابُ موظفٍ والختمُ مطفأ: يرفع البايتاتِ المختومةَ إلى سجلٍّ له،
     * فتُحفظ كما هي، ثم ينزّلها فيفكّها له الخادم.
     */
    public function test_من_سرق_نسخة_القرص_يفكها_له_الخادم_برفعها_والختم_مطفا(): void
    {
        $this->sealing();
        $secret = $this->kept(Client::create(['name' => 'عميل لا يراه']), self::pdf(), 'hub/att/secret.pdf');
        $stolen = (string) file_get_contents($this->at($secret->path));
        $this->sealing(false);

        $mine = $this->upload('stolen.bin', $stolen);
        $r = $this->get(route('att.dl', $mine->id));
        $this->assertStringNotContainsString(self::LINE, $r->isOk() ? self::sent($r) : '');
    }
}
