<?php

/*
|---------------------------------------------------------------------------
| سطحُ الجوال — مراكزُ التشغيل والإدارة (`ops/*`)
|---------------------------------------------------------------------------
| يُضمَّن داخل مجموعة `api/mobile/v1` المُصادَقة في routes/api.php قبل الـcatch-all `{module}`.
| كلُّ بوّابةٍ هنا بوّابةُ نظيرتِها الويبيّة نفسُها، والقارئُ قارئُها (لا محرّكَ ثانٍ).
*/

use App\Http\Controllers\Api\MobileBooksController as Books;
use App\Http\Controllers\Api\MobileBriefController as Brief;
use App\Http\Controllers\Api\MobileCommerceController as Commerce;
use App\Http\Controllers\Api\MobileConnectController as Connect;
use App\Http\Controllers\Api\MobileDecisionsController as Decisions;
use App\Http\Controllers\Api\MobileDutiesController as Duties;
use App\Http\Controllers\Api\MobileFinanceController as Finance;
use App\Http\Controllers\Api\MobileLawController as Law;
use App\Http\Controllers\Api\MobileOperationsController as Ops;
use App\Http\Controllers\Api\MobileReportCenterController as Reports;
use App\Http\Controllers\Api\MobileOutlookController as Outlook;
use App\Http\Controllers\Api\MobileSourcesController as Sources;
use App\Http\Controllers\Api\MobileWorkforceController as Workforce;
use App\Http\Controllers\Api\MobileMarketController as Market;
use App\Http\Controllers\Api\MobilePresenceController as Presence;
use App\Http\Controllers\Api\MobileStrategyController as Strategy;
use App\Http\Controllers\Api\MobileWorthController as Worth;
use Illuminate\Support\Facades\Route;

    Route::get('ops/overview', [Ops::class, 'overview'])->name('mobile.ops.overview');
    Route::get('ops/activity', [Ops::class, 'activity'])->name('mobile.ops.activity');
    Route::get('ops/team', [Ops::class, 'team'])->name('mobile.ops.team');
    Route::get('ops/kpis', [Ops::class, 'kpis'])->name('mobile.ops.kpis');

    // موجزُ الأسبوع — للمالك وحدَه، وإعادةُ بنائه بحدِّ الويب نفسِه
    Route::get('ops/brief', [Brief::class, 'latest'])->name('mobile.ops.brief');
    Route::post('ops/brief', [Brief::class, 'rebuild'])->middleware('throttle:4,10,brief')->name('mobile.ops.brief.refresh');

    // خياراتُ الحقول المرجعيّة (ومنها المستخدمون) — مرشّحُ نموذج الويب نفسُه
    Route::get('ops/options/{ref}', [Ops::class, 'options'])->name('mobile.ops.options');

    // المسارات (الأتمتة) — للمالك وحدَه كشاشتها الويبيّة
    Route::get('ops/flows', [Ops::class, 'flows'])->name('mobile.ops.flows.index');
    Route::get('ops/flows/{id}', [Ops::class, 'flow'])->name('mobile.ops.flows.show');
    Route::put('ops/flows/{id}', [Ops::class, 'flowEnabled'])->name('mobile.ops.flows.enabled');

    // مبيعاتُ الشركة: الرقمُ وتفسيرُه ومستنداتُه، والمتابعةُ بقرار إنسان
    Route::get('ops/sales', [Ops::class, 'sales'])->name('mobile.ops.sales');
    Route::get('ops/sales/evidence', [Ops::class, 'salesEvidence'])->name('mobile.ops.sales.evidence');
    Route::post('ops/sales/followup', [Ops::class, 'salesFollowUp'])->name('mobile.ops.sales.followup');
    Route::post('ops/sales/followup/reject', [Ops::class, 'salesFollowUpReject'])->name('mobile.ops.sales.followup_reject');

    // دفاترُ الشركة: قراءةٌ بباب شاشتها
    Route::get('ops/books', [Books::class, 'overview'])->name('mobile.ops.books');
    Route::get('ops/books/statement/{kind}', [Books::class, 'statement'])->name('mobile.ops.books.statement');
    Route::get('ops/books/aging', [Books::class, 'aging'])->name('mobile.ops.books.aging');
    Route::get('ops/books/lines', [Books::class, 'lines'])->name('mobile.ops.books.lines');
    Route::get('ops/books/receipts', [Books::class, 'receipts'])->name('mobile.ops.books.receipts');
    // تدقيقُ الدفاتر: الملاحظةُ بمستندها وقرارُ الإنسان فيها
    Route::get('ops/exchange-rates', [Finance::class, 'exchangeRates'])->name('mobile.ops.exchange_rates');
    Route::get('ops/closing', [Finance::class, 'closing'])->name('mobile.ops.closing');
    Route::get('ops/closing/{id}/balances', [Finance::class, 'closingBalances'])->whereUuid('id')->name('mobile.ops.closing.balances');
    Route::post('ops/closing', [Finance::class, 'actClosing'])->name('mobile.ops.closing.act');
    // الحملاتُ والتجارب
    Route::controller(\App\Http\Controllers\Api\MobileMarketingController::class)->group(function () {
        Route::get('ops/marketing', 'campaigns')->name('mobile.ops.marketing');
        Route::post('ops/marketing', 'write')->name('mobile.ops.marketing.write');
        Route::get('ops/marketing/campaigns/{id}', 'campaign')->whereUuid('id')->name('mobile.ops.marketing.campaign');
        Route::get('ops/marketing/experiments/{id}', 'experiment')->whereUuid('id')->name('mobile.ops.marketing.experiment');
    });
    // بنودُ العقود ومقابلتُها بفواتيرها
    Route::controller(\App\Http\Controllers\Api\MobileContractTermsController::class)->group(function () {
        Route::get('ops/contract-terms', 'contracts')->name('mobile.ops.contract_terms');
        Route::get('ops/contract-terms/{id}', 'terms')->whereUuid('id')->name('mobile.ops.contract_terms.show');
        Route::post('ops/contract-terms/{id}', 'actTerm')->whereUuid('id')->name('mobile.ops.contract_terms.act');
    });
    Route::get('ops/groups', [\App\Http\Controllers\Api\MobileGroupController::class, 'groups'])->name('mobile.ops.groups');
    Route::get('ops/groups/runs/{id}', [\App\Http\Controllers\Api\MobileGroupController::class, 'groupRun'])->whereUuid('id')->name('mobile.ops.groups.run');
    Route::get('ops/books/kinds', [Finance::class, 'kinds'])->name('mobile.ops.books.kinds');
    Route::post('ops/books/kinds', [Finance::class, 'giveKind'])->name('mobile.ops.books.kinds.give');
    Route::get('ops/books/choices', [\App\Http\Controllers\Api\MobileBookChoicesController::class, 'choices'])->name('mobile.ops.books.choices');
    Route::post('ops/books/choices', [\App\Http\Controllers\Api\MobileBookChoicesController::class, 'actChoice'])->name('mobile.ops.books.choices.act');
    Route::get('ops/books/audit', [Finance::class, 'audit'])->name('mobile.ops.books.audit');
    Route::get('ops/books/audit/{id}', [Finance::class, 'auditFinding'])->whereUuid('id')->name('mobile.ops.books.audit.finding');
    Route::post('ops/books/audit/{id}/decision', [Finance::class, 'decideFinding'])->whereUuid('id')->name('mobile.ops.books.audit.decide');
    // ما تغيّر ولم ينتبه له أحد، ومهمّةُ مراجعته بقرار إنسان
    Route::get('ops/changes', [Finance::class, 'changes'])->name('mobile.ops.changes');
    Route::get('ops/changes/one', [Finance::class, 'changeOne'])->name('mobile.ops.changes.one');
    Route::post('ops/changes/followup', [Finance::class, 'changesFollowUp'])->name('mobile.ops.changes.followup');
    Route::post('ops/changes/followup/reject', [Finance::class, 'changesFollowUpReject'])->name('mobile.ops.changes.followup_reject');
    // جودةُ المصادر والمطابقةُ مع أودو
    Route::get('ops/sources', [Finance::class, 'sources'])->name('mobile.ops.sources');
    Route::get('ops/sources/months', [Finance::class, 'sourceMonths'])->name('mobile.ops.sources.months');
    // مركزُ التقارير: الكتالوجُ والمحفوظُ والتقريرُ ببيانات رسمه
    Route::get('ops/reports', [Reports::class, 'catalogue'])->name('mobile.ops.reports');
    Route::get('ops/reports/saved', [Reports::class, 'saved'])->name('mobile.ops.reports.saved');
    Route::get('ops/reports/run/{key}', [Reports::class, 'run'])->where('key', '[a-z_]+')->name('mobile.ops.reports.run');

    // إلى أين نتجه: التوقعُ والموازنةُ والنقدُ القادم والتجربة، والمتابعةُ بقرار إنسان
    Route::get('ops/outlook', [Outlook::class, 'outlook'])->name('mobile.ops.outlook');
    Route::post('ops/outlook/followup', [Outlook::class, 'followUp'])->name('mobile.ops.outlook.followup');
    Route::post('ops/outlook/followup/reject', [Outlook::class, 'followUpReject'])->name('mobile.ops.outlook.followup_reject');
    // المخزونُ والعملاء: من مرآة أودو نفسِها، والمتابعةُ بقرار إنسان
    Route::get('ops/stock', [Commerce::class, 'stock'])->name('mobile.ops.stock');
    Route::get('ops/stock/item', [Commerce::class, 'stockItem'])->name('mobile.ops.stock.item');
    Route::post('ops/stock/followup', [Commerce::class, 'stockFollowUp'])->name('mobile.ops.stock.followup');
    Route::post('ops/stock/followup/reject', [Commerce::class, 'stockFollowUpReject'])->name('mobile.ops.stock.followup_reject');
    Route::get('ops/customers', [Commerce::class, 'customers'])->name('mobile.ops.customers');
    Route::get('ops/customers/list', [Commerce::class, 'customerList'])->name('mobile.ops.customers.list');
    Route::post('ops/customers/followup', [Commerce::class, 'customersFollowUp'])->name('mobile.ops.customers.followup');
    Route::post('ops/customers/followup/reject', [Commerce::class, 'customersFollowUpReject'])->name('mobile.ops.customers.followup_reject');

    // ما قالته المصادرُ الخارجيّة: المطلوبُ في المتاجر، وما ينتظر قراراً بينها. قراءةٌ، والقرارُ على الويب
    Route::get('ops/store-sales', [Sources::class, 'storeSales'])->name('mobile.ops.store_sales');
    Route::get('ops/source-review/questions', [Sources::class, 'questions'])->name('mobile.ops.source_review.questions');
    Route::get('ops/source-review/cases', [Sources::class, 'cases'])->name('mobile.ops.source_review.cases');
    Route::get('ops/source-review/cases/{id}', [Sources::class, 'case'])->name('mobile.ops.source_review.case');
    Route::get('ops/source-review/record', [Sources::class, 'record'])->name('mobile.ops.source_review.record');

    // الامتثالُ بدليله والاستمرارية: قراءةٌ وإسنادُ دليلٍ وسحبُه ونتيجةُ تمرين
    Route::get('ops/compliance', [Duties::class, 'compliance'])->name('mobile.ops.compliance');
    Route::get('ops/compliance/filings', [Duties::class, 'filings'])->name('mobile.ops.compliance.filings');
    Route::get('ops/compliance/risks', [Duties::class, 'risks'])->name('mobile.ops.compliance.risks');
    Route::get('ops/compliance/{module}/{id}', [Duties::class, 'record'])->name('mobile.ops.compliance.record');
    Route::post('ops/compliance/{module}/{id}/evidence', [Duties::class, 'evidence'])->name('mobile.ops.compliance.evidence');
    Route::post('ops/compliance/{module}/{id}/evidence/link', [Duties::class, 'evidenceLink'])->name('mobile.ops.compliance.evidence_link');
    Route::post('ops/compliance/{module}/{id}/evidence/{evidence}/withdraw', [Duties::class, 'evidenceWithdraw'])->name('mobile.ops.compliance.evidence_withdraw');
    Route::get('ops/continuity', [Duties::class, 'continuity'])->name('mobile.ops.continuity');
    Route::get('ops/continuity/{id}', [Duties::class, 'planShow'])->name('mobile.ops.continuity.show');
    Route::post('ops/continuity/{id}/exercises', [Duties::class, 'exercise'])->name('mobile.ops.continuity.exercise');
    Route::post('ops/{what}/followup', [Duties::class, 'followUp'])->whereIn('what', ['compliance', 'continuity'])->name('mobile.ops.duties.followup');
    Route::post('ops/{what}/followup/reject', [Duties::class, 'followUpReject'])->whereIn('what', ['compliance', 'continuity'])->name('mobile.ops.duties.followup_reject');
    // الملفُّ القانوني: الكيانُ وحقائقُه ومن يصل إليه، وما فوق حقول القضية والمحضر والمراسلة، وسريةُ الورقة
    Route::prefix('ops/law')->name('mobile.ops.law')->whereUuid('id')->group(function () {
        Route::get('/', [Law::class, 'overview']);
        Route::get('entities/new', [Law::class, 'fresh'])->name('.new');
        Route::post('entities', [Law::class, 'start'])->name('.start');
        Route::get('entities/{id}', [Law::class, 'entity'])->name('.entity');
        Route::post('entities/{id}', [Law::class, 'act'])->name('.act');
        Route::get('entities/{id}/rules', [Law::class, 'verdicts'])->name('.rules');
        Route::get('changes', [Law::class, 'changes'])->name('.changes');
        Route::get('entities/{id}/edit', [Law::class, 'identity'])->name('.edit');
        Route::get('entities/{id}/access', [Law::class, 'accessTo'])->name('.access');
        Route::get('companies/{id}', [Law::class, 'company'])->name('.company');
        Route::whereIn('of', ['entities', 'companies'])->group(function () {
            Route::get('{of}/{id}/log', [Law::class, 'log'])->name('.log');
            Route::get('{of}/{id}/fact', [Law::class, 'factForm'])->name('.fact');
            Route::post('{of}/{id}/fact', [Law::class, 'fact'])->name('.fact.save');
        });
        Route::get('cases/{id}', [Law::class, 'lawsuit'])->name('.case');
        Route::post('cases/{id}/cost', [Law::class, 'cost'])->name('.case.cost');
        Route::get('acts/{id}', [Law::class, 'minute'])->name('.minute');
        Route::post('acts/{id}', [Law::class, 'decide'])->name('.minute.act');
        Route::get('letters/{id}', [Law::class, 'letter'])->name('.letter');
        Route::get('papers/{of}/{id}', [Law::class, 'paper'])->whereIn('of', ['document', 'attachment'])->name('.paper');
        Route::post('papers/{of}/{id}', [Law::class, 'hold'])->whereIn('of', ['document', 'attachment'])->name('.paper.act');
    });
    // الموظفون الرقميون: قراءةٌ وإيقافٌ، والعملُ (إسنادٌ وسحبٌ وقبولٌ وإعادة)، واعتمادُ الشروط
    Route::get('ops/workforce', [Workforce::class, 'overview'])->name('mobile.ops.workforce');
    Route::get('ops/workforce/day', [Workforce::class, 'day'])->name('mobile.ops.workforce.day');
    Route::get('ops/workforce/learning', [Workforce::class, 'learning'])->name('mobile.ops.workforce.learning');
    Route::post('ops/workforce/plans', [Workforce::class, 'planAsk'])->name('mobile.ops.workforce.plans.ask');
    Route::get('ops/workforce/plans/{plan}', [Workforce::class, 'plan'])->name('mobile.ops.workforce.plans.show');
    Route::post('ops/workforce/plans/{plan}/{do}', [Workforce::class, 'planDo'])->where('do', 'playbook|model|give|drop')->name('mobile.ops.workforce.plans.do');
    Route::get('ops/workforce/tasks/{task}', [Workforce::class, 'task'])->name('mobile.ops.workforce.task');
    Route::get('ops/workforce/voices/{module}/{record}', [Workforce::class, 'voices'])->where('module', 'decisions|meetings')->name('mobile.ops.workforce.voices');
    Route::post('ops/workforce/voices/{module}/{record}', [Workforce::class, 'voicesAsk'])->where('module', 'decisions|meetings')->name('mobile.ops.workforce.voices.ask');
    Route::post('ops/workforce/voices/{voice}/adopt', [Workforce::class, 'voiceAdopt'])->name('mobile.ops.workforce.voices.adopt');
    Route::post('ops/workforce/{deployment}/mandate/withdraw', [Workforce::class, 'mandateWithdraw'])->name('mobile.ops.workforce.mandate_withdraw');
    Route::post('ops/workforce/holds', [Workforce::class, 'hold'])->name('mobile.ops.workforce.hold');
    Route::post('ops/workforce/holds/{hold}/lift', [Workforce::class, 'lift'])->name('mobile.ops.workforce.lift');
    Route::post('ops/workforce/runs/{run}/accept', [Workforce::class, 'accept'])->name('mobile.ops.workforce.accept');
    Route::post('ops/workforce/runs/{run}/return', [Workforce::class, 'giveBack'])->name('mobile.ops.workforce.return');
    Route::post('ops/workforce/runs/{run}/review', [Workforce::class, 'review'])->name('mobile.ops.workforce.review');
    Route::post('ops/workforce/runs/{run}/again', [Workforce::class, 'again'])->name('mobile.ops.workforce.again');
    Route::post('ops/workforce/runs/{run}/followup', [Workforce::class, 'followUp'])->name('mobile.ops.workforce.followup');
    Route::post('ops/workforce/runs/{run}/followup/reject', [Workforce::class, 'followUpReject'])->name('mobile.ops.workforce.followup_reject');
    Route::post('ops/workforce/tasks/{task}/take', [Workforce::class, 'take'])->name('mobile.ops.workforce.take');
    Route::get('ops/workforce/{deployment}', [Workforce::class, 'employee'])->name('mobile.ops.workforce.show');
    Route::post('ops/workforce/{deployment}/tasks', [Workforce::class, 'give'])->name('mobile.ops.workforce.give');
    Route::post('ops/workforce/{deployment}/terms/{terms_id}', [Workforce::class, 'terms'])->name('mobile.ops.workforce.terms');
    // الخطةُ الاستراتيجية: أين نحن منها ونسخُها وفروقُها، وتسجيلُ مراجعة. الكتابةُ والاعتمادُ في الويب
    Route::get('ops/plans', [Strategy::class, 'plans'])->name('mobile.ops.plans.index');
    Route::get('ops/plans/{id}', [Strategy::class, 'plan'])->name('mobile.ops.plans.show');
    Route::get('ops/plans/{id}/reviews/{rid}', [Strategy::class, 'review'])->name('mobile.ops.plans.review');
    Route::get('ops/plans/{id}/versions/{number}', [Strategy::class, 'version'])->name('mobile.ops.plans.version');
    Route::get('ops/plans/{id}/difference', [Strategy::class, 'difference'])->name('mobile.ops.plans.difference');
    Route::post('ops/plans/{id}/reviews', [Strategy::class, 'take'])->name('mobile.ops.plans.take');

    // السوقُ والحضورُ وقيمةُ التحسينات وأين يقف العمل: بابُ شاشاتها (`SectionAccess`)، وما عدا أفعالِها الأربعة يُكتب في الويب
    Route::get('ops/strategy/market', [Market::class, 'market'])->name('mobile.ops.strategy.market');
    Route::get('ops/strategy/market/rivals/{id}', [Market::class, 'rival'])->name('mobile.ops.strategy.rival');
    Route::post('ops/strategy/market/items/{id}/prices', [Market::class, 'price'])->name('mobile.ops.strategy.price');
    Route::get('ops/strategy/market/pages', [Market::class, 'pages'])->name('mobile.ops.strategy.pages');
    Route::post('ops/strategy/market/pages/{id}/read', [Market::class, 'pageRead'])->name('mobile.ops.strategy.page_read');
    Route::get('ops/strategy/markets', [Market::class, 'markets'])->name('mobile.ops.strategy.markets');
    Route::get('ops/strategy/markets/{id}', [Market::class, 'entry'])->name('mobile.ops.strategy.entry');
    Route::post('ops/strategy/markets/{id}/decision', [Market::class, 'decide'])->name('mobile.ops.strategy.decide');
    Route::get('ops/strategy/presence', [Presence::class, 'presence'])->name('mobile.ops.strategy.presence');
    Route::get('ops/strategy/value', [Worth::class, 'improvements'])->name('mobile.ops.strategy.value');
    Route::get('ops/strategy/value/{id}', [Worth::class, 'improvement'])->name('mobile.ops.strategy.improvement');
    Route::post('ops/strategy/value/{id}/attest', [Worth::class, 'attest'])->name('mobile.ops.strategy.attest');
    Route::get('ops/strategy/processes', [Worth::class, 'processes'])->name('mobile.ops.strategy.processes');
    Route::get('ops/strategy/processes/{module}', [Worth::class, 'flow'])->name('mobile.ops.strategy.process');

    Route::get('ops/integrations', [Ops::class, 'integrations'])->name('mobile.ops.integrations');
    // الموصلات: حالُ ما يُقرأ من مصادر الشركات، قراءةً. ربطُ حسابٍ ومفتاحُه وإسنادُه على الويب
    Route::get('ops/connect', [Connect::class, 'connected'])->name('mobile.ops.connect');
    Route::get('ops/connect/catalogue', [Connect::class, 'catalogue'])->name('mobile.ops.connect.catalogue');
    Route::get('ops/connect/accounts/{id}', [Connect::class, 'account'])->name('mobile.ops.connect.account');
    Route::get('ops/connect/sources/{id}', [Connect::class, 'source'])->name('mobile.ops.connect.source');

    // مركزُ الأمان — للمالك؛ رفعُ الفرملة خلف تصعيد الهويّة كنظيره الويبيّ
    Route::get('ops/security', [Ops::class, 'security'])->name('mobile.ops.security');
    Route::put('ops/security/freeze/{key}', [Ops::class, 'freeze'])->name('mobile.ops.security.freeze');
    Route::delete('ops/security/sessions/{id}', [Ops::class, 'revokeSession'])->name('mobile.ops.security.revoke_session');

    // لوحةُ الشركات جنباً إلى جنب (كلوحة CEO)، وقضيةُ القرار: قراءة
    Route::get('ops/companies', [Decisions::class, 'companies'])->name('mobile.ops.companies');
    Route::get('ops/decisions', [Decisions::class, 'decisions'])->name('mobile.ops.decisions');
    Route::get('ops/decisions/{id}', [Decisions::class, 'decision'])->whereUuid('id')->name('mobile.ops.decisions.show');
