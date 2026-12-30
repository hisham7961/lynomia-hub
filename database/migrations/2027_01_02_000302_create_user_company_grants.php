<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations (user_legal_entity_access) — محمولاً على شركات Hub.
 *
 * منحُ شركةٍ بموعد فوق `users.companies`. الجدولُ يولد فارغاً، فلا يتغيّر ما يراه أحدٌ من القائمين.
 * والرجوعُ عنه لا يفتح لأحدٍ ما أُغلق عنه (`shut`).
 */
return new class extends Migration
{
    /** شركةٌ في السلة لا سجلَّ لها ولا تُعرض: قائمةٌ فيها وحدَها لا تطابق شركة */
    public const NOWHERE = '00000000-0000-4000-8000-270102000302';

    public function up(): void
    {
        if (Schema::hasTable('user_company_grants')) return;

        Schema::create('user_company_grants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('company_id');
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');                       // آخرُ لحظةٍ تصحّ فيها
            $t->string('reason', 500);
            $t->uuid('granted_by');
            $t->dateTime('revoked_at')->nullable();
            $t->uuid('revoked_by')->nullable();
            $t->string('revoked_reason', 500)->nullable();
            $t->dateTime('lifted_at')->nullable();         // رُفع القيدُ عن صاحبها: لا تعود تقيّده
            $t->uuid('lifted_by')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'lifted_at'], 'user_company_grants_user_idx');
            $t->index(['ends_at', 'revoked_at'], 'user_company_grants_open_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('user_company_grants')) return;
        $this->shut();
        Schema::drop('user_company_grants');
    }

    /**
     * من كانت تحدّه منحُه وحدَها قائمتُه الدائمةُ فارغة، والفارغةُ بلا هذا الجدول تُقرأ «كلَّ الشركات». فتُكتب له
     * قائمةٌ لا تطابق شركة، ويبقى مغلقاً حتى يكتب مديرُ المستخدمين قائمتَه.
     *
     * وصفٌّ في السلة لا معرّفٌ مجهول: نموذجُ الحساب يُبقي عند الحفظ قائمةً كلُّ شركاتها محذوفة، ويقرأ غيرَها «أُفرغت».
     */
    public function shut(): void
    {
        $limited = DB::table('user_company_grants')->whereNull('lifted_at')->where('starts_at', '<=', now())
            ->where(fn ($w) => $w->whereNull('revoked_at')->orWhereColumn('revoked_at', '>=', 'starts_at'))->distinct()->pluck('user_id');
        $ids = DB::table('users')->whereIn('id', $limited)->orderBy('id')->get(['id', 'companies'])
            ->filter(fn ($u) => array_filter((array) json_decode((string) $u->companies, true)) === [])->pluck('id')->all();
        if ($ids === []) return;

        DB::table('companies')->insertOrIgnore(['id' => self::NOWHERE, 'name_ar' => 'بلا شركة (حساباتٌ كانت شركاتُها بموعد)',
            'notes' => 'لا تُستعاد ولا يُسجَّل عليها شيء: تُبقي مغلقةً حساباتٍ رُجع عن منحها، إلى أن تُكتب لها شركاتُها.',
            'created_at' => now(), 'updated_at' => now(), 'deleted_at' => now()]);
        DB::table('users')->whereIn('id', $ids)->update(['companies' => json_encode([self::NOWHERE])]);
        Log::warning('أُزيلت المنحُ المؤرَّخة: حساباتٌ لا ترى الآن أيَّ شركة حتى تُكتب لها قائمتُها', ['users' => $ids]);
    }
};
