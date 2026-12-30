<?php

namespace Tests\Feature\Review15;

use App\Models\AiModel;
use App\Models\AiProvider;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Workforce\Runner;
use Tests\Feature\Workforce\DigitalCase;

/** مراجعة C-013: نصُّ مهمة الموظف الرقميّ كتبه إنسانٌ كالسؤال، ولا يُفحص كالسؤال */
class CeilingWorkerTest extends DigitalCase
{
    public function test_هاتفٌ_وهويةٌ_في_نصِّ_مهمةٍ_للموظف_الرقميِّ_يبلغان_مزوّداً_سقفُه_سري(): void
    {
        AiProvider::query()->whereIn('id', AiModel::query()->select('provider_id'))->update(['max_classification' => C::CONFIDENTIAL]);
        $this->given($this->hired(), 'جهّز ردّاً لصاحب الهاتف 0551234567 ورقم هويته 288010112345');
        Runner::tick();

        $this->assertFalse(str_contains((string) json_encode($this->sent, JSON_UNESCAPED_UNICODE), '0551234567'), 'خرج الهاتفُ والهويةُ مع المهمة');
    }
}
