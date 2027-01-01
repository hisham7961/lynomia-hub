<?php

namespace App\Support\Ai\Voice;

/**
 * التسجيلُ يُقرأ إلى الذاكرة ويُمحى من القرص قبل أن يخرج شيء (`VoiceQuestion::hear`). ويبقى احتمالٌ واحد: أن يموت الطلبُ بين وصول
 * الملف وتلك اللحظة، فلا يمحوه أحد. هذا يمحوه في الساعة التالية: ملفُّ رفعٍ مؤقّتٌ لنا، قديم، وأوّلُه صوتٌ أو فيديو.
 */
final class VoiceLeftovers
{
    /** لا طلبَ يعيش ساعة */
    private const OLDER_THAN = 3600;

    private const SOUNDS = '~^(?:\x1a\x45\xdf\xa3|OggS|RIFF....WAVE|....ftyp)~s';

    public static function sweep(?string $dir = null): int
    {
        $dir ??= (string) (ini_get('upload_tmp_dir') ?: sys_get_temp_dir());
        $gone = 0;
        // أسماءُ PHP لما يُرفع: `php` وستةُ أحرف
        foreach (@scandir($dir) ?: [] as $name) {
            $at = $dir . DIRECTORY_SEPARATOR . $name;
            if (preg_match('/^php[A-Za-z0-9]{6}$/', $name) !== 1 || is_link($at) || ! is_file($at)) continue;
            if (time() - (int) @filemtime($at) < self::OLDER_THAN || (function_exists('posix_geteuid') && @fileowner($at) !== posix_geteuid())) continue;
            if (preg_match(self::SOUNDS, (string) @file_get_contents($at, false, null, 0, 16)) === 1 && @unlink($at)) $gone++;
        }

        return $gone;
    }
}
