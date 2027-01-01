<?php

/*
|---------------------------------------------------------------------------
| مساراتُ الويب — الموصلات (قراءةُ مصادر الشركة عند المزوّدين)
|---------------------------------------------------------------------------
| جزءٌ من مجموعة `auth` في routes/web.php. الحقُّ وتأكيدُ الهويّة في المتحكّمات: يقرأ من يرى وحدةَ `apis`، ويغيّر
| المالكُ أو من مُنح المفتاحَ `connect` عليها، في شركاته وحدها. وما يسأل مزوّداً مخنوقُ العدد.
*/

use App\Http\Controllers\Web\ConnectAccountController as Account;
use App\Http\Controllers\Web\ConnectBuildController as Build;
use App\Http\Controllers\Web\ConnectController as Connect;
use App\Http\Controllers\Web\ConnectDoorController as Door;
use App\Http\Controllers\Web\ConnectSourceController as Source;
use App\Http\Controllers\Web\ConnectStopController as Stop;
use Illuminate\Support\Facades\Route;

    // تُكتب هذه الصفحةُ مرّةً عند كلِّ مزوّدٍ يعطي الحقَّ على صفحته (`Consent::WAY_BACK`)
    Route::get('connect/back', [Account::class, 'back'])->middleware('throttle:20,1')->name('connect.back');

    Route::prefix('admin/connect')->name('connect.')->group(function () {
        Route::get('/', [Connect::class, 'index'])->name('index');
        Route::get('catalogue', [Connect::class, 'catalogue'])->name('catalogue');
        Route::get('catalogue/{provider}', [Connect::class, 'provider'])->where('provider', '[a-z][a-z0-9_]{1,63}')->name('provider');

        Route::post('accounts', [Account::class, 'store'])->middleware('throttle:30,1')->name('account.store');
        Route::prefix('accounts/{id}')->whereUuid('id')->group(function () {
            Route::get('/', [Account::class, 'show'])->name('account');
            Route::middleware('throttle:30,1')->group(function () {
                Route::post('settings', [Account::class, 'change'])->name('account.change');
                Route::post('right/end', [Account::class, 'endRight'])->name('account.right.end');
                Route::post('confirm', [Account::class, 'confirm'])->name('account.confirm');
                Route::post('act', [Account::class, 'act'])->name('account.act');
                Route::post('budget', [Account::class, 'budget'])->name('account.budget');
                Route::post('storage', [Account::class, 'storage'])->name('account.storage');
            });
            // كلُّ واحدٍ من هذه يسأل المزوّد
            Route::middleware('throttle:10,1')->group(function () {
                Route::post('right', [Account::class, 'right'])->name('account.right');
                Route::post('consent', [Account::class, 'consent'])->name('account.consent');
                Route::post('look', [Account::class, 'look'])->name('account.look');
                Route::post('test', [Account::class, 'test'])->name('account.test');
            });
        });

        Route::prefix('sources/{id}')->whereUuid('id')->group(function () {
            Route::get('/', [Source::class, 'show'])->name('source');
            Route::middleware('throttle:30,1')->group(function () {
                Route::post('give', [Source::class, 'give'])->name('source.give');
                Route::post('back', [Source::class, 'takeBack'])->name('source.back');
                Route::post('choose', [Source::class, 'choose'])->name('source.choose');
                Route::post('read', [Source::class, 'read'])->name('source.read');
                Route::post('refused/again', [Source::class, 'again'])->name('source.again');
                Route::post('refused/give-up', [Source::class, 'giveUp'])->name('source.give_up');
                // رسائلُ المزوّد: العنوانُ الذي يطرقه هو `hook.receive` في routes/web.php
                Route::post('door', [Door::class, 'store'])->name('source.door');
                Route::post('door/secret', [Door::class, 'secret'])->name('source.door.secret');
                Route::post('door/act', [Door::class, 'act'])->name('source.door.act');
                Route::post('messages/{message}/again', [Door::class, 'again'])->name('source.message.again');
            });
        });
        Route::post('runs/{id}', [Source::class, 'run'])->whereUuid('id')->middleware('throttle:30,1')->name('run');

        Route::middleware('throttle:30,1')->group(function () {
            Route::post('stops', [Stop::class, 'store'])->name('stop');
            Route::post('stops/everywhere', [Stop::class, 'everywhere'])->name('stop.everywhere');
            Route::post('stops/{id}/lift', [Stop::class, 'lift'])->name('stop.lift');
            Route::post('hosts', [Stop::class, 'askForAHost'])->name('host.ask');
            Route::post('hosts/{id}', [Stop::class, 'host'])->name('host');
        });
    });

    // كتابةُ موصلٍ لنظامٍ ليس في الدليل: مسودّةٌ يكتبها واحد، ونسخةٌ يعتمدها آخر. وقدرتُها `connect.build` لكلِّ شركة
    Route::prefix('admin/connect/build')->name('connectbuild.')->group(function () {
        Route::get('/', [Build::class, 'index'])->name('index');
        Route::get('drafts/{id}', [Build::class, 'draft'])->name('draft');
        Route::get('versions/{id}', [Build::class, 'version'])->name('version');
        Route::middleware('throttle:60,1')->group(function () {
            Route::post('/', [Build::class, 'store'])->name('store');
            Route::post('drafts/{id}/steps/{step}', [Build::class, 'step'])->where('step', '[a-z_]{1,20}')->name('step');
            Route::post('drafts/{id}/hand-in', [Build::class, 'handIn'])->name('hand_in');
            Route::post('drafts/{id}/drop', [Build::class, 'drop'])->name('drop');
            Route::post('versions/{id}/decision', [Build::class, 'decide'])->name('decide');
            Route::post('versions/{id}', [Build::class, 'act'])->name('act');
        });
    });
