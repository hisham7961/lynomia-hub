<?php

namespace Tests\Feature\Workforce;

use App\Models\AiModel;
use App\Models\AiProvider;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Workforce\Runner;

/** (C-013) الموظفُ الرقميُّ يحمل ما قرأه: مزوّدٌ سقفُه أدنى لا يراه، ولوحتُه تقول لماذا توقّف */
class CeilingTest extends DigitalCase
{
    private function ceiling(string $level): void
    {
        AiProvider::query()->whereIn('id', AiModel::query()->select('provider_id'))->update(['max_classification' => $level]);
    }

    public function test_ما_قرأه_فوق_السقف_لا_يُرسَل(): void
    {
        $t = $this->given($this->hired());
        $this->ceiling(C::INTERNAL);
        Runner::tick();

        $r = $this->run1($t);
        $this->assertSame([], $this->sent);
        $this->assertNotSame('review', $r->state);
        $this->assertStringContainsString('أعلى درجةً من سقف كل مزود', (string) $r->why);
    }

    public function test_وتحت_السقف_يعمل(): void
    {
        $this->ceiling(C::CONFIDENTIAL);
        $this->reviewed($this->hired());
        $this->assertNotSame([], $this->sent);
    }
}
