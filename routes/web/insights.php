<?php

/*
|---------------------------------------------------------------------------
| مساراتُ الويب — التتبّعُ ورحلةُ العميل والابتكارُ والسياساتُ والأهدافُ والمراقبةُ والمرفقات
|---------------------------------------------------------------------------
| جزءٌ من مجموعة `auth` في routes/web.php يُضمَّن **في موضعه نفسِه** (docs/REORG_PLAN.md §R3):
| الترتيبُ يحكم مطابقةَ المسارات ذات المتغيّرات، والوسائطُ موروثةٌ من المجموعة. تغييرُ
| ترتيبٍ أو اسمٍ أو وسيطٍ تُسقطه لقطةُ المسارات (tests/Fixtures/structure/routes.json).
*/

use App\Http\Controllers\Web\AppCenterController;
use App\Http\Controllers\Web\AttachmentController;
use App\Http\Controllers\Web\JourneyController;
use App\Http\Controllers\Web\TraceController;
use App\Http\Controllers\Web\PerformanceController;
use App\Http\Controllers\Web\PortalController;
use App\Http\Controllers\Web\LegalController;
use App\Http\Controllers\Web\PurchaseController;
use App\Http\Controllers\Web\QuoteBuilderController;
use App\Http\Controllers\Web\QuoteController;
use App\Http\Controllers\Web\SupportController;
use Illuminate\Support\Facades\Route;

    // ── خيط التتبع من الفكرة إلى النشر ──
    Route::get('trace/{module}/{id}', [TraceController::class, 'show'])->name('trace');

    // ── رحلة العميل ──
    Route::get('journey/{id}', [JourneyController::class, 'show'])->name('journey');

    // ── مركز الابتكار ──
    Route::get('innovation', [\App\Http\Controllers\Web\InnovationController::class, 'index'])->name('innovation');
    Route::post('ideas/{id}/promote', [\App\Http\Controllers\Web\InnovationController::class, 'promote'])->name('ideas.promote');

    // ── الخطة الاستراتيجية، وأوراقُ جدوى الأفكار ── الحارسُ `PlanAccess`
    Route::controller(\App\Http\Controllers\Web\StrategyController::class)->prefix('strategy')->name('strategy.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
        Route::get('{id}', 'show')->whereUuid('id')->name('show');
        Route::post('{id}', 'act')->whereUuid('id')->middleware('throttle:60,1')->name('act');
        Route::get('{id}/edit', 'edit')->whereUuid('id')->name('edit');
        Route::get('{id}/difference', 'difference')->whereUuid('id')->name('difference');
        Route::get('{id}/review/{rid}', 'review')->whereUuid(['id', 'rid'])->name('review');
    });
    Route::post('opportunities/{id}', [\App\Http\Controllers\Web\OpportunityController::class, 'act'])->whereUuid('id')->middleware('throttle:60,1')->name('opportunities.act');
    Route::post('opportunity-weights', [\App\Http\Controllers\Web\OpportunityController::class, 'weights'])->name('opportunities.weights');

    // ── السوق والمنافسون ── الحارسُ `SectionAccess::MARKET`
    Route::controller(\App\Http\Controllers\Web\MarketController::class)->prefix('market')->name('market.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'act')->middleware('throttle:60,1')->name('act');
        Route::get('rivals/{id}', 'rival')->whereUuid('id')->name('rival');
    });
    Route::controller(\App\Http\Controllers\Web\PresenceController::class)->prefix('presence')->name('presence.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'act')->middleware('throttle:30,1')->name('act');
    });
    Route::controller(\App\Http\Controllers\Web\WatchedPageController::class)->prefix('market/pages')->name('market.pages')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'act')->middleware('throttle:30,1')->name('.act');
        Route::get('{id}/text/{version}', 'text')->whereUuid('id')->whereNumber('version')->name('.text');
    });
    Route::controller(\App\Http\Controllers\Web\MarketEntryController::class)->prefix('markets')->name('markets.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'act')->middleware('throttle:60,1')->name('act');
        Route::get('{id}', 'show')->whereUuid('id')->name('show');
    });
    // ── قيمةُ التحسينات ── الحارسُ `SectionAccess::VALUE`
    Route::controller(\App\Http\Controllers\Web\WorthController::class)->prefix('value')->name('value.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'act')->middleware('throttle:60,1')->name('act');
        Route::get('{id}', 'show')->whereUuid('id')->name('show');
    });
    // ── أين نضع المال ── الحارسُ `SectionAccess::GROUP`
    Route::controller(\App\Http\Controllers\Web\CapitalController::class)->prefix('capital')->name('capital.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
        Route::post('{id}', 'close')->whereUuid('id')->middleware('throttle:30,1')->name('close');
    });
    // ── أين يقف العمل ── الحارسُ نفسُه، ومعه رؤيةُ وحدة العملية
    Route::controller(\App\Http\Controllers\Web\ProcessController::class)->prefix('processes')->name('processes.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'act')->middleware('throttle:60,1')->name('act');
        Route::get('{module}', 'show')->whereIn('module', array_keys(\App\Support\Insights\Strategy\Flow\Stages::ALL))->name('show');
    });

    // ── مركز السياسات والإقرارات (والمعرفة الإلزامية) ──
    Route::get('policies', [\App\Http\Controllers\Web\PolicyController::class, 'index'])->name('policies.board');
    Route::post('{module}/{id}/announce', [\App\Http\Controllers\Web\PolicyController::class, 'announce'])
        ->whereIn('module', ['policies', 'kb'])->name('acks.announce');
    Route::post('{module}/{id}/ack', [\App\Http\Controllers\Web\PolicyController::class, 'ack'])
        ->whereIn('module', ['policies', 'kb'])->name('acks.ack');

    // ── لوحة الأهداف والنتائج ──
    Route::get('okrs', [\App\Http\Controllers\Web\OkrController::class, 'index'])->name('okrs.board');
    Route::post('okrs/refresh', [\App\Http\Controllers\Web\OkrController::class, 'refresh'])->name('okrs.refresh');

    // ── المراقبة الحيّة: فحصٌ عند الطلب لسيرفر أو موقع ──
    // حدُّ معدّل (v2.324): الفحصُ يحجز عاملاً ثوانيَ طويلة (مهلةُ الشبكة)، وكان
    // بلا سقف — فضغطاتٌ متتالية تستهلك عمّالَ الخادم كلَّهم بلا أي استغلال
    Route::post('monitor/{module}/{id}/check', [\App\Http\Controllers\Web\MonitorController::class, 'check'])
        ->middleware('throttle:10,1')->name('monitor.check');

    // ── مركز السوشال ميديا: مراقبة وتحليل ──
    Route::get('social', [\App\Http\Controllers\Web\SocialController::class, 'index'])->name('social.index');
    Route::post('social/snapshot', [\App\Http\Controllers\Web\SocialController::class, 'snapshot'])->name('social.snapshot');

    // ── المرفقات الشاملة على أي سجل ──
    // ── الرفعُ المقطَّع: قطعٌ صغيرةٌ تصل حيث لا يمرّ الملفُّ الكبير ──
    // معدّلٌ واسع: غيغابايتٌ بقطعٍ ٤ م.ب = ٢٥٦ طلباً — والحدُّ يحمي من الإغراق
    Route::post('uploads/chunk', [\App\Http\Controllers\Web\UploadChunkController::class, 'chunk'])
        ->name('upload.chunk')->middleware('throttle:900,1');
    Route::post('uploads/finish', [\App\Http\Controllers\Web\UploadChunkController::class, 'finish'])
        ->name('upload.finish')->middleware('throttle:120,1');

    Route::post('attachments', [AttachmentController::class, 'store'])->name('att.store');
    Route::get('attachments/{id}/dl', [AttachmentController::class, 'download'])->name('att.dl');
    Route::get('attachments/{id}/view', [AttachmentController::class, 'preview'])->name('att.view');
    // حزمةُ مرفقات سجلٍّ واحد — بصلاحية السجل نفسه
    Route::get('attachments/{module}/{recordId}/zip', [AttachmentController::class, 'zip'])->name('att.zip');
    Route::post('attachments/{id}/move', [AttachmentController::class, 'move'])->name('att.move');
    // قواعدُ الوصولِ للوثيقةِ على مستوى المورد (المستوى 5/6) — للمالكِ أو محرِّرِ وحدةِ السجل
    Route::post('attachments/{id}/access', [AttachmentController::class, 'access'])->name('att.access');
    Route::delete('attachments/{id}/access/{ruleId}', [AttachmentController::class, 'accessClear'])->name('att.access.clear');
    Route::delete('attachments/{id}', [AttachmentController::class, 'destroy'])->name('att.destroy');
    Route::get('employee/{id}', [PortalController::class, 'employee'])->name('portal.employee');
    Route::get('app/{id}', [AppCenterController::class, 'show'])->name('apps.center');
    Route::get('quote/{id}/doc', [QuoteController::class, 'doc'])->name('quotes.doc');
    Route::get('quote/{id}/pdf', [QuoteController::class, 'pdf'])->name('quotes.pdf');
    Route::get('quote/{id}/diff', [QuoteController::class, 'diff'])->name('quotes.diff');
    Route::post('quote/{id}/act', [QuoteController::class, 'act'])->name('quotes.act');
    // بنّاء العرض المهنيّ: بنودٌ مهيكلة ومراحلُ دفع (تُعيد حساب الإجمالي خادمياً)
    Route::post('quote/{id}/line', [QuoteBuilderController::class, 'storeLine'])->name('quotes.line.store');
    Route::delete('quote/{id}/line/{line}', [QuoteBuilderController::class, 'destroyLine'])->name('quotes.line.destroy');
    Route::post('quote/{id}/line/{line}/toggle', [QuoteBuilderController::class, 'toggleLine'])->name('quotes.line.toggle');
    // أوامر التغيير: تطبيقٌ على المشروع + مستند PDF
    Route::post('changeorder/{id}/apply', [\App\Http\Controllers\Web\ChangeOrderController::class, 'apply'])->name('changeorders.apply');
    Route::get('changeorder/{id}/pdf', [\App\Http\Controllers\Web\ChangeOrderController::class, 'pdf'])->name('changeorders.pdf');
    // قضيةُ القرار: خياراتُه ودليلُه والمتوقَّع منه ونتيجتُه، وأوزانُ معاييره
    Route::post('decision/{id}/case', [\App\Http\Controllers\Web\DecisionCaseController::class, 'act'])->name('decisions.case');
    Route::post('decision-weights', [\App\Http\Controllers\Web\DecisionCaseController::class, 'weights'])->name('decisions.weights');
    Route::post('quote/{id}/milestone', [QuoteBuilderController::class, 'storeMilestone'])->name('quotes.ms.store');
    Route::delete('quote/{id}/milestone/{ms}', [QuoteBuilderController::class, 'destroyMilestone'])->name('quotes.ms.destroy');
    Route::post('fin/{id}/act', [\App\Http\Controllers\Web\FinController::class, 'act'])->name('fin.act');
    Route::post('entry/{id}/line', [\App\Http\Controllers\Web\EntryController::class, 'line'])->name('entries.line');
    Route::delete('entry/{id}/line/{lineId}', [\App\Http\Controllers\Web\EntryController::class, 'dropLine'])->name('entries.line.drop');
    Route::post('entry/{id}/post', [\App\Http\Controllers\Web\EntryController::class, 'post'])->name('entries.post');
    Route::post('stockmv/{id}/act', [\App\Http\Controllers\Web\StockController::class, 'act'])->name('stockmv.act');
    Route::post('payroll/{id}/act', [\App\Http\Controllers\Web\PayrollController::class, 'act'])->name('payroll.act');
    Route::post('candidates/{id}/hire', [\App\Http\Controllers\Web\HireController::class, 'hire'])->name('recruit.hire');
    Route::post('meetings/{id}/extract', [\App\Http\Controllers\Web\MinutesController::class, 'extract'])->name('meetings.extract');
    Route::get('supplier-scores', [PurchaseController::class, 'scores'])->name('supplierscores');
    Route::get('purchase/{id}/doc', [PurchaseController::class, 'doc'])->name('purchases.doc');
    Route::post('purchase/{id}/act', [PurchaseController::class, 'act'])->name('purchases.act');
    // مبيعاتُ الشركة من مرآة أودو: التغيّرُ وسببُه ومصدرُه، والمستنداتُ خلف كلِّ رقم. الحارسُ `MirrorScope`
    Route::get('company-sales', [\App\Http\Controllers\Web\CompanySalesController::class, 'index'])->name('companysales.index');
    Route::get('company-sales/evidence', [\App\Http\Controllers\Web\CompanySalesController::class, 'evidence'])->name('companysales.evidence');
    Route::post('company-sales/followup', [\App\Http\Controllers\Web\CompanySalesController::class, 'followUp'])->middleware('throttle:30,1')->name('companysales.followup');
    Route::post('company-sales/followup/reject', [\App\Http\Controllers\Web\CompanySalesController::class, 'rejectFollowUp'])->middleware('throttle:30,1')->name('companysales.followup.reject');
    // دفاترُ الشركة المستوردة من أودو: القوائمُ والذممُ والنقد، والسطورُ خلف كلِّ رقم. الحارسُ `MirrorScope` بمجال `books`
    Route::controller(\App\Http\Controllers\Web\CompanyBooksController::class)->prefix('company-books')->name('companybooks.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('statement/{kind}', 'statement')->name('statement');
        Route::get('aging', 'aging')->name('aging');
        Route::get('lines', 'lines')->name('lines');
        Route::get('receipts', 'receipts')->name('receipts');
        Route::get('export/{what}', 'export')->middleware('throttle:30,1')->name('export');
        Route::post('holds', 'hold')->middleware('throttle:30,1,cash-holds')->name('hold');
    });
    // إقفالُ الفترات بتوقيع شخصين. الحارسُ `Closings::denied`، والقفلُ نفسُه على النموذج في `PeriodLock`
    Route::get('finance-closing', [\App\Http\Controllers\Web\ClosingController::class, 'index'])->name('closing.index');
    Route::get('finance-closing/{id}/balances', [\App\Http\Controllers\Web\ClosingController::class, 'balances'])->whereUuid('id')->name('closing.balances');
    Route::post('finance-closing', [\App\Http\Controllers\Web\ClosingController::class, 'act'])->middleware('throttle:30,1')->name('closing.act');
    // الحملاتُ بكلفتها وفواتيرها، والتجارب. الحارسُ `MarketScope`
    Route::controller(\App\Http\Controllers\Web\MarketingController::class)->prefix('marketing')->name('marketing.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'act')->middleware('throttle:60,1,marketing')->name('act');
        Route::get('campaigns/{id}', 'campaign')->whereUuid('id')->name('campaign');
        Route::get('experiments/{id}', 'experiment')->whereUuid('id')->name('experiment');
    });
    // بنودُ العقود بمقاطعها، ومقابلتُها بفواتيرها. الحارسُ `TermScope`
    Route::controller(\App\Http\Controllers\Web\ContractTermsController::class)->prefix('contract-terms')->name('terms.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{id}', 'show')->whereUuid('id')->name('show');
        Route::post('{id}', 'act')->whereUuid('id')->middleware('throttle:60,1,contract-terms')->name('act');
    });
    // نوعُ كلِّ حساب إيرادٍ ومصروف: يقرؤه من يقرأ الدفاتر، ويقوله من يحرّر القيود
    Route::controller(\App\Http\Controllers\Web\AccountKindsController::class)->prefix('company-books/kinds')->name('companybooks.')->group(function () {
        Route::get('/', 'index')->name('kinds');
        Route::post('/', 'give')->middleware('throttle:60,1')->name('kinds.give');
    });
    // أنواعُ الضرائب وحساباتُ المالك والقروض: يقترح شخصٌ ويعتمد ثانٍ
    Route::controller(\App\Http\Controllers\Web\BookChoicesController::class)->prefix('company-books/choices')->name('companybooks.')->group(function () {
        Route::get('/', 'index')->name('choices');
        Route::post('/', 'act')->middleware('throttle:60,1')->name('choices.act');
    });
    // تدقيقُ الدفاتر: الملاحظاتُ وما فُحص، والقرارُ لمن يحرّر القيود
    Route::controller(\App\Http\Controllers\Web\BooksAuditController::class)->prefix('company-books/audit')->name('companybooks.')->group(function () {
        Route::get('/', 'index')->name('audit');
        Route::get('{id}', 'show')->whereUuid('id')->name('finding');
        Route::post('{id}', 'decide')->whereUuid('id')->middleware('throttle:60,1')->name('decide');
    });
    // ما تغيّر ولم ينتبه له أحد: الملاحظاتُ وما وراءها، ومهمّةُ المراجعة. الحارسُ `ChangeScreen::companies`، ولكلِّ كاشفٍ بابُ مصدره
    Route::controller(\App\Http\Controllers\Web\CompanyChangesController::class)->prefix('company-changes')->name('companychanges.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('one', 'show')->name('show');
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('limit', 'limit')->name('limit');
            Route::post('followup', 'followUp')->name('followup');
            Route::post('followup/reject', 'rejectFollowUp')->name('followup.reject');
        });
    });
    // إلى أين نتجه: الموازنةُ والتوقعُ والنقدُ القادم و«ماذا لو». الحارسُ `Outlook::companies`، وكلُّ قسمٍ بباب مصدره
    Route::controller(\App\Http\Controllers\Web\CompanyOutlookController::class)->prefix('company-outlook')->name('companyoutlook.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('budget', 'budget')->name('budget');
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('budget', 'saveBudget')->name('budget.save');
            Route::post('budget/submit', 'submitBudget')->name('budget.submit');
            Route::post('budget/decide', 'decideBudget')->name('budget.decide');
            Route::post('floor', 'floor')->name('floor');
            Route::post('trials', 'saveTrial')->name('trials.save');
            Route::delete('trials/{id}', 'deleteTrial')->name('trials.delete');
            Route::post('followup', 'followUp')->name('followup');
            Route::post('followup/reject', 'rejectFollowUp')->name('followup.reject');
        });
    });
    Route::get('company-sales/classes', [\App\Http\Controllers\Web\CompanySalesController::class, 'classes'])->name('companysales.classes');
    // حقائقُ المصادر الخارجية: المطلوبُ في المتاجر، ومراجعةُ ما بينها (الربطُ وما لا يتفق)، وقواعدُها للمالك. الحارسُ `FactScope`
    Route::get('store-sales', [\App\Http\Controllers\Web\StoreSalesController::class, 'index'])->name('storesales.index');
    Route::controller(\App\Http\Controllers\Web\SourceReviewController::class)->prefix('source-review')->name('sourcereview.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('record', 'record')->name('record');
        Route::get('cases/{id}', 'case')->where('id', '[0-9]{1,18}')->name('case');
        Route::middleware('throttle:60,1')->group(function () {
            Route::post('answer', 'answer')->name('answer');
            Route::post('answers', 'answerSeveral')->name('answers');
            Route::post('split', 'split')->name('split');
            Route::post('undo', 'undo')->name('undo');
            Route::post('cases/{id}/accept', 'accept')->where('id', '[0-9]{1,18}')->name('accept');
            Route::post('cases/{id}/reopen', 'reopen')->where('id', '[0-9]{1,18}')->name('reopen');
        });
    });
    // القراءةُ من الإنترنت: مفتاحُها ومواقعُها وحدودُها، للمالك وحده (C-050)
    Route::controller(\App\Http\Controllers\Web\OutsideReadingController::class)->prefix('outside-reading')->name('outside.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('stop', 'stop')->middleware('throttle:30,1')->name('stop');
        Route::post('go', 'go')->middleware('throttle:30,1')->name('go');
        Route::post('site', 'site')->middleware('throttle:60,1')->name('site');
        Route::post('limit', 'limit')->middleware('throttle:60,1')->name('limit');
    });
    Route::controller(\App\Http\Controllers\Web\SourceRulesController::class)->prefix('source-rules')->name('sourcerules.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('speak', 'speak')->middleware('throttle:30,1')->name('speak');
        Route::post('keep', 'keep')->middleware('throttle:30,1')->name('keep');
        Route::post('forget', 'forget')->middleware('throttle:10,1')->name('forget');
    });
    // من عملاؤنا ومن نخسره، وماذا سينفد ومتى: من المرآة نفسِها. الحارسُ `MirrorScope`
    Route::get('company-customers', [\App\Http\Controllers\Web\CompanyCustomersController::class, 'index'])->name('companycustomers.index');
    Route::get('company-customers/list', [\App\Http\Controllers\Web\CompanyCustomersController::class, 'records'])->name('companycustomers.records');
    Route::post('company-customers/followup', [\App\Http\Controllers\Web\CompanyCustomersController::class, 'followUp'])->middleware('throttle:30,1')->name('companycustomers.followup');
    Route::post('company-customers/followup/reject', [\App\Http\Controllers\Web\CompanyCustomersController::class, 'rejectFollowUp'])->middleware('throttle:30,1')->name('companycustomers.followup.reject');
    Route::get('company-stock', [\App\Http\Controllers\Web\CompanyStockController::class, 'index'])->name('companystock.index');
    Route::get('company-stock/item', [\App\Http\Controllers\Web\CompanyStockController::class, 'item'])->name('companystock.item');
    Route::post('company-stock/minimum', [\App\Http\Controllers\Web\CompanyStockController::class, 'minimum'])->middleware('throttle:60,1')->name('companystock.minimum');
    Route::post('company-stock/followup', [\App\Http\Controllers\Web\CompanyStockController::class, 'followUp'])->middleware('throttle:30,1')->name('companystock.followup');
    Route::post('company-stock/followup/reject', [\App\Http\Controllers\Web\CompanyStockController::class, 'rejectFollowUp'])->middleware('throttle:30,1')->name('companystock.followup.reject');
    // كتالوجُ التقارير: تعريفاتٌ تقرأ محرّكاتِ الشاشات نفسَها. الحارسُ `ReportCatalogue::find` (404 للمحجوب والمجهول سواءً)
    Route::controller(\App\Http\Controllers\Web\ReportCenterController::class)->prefix('report-center')->name('reportcenter.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('files/{id}', 'download')->middleware('throttle:60,1')->name('file');
        Route::put('saved/{id}/schedule', 'schedule')->middleware('throttle:30,1')->name('schedule');
        Route::delete('saved/{id}/schedule', 'stop')->name('schedule.stop');
        Route::delete('saved/{id}', 'destroy')->name('saved.destroy');
        Route::delete('received/{id}', 'leave')->name('received.leave');
        Route::get('{key}', 'show')->where('key', '[a-z_]+')->name('show');
        Route::post('{key}/save', 'store')->where('key', '[a-z_]+')->middleware('throttle:30,1')->name('save');
        Route::post('{key}/pin', 'pin')->where('key', '[a-z_]+')->middleware('throttle:30,1')->name('pin');
        Route::post('{key}/export', 'export')->where('key', '[a-z_]+')->middleware('throttle:20,1')->name('export');
    });
    // جودةُ المصادر: ما اكتمل من أودو وما ينقص وهل يطابقه. الحارسُ `MirrorScope`
    Route::get('source-quality', [\App\Http\Controllers\Web\SourceQualityController::class, 'index'])->name('sources.quality');
    Route::get('source-quality/months', [\App\Http\Controllers\Web\SourceQualityController::class, 'months'])->name('sources.months');
    // CTO م2 (v2.134): صفحات مساحات العمل المركزية
    // (الطور H · WP-H.3 · §37–38) مساحةُ العمل التقنية — توسيعٌ لمساحة /w/digital:
    // تبويباتٌ تجمع وحداتِ البنية القائمة + تحليلاتِ DigitalAssets. داخليّةٌ حصراً:
    // PortalGuard يردّ حسابَ العميل ٤٠٤ قبلها، والمتحكّمُ يعيد الرفضَ الصلبَ فوق
    // المصفوفة (عميلٌ أو معزولٌ بعملاء → ٤٠٤) ثم `$owner || hub_monitor`.
    Route::get('w/digital/tech', [\App\Http\Controllers\Web\TechWorkspaceController::class, 'index'])->name('tech.workspace');
    // (الطور H · WP-H.2 · §33–36) مستكشفُ العلاقات — إسقاطٌ فوق النماذج الحيّة
    // (لا شجرةَ مخزّنة): كلُّ عقدةٍ عبر hub_read داخل RelationshipProjection.
    // داخليٌّ حصراً: PortalGuard يردّ حسابَ العميل ٤٠٤ قبله، والمتحكّمُ يعيد
    // الرفضَ الصلب (عميلٌ أو معزولٌ بعملاء → ٤٠٤) دفاعاً في العمق.
    // معاملاتُ الهدف query لا مسار — كي تركبها عروضُ SavedView (module='graph') حرفياً.
    Route::get('graph/explore', [\App\Http\Controllers\Web\RelationshipExplorerController::class, 'explore'])->name('graph.explore');
    Route::get('graph/expand', [\App\Http\Controllers\Web\RelationshipExplorerController::class, 'expandNode'])->name('graph.expand');
    Route::get('w/{key}', [\App\Http\Controllers\Web\WorkspaceController::class, 'show'])->name('workspace');
    Route::get('legal', [LegalController::class, 'index'])->name('legal');
    Route::post('legal/rules/{id}/enable', [LegalController::class, 'enableRule'])->name('legal.rule.enable');
    Route::get('support', [SupportController::class, 'index'])->name('support');
    Route::get('performance', [PerformanceController::class, 'index'])->name('performance');

