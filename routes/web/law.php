<?php

/*
|---------------------------------------------------------------------------
| مساراتُ الويب — الكياناتُ القانونية وحقائقُها
|---------------------------------------------------------------------------
| جزءٌ من مجموعة `auth` في routes/web.php يُضمَّن في موضعه. البابُ `App\Support\Law\EntityScope`: ما لا يصله القارئُ ٤٠٤.
| وعدّادُ الكتابة باسمه (`,law`)، فلا يستهلكه ما يكتبه الشخصُ في غير هذه الشاشات.
*/

use App\Http\Controllers\Web\LawActController;
use App\Http\Controllers\Web\LawCaseController;
use App\Http\Controllers\Web\LawController;
use App\Http\Controllers\Web\LawFactController;
use App\Http\Controllers\Web\LawPaperController;
use Illuminate\Support\Facades\Route;

    Route::prefix('law')->name('law.')->group(function () {
        Route::get('/', [LawController::class, 'index'])->name('index');
        Route::get('new', [LawController::class, 'create'])->name('create');
        Route::post('/', [LawController::class, 'store'])->middleware('throttle:60,1,law')->name('store');
        Route::get('entities/{id}', [LawController::class, 'entity'])->whereUuid('id')->name('entity');
        Route::get('entities/{id}/edit', [LawController::class, 'edit'])->whereUuid('id')->name('edit');
        Route::post('entities/{id}', [LawController::class, 'act'])->whereUuid('id')->middleware('throttle:60,1,law')->name('act');
        // حقائقُ الشركة نفسِها، والكتابةُ في الحقائق عن كيانٍ أو عن شركة
        Route::get('companies/{id}', [LawFactController::class, 'company'])->whereUuid('id')->name('company');
        Route::get('{of}/{id}/fact', [LawFactController::class, 'form'])->whereIn('of', ['entity', 'company'])->whereUuid('id')->name('fact');
        Route::post('{of}/{id}/fact', [LawFactController::class, 'save'])->whereIn('of', ['entity', 'company'])->whereUuid('id')->middleware('throttle:60,1,law')->name('fact.save');
        // كلفةُ القضية من صفحة سجلِّها
        Route::post('cases/{id}/cost', [LawCaseController::class, 'cost'])->whereUuid('id')->middleware('throttle:60,1,law')->name('case.cost');
        // السريةُ المهنية على وثيقةٍ أو مرفق
        Route::post('papers/{of}/{id}', [LawPaperController::class, 'act'])->whereIn('of', ['document', 'attachment'])->whereUuid('id')->middleware('throttle:60,1,law')->name('paper');
        // اعتمادُ المحضر وإلغاؤه ودفعاتُ أرباحه من صفحة سجلِّه
        Route::post('acts/{id}', [LawActController::class, 'act'])->whereUuid('id')->middleware('throttle:60,1,law')->name('minute');
    });
