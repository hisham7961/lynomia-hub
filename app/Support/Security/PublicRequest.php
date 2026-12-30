<?php

namespace App\Support\Security;

/**
 * خياراتُ طلبٍ لا يبلغ إلا الإنترنت المفتوح، فوق الحارس القائم: يحكم `hub_outbound_ok` على كلِّ عنوانٍ للاسم، ويُثبَّت
 * الطلبُ على ما حُكم عليه (`hub_resolve_pin`)، ولا يُتبع تحويل، ولا يمرّ بوسيطٍ من بيئة التشغيل يحلّ الاسمَ مرّةً أخرى.
 *
 * ولا استثناءَ هنا: `monitor.allow_private` لمراقبة خوادم المالك، لا لمن يحمل طلبُه حقّاً لغيره.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/PublicRequest.php
 */
final class PublicRequest
{
    /**
     * @return array<string, mixed> لـ`Http::withOptions()`
     * @throws AddressRefused
     */
    public function optionsFor(string $url): array
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') throw new AddressRefused(AddressRefused::NOT_ENCRYPTED);

        $gate = hub_outbound_ok($url, publicOnly: true);
        if (! $gate['ok']) throw new AddressRefused($gate['code']);

        return ['allow_redirects' => false, 'proxy' => '', 'curl' => hub_resolve_pin($url, $gate['ip'])];
    }
}
