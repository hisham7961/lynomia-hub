<?php

namespace Tests\Feature\Review;

use App\Models\Purchase;
use App\Models\Role;
use App\Models\User;
use Tests\TestCase;

/** المعتمِدُ يكتب المبلغَ بنفسه على طلبِ غيره ثم يعتمده — قاعدةُ «من أعدّ الأرقام لا يعتمدها» مطبَّقةٌ على المسيّر وحدَه */
class PurchaseSelfApprovalReviewTest extends TestCase
{
    public function test_who_rewrites_the_amount_does_not_approve_it(): void
    {
        $this->seedCore();
        $all = collect(array_keys(config('hub.modules')))->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1]])->all();
        $role = Role::create(['name' => 'معتمِد', 'scope' => 'all', 'flags' => ['approve' => 1], 'matrix' => $all]);
        $me = User::create(['name' => 'م', 'email' => 'm@test.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $p = Purchase::create(['doc_no' => 'PO-1', 'status' => 'بانتظار الاعتماد', 'amount' => 100, 'date' => now()->toDateString()]);
        $p->forceFill(['created_by' => $this->employee->id])->saveQuietly();

        $this->actingAs($me)->put("/m/purchases/{$p->id}", ['no' => 'PO-1', 'status' => 'بانتظار الاعتماد', 'amount' => 90000, 'total' => 90000, 'date' => now()->toDateString()]);
        $this->assertSame(90000.0, (float) $p->fresh()->amount, 'تهيئة');
        $this->post("/purchase/{$p->id}/act", ['do' => 'approve']);
        $this->assertNotSame('معتمد', $p->fresh()->status);
    }
}
