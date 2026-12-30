<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * ممَّ صُنع إعلانُ ميتا: الرابطُ والصورةُ والفيلمُ والبطاقاتُ يقف كلٌّ منها في موضع.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/MetaCreative.php
 */
final class MetaCreative implements ShapesARow
{
    public function shape(string $dataset, array $told): array
    {
        if ($dataset !== 'creatives') {
            return [$told];
        }

        $spec = is_array($told['object_story_spec'] ?? null) ? $told['object_story_spec'] : [];
        [$link, $film, $feed] = [(array) ($spec['link_data'] ?? []), (array) ($spec['video_data'] ?? []), (array) ($told['asset_feed_spec'] ?? [])];
        $cards = $link['child_attachments'] ?? null;

        return [$told + [
            '@format' => match (true) {
                // ميتا تركّب واحداً من صورٍ ونصوصٍ عدّةٍ لكلِّ من يراه.
                $feed !== [] => 'other',
                is_array($cards) && count($cards) > 1 => 'carousel',
                isset($told['video_id']) || $film !== [] || ($told['object_type'] ?? null) === 'VIDEO' => 'video',
                isset($told['image_hash']) || isset($link['image_hash']) || isset($spec['photo_data']) || ($told['object_type'] ?? null) === 'PHOTO' => 'image',
                default => 'other',
            },
            '@headline' => $told['title'] ?? $link['name'] ?? $film['title'] ?? null,
            '@path' => Landing::path($link['link'] ?? $film['call_to_action']['value']['link'] ?? $told['object_url'] ?? null),
        ]];
    }
}
