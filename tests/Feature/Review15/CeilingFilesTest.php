<?php

namespace Tests\Feature\Review15;

use App\Models\AiProvider;
use App\Models\Contract;
use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Collaboration\AttachmentService;
use App\Support\Insights\Duties\ContractDuties;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;
use Tests\Feature\Duties\DutiesFixture;

/** مراجعة C-013: ستةَ عشر صنفاً تفتح نداءً، وخمسةٌ منها تعلن درجةَ ما قرأته (`carrying`). ونصُّ الملفّات ليس منها، فيخرج بأدنى درجة ميزته */
class CeilingFilesTest extends AskReadyCase
{
    use DutiesFixture;

    public function test_هويةٌ_وآيبانٌ_في_ملفِّ_عقدٍ_يبلغان_مزوّداً_سقفُه_سري(): void
    {
        Storage::fake('local');
        [$this->co, $this->other] = [$this->alpha, $this->beta];
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, true, 'تجربة');
        Settings::put('reports.project_digest_profile', 'general', 'test');
        AiProvider::query()->update(['max_classification' => C::CONFIDENTIAL]);
        $sent = '';
        Http::fake(function ($req) use (&$sent) {
            $sent .= json_encode(json_decode((string) $req->body(), true), JSON_UNESCAPED_UNICODE);

            return Http::response(LiteLlmFixtures::answer('{"items":[]}', LiteLlmFixtures::usage()));
        });

        $u = $this->person(['contracts' => ['v' => 1], 'obligations' => ['v' => 1, 'a' => 1]], [], ['flags' => [AskPolicy::FLAG => 1]]);
        $c = Contract::create(['title' => 'عقد عمل', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري']);
        $this->actingAs($u);
        [$a] = AttachmentService::attach('contracts', (string) $c->id, [UploadedFile::fake()->createWithContent('العقد.txt',
            "الطرف الثاني سامر الخطيب، هويته 288010112345، وآيبانه KW81CBKU0000000000001234560101.\nيلتزم بتقديم شهادة الصيانة قبل 15 مايو 2027 إلى الطرف الأول.\n")]);
        $said = ContractDuties::draft($u, $c, (string) $a->id)['message'];

        $this->assertSame([false, false, AskFailures::message(AskFailures::ABOVE_CEILING)], [str_contains($sent, '288010112345'), str_contains($sent, 'KW81CBKU'), $said]);
    }
}
