<?php

namespace Tests\Feature\Review26;

use Tests\Feature\Strategy\PresenceFixture;
use Tests\TestCase;

/** `websites.site_host` و`host_key` يُحسبان من الرابط ولا يُذكران في `UndeclaredColumns` */
class HiddenSiteHostTest extends TestCase
{
    use PresenceFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPresence();
    }

    public function test_من_حُجب_عنه_رابطُ_الموقع_يقرأ_نطاقَه_في_الواجهة_البرمجية(): void
    {
        $u = $this->reader([$this->co->id], self::presenceMatrix(), ['field_rules' => ['websites' => ['url' => 'hide']]]);
        $r = $this->withToken($this->apiToken($u))->getJson('/api/v1/websites/' . $this->site->id)->assertOk();
        $r->assertJsonMissingPath('data.url');
        $this->assertStringNotContainsString('shop.example.test', $r->getContent());
    }
}
