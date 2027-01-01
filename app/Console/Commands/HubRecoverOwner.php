<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Access\Recovery\Recoveries;
use Illuminate\Console\Command;

/** مالكٌ ضاع هاتفُه ولا شخصان غيرُه يستردّانه (هو وحيد، أو معه مالكٌ واحد): من يملك الخادم يفتح له، ويُكتب ويُخبَر به الجميع. دليل التشغيل 19 */
class HubRecoverOwner extends Command
{
    protected $signature = 'hub:recover-owner {email : بريد المالك} {--reason= : لماذا، ويُكتب في التدقيق} {--show : يطبع الرابط هنا أيضاً، لمن لا بريد صادر عنده}';

    protected $description = 'يفتح استرداد حساب مالكٍ ضاع هاتفه ولا يوجد من يسترده من الموقع';

    public function handle(): int
    {
        $q = User::query()->with('role')->where('email', trim((string) $this->argument('email')));
        $u = $q->first();   // البريدُ فريد
        if ($u === null) {
            $this->error('لا حساب بهذا البريد.');

            return self::FAILURE;
        }
        [$no, $link] = Recoveries::fromServer($u, (string) $this->option('reason'));
        if ($no !== null) {
            $this->error($no);

            return self::FAILURE;
        }
        $this->info('فُتح الاسترداد وأُغلق الحساب وانتهت جلساته. أُرسل الرابط إلى بريده، ويعمل بعد ساعتين، ويسأل عن كلمة المرور ورمز تطبيقٍ جديد.');
        if ($this->option('show')) $this->line((string) $link);

        return self::SUCCESS;
    }
}
