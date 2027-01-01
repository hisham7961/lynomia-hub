<?php

namespace Tests\Feature\AiHub;

use App\Models\AiKnowledge;
use App\Models\Company;
use App\Models\KbArticle;
use App\Support\Ai\Brain\InForce;
use App\Support\Ai\Workforce\OfficeKnowledge;
use Tests\TestCase;

class EndedKnowledgeTest extends TestCase
{
    public function test_an_article_past_its_last_day_is_not_served_to_digital_staff(): void
    {
        $this->seedCore();
        $co = Company::create(['name_ar' => 'ألف']);
        $a = KbArticle::create(['title' => 'سياسة الاسترجاع', 'body' => 'ثلاثون يوماً', 'status' => 'منشور', 'company_id' => $co->id, 'ends_on' => now()->addDay()->toDateString()]);
        AiKnowledge::create(['company_id' => $co->id, 'article_id' => $a->id, 'digest' => OfficeKnowledge::digest($a->fresh()), 'approved_by' => $this->owner->id, 'approved_at' => now(), 'expires_on' => now()->addMonths(6)->toDateString()]);
        $this->assertCount(1, OfficeKnowledge::inForce((string) $co->id, null), 'المقدّمة: سارٍ قبل آخر يومه');
        $this->travel(3)->days();
        $this->assertSame([(string) $a->id], InForce::ended('kb', [(string) $a->id]), 'فات آخرُ يومٍ للعمل به');
        $this->assertCount(0, OfficeKnowledge::inForce((string) $co->id, null), 'وما زال يُقرأ للموظف الرقمي على أنه سارٍ');
    }
}
