<?php

/**
 * **الأبوابُ التي تنفع فيها صلاحيةُ شركةٍ بعينها** (`App\Support\Access\CompanyAuthority`).
 *
 * من يملك فعلاً في شركةٍ دون أخرى لا يملكه إلا من بابٍ روجع هنا: يُعرف فيه السجلُّ المقصود، ولا يكتب على سجلٍّ
 * غيرِه إلا بنموذجه. وبابٌ ليس هنا يجيبه بدوره وحدَه: يُردّ كأنْ لا منحةَ له. فالبابُ الجديد مغلقٌ حتى يُراجَع.
 *
 *  · `[الوحدة، المعامل]`  المسارُ يسمّي سجلّاً: تُسأل شركتُه. و`null` الوحدةُ في المسار نفسِه (`{module}`)
 *  · `each`  لا سجلَّ في المسار (إضافة، جماعيّ، استيراد): يُسأل عند حفظ كلِّ سجل
 *  · `list`  صفحةٌ لا تكتب: يظهر فيها زرُّ الإضافة لمن له الإضافةُ في الشركة المختارة
 *
 * والمفتاحُ اسمُ المسار، أو `METHOD uri` لما لا اسمَ له.
 */
return [
    'doors' => [
        // محرّك الوحدات
        'm.index' => 'list', 'm.board' => 'list', 'm.create' => 'list', 'm.import' => 'list',
        'm.store' => 'each', 'm.bulk' => 'each', 'm.import.map' => 'each', 'm.import.run' => 'each',
        'm.show' => [null, 'id'], 'm.edit' => [null, 'id'], 'm.update' => [null, 'id'], 'm.destroy' => [null, 'id'],
        'm.restore' => [null, 'id'], 'm.status' => [null, 'id'], 'm.version.restore' => [null, 'id'], 'acks.remind' => [null, 'id'], 'monitor.check' => [null, 'id'],

        // الواجهةُ البرمجية: المسارُ نفسُه بلا اسم
        'GET api/v1/{module}' => 'list', 'POST api/v1/{module}' => 'each',
        'GET api/v1/{module}/{id}' => [null, 'id'], 'PUT api/v1/{module}/{id}' => [null, 'id'],
        'PATCH api/v1/{module}/{id}' => [null, 'id'], 'DELETE api/v1/{module}/{id}' => [null, 'id'],

        // الجوال
        'mobile.resource.index' => 'list', 'mobile.resource.store' => 'each',
        'mobile.resource.show' => [null, 'id'], 'mobile.resource.update' => [null, 'id'], 'mobile.resource.patch' => [null, 'id'],
        'mobile.resource.destroy' => [null, 'id'], 'mobile.resource.actions' => [null, 'id'], 'mobile.resource.run_action' => [null, 'id'],

        // المال: بنكُ الدفعة يُسأل عنه وحدَه (`FinPayment::guardBankPosting`)
        'fin.act' => ['fin', 'id'], 'mobile.fin.pay' => ['fin', 'id'], 'mobile.fin.pay_options' => ['fin', 'id'],
        'purchases.act' => ['purchases', 'id'], 'mobile.purchases.receive' => ['purchases', 'id'],
        'payroll.act' => ['payroll', 'id'], 'stockmv.act' => ['stockmv', 'id'],
        'entries.line' => ['entries', 'id'], 'entries.line.drop' => ['entries', 'id'], 'entries.post' => ['entries', 'id'],

        // العروضُ والعقودُ والقرارات
        'quotes.act' => ['quotes', 'id'], 'mobile.quotes.send' => ['quotes', 'id'], 'mobile.quotes.accept' => ['quotes', 'id'],
        'quotes.line.store' => ['quotes', 'id'], 'quotes.line.toggle' => ['quotes', 'id'], 'quotes.line.destroy' => ['quotes', 'id'],
        'quotes.ms.store' => ['quotes', 'id'], 'quotes.ms.destroy' => ['quotes', 'id'],
        'contract.renew' => ['contracts', 'id'], 'contract.amend' => ['contracts', 'id'], 'changeorders.apply' => ['changeorders', 'id'],
        'decisions.case' => ['decisions', 'id'], 'meetings.extract' => ['meetings', 'id'], 'incidents.link' => ['incidents', 'id'],

        // الملفُّ القانوني: إذنُه من الدور (`lawPrivate`) يُسأل مع كلِّ فعل. والورقةُ تسمّي سجلَّها فيسأله `Privilege`
        'law.case.cost' => ['cases', 'id'], 'law.minute' => ['acts', 'id'],
        'mobile.ops.law.case' => ['cases', 'id'], 'mobile.ops.law.case.cost' => ['cases', 'id'], 'mobile.ops.law.letter' => ['letters', 'id'],
        'mobile.ops.law.minute' => ['acts', 'id'], 'mobile.ops.law.minute.act' => ['acts', 'id'],

        // تقديماتُ سجلِّ الامتثال: تُسأل شركتُه هنا، وشركةُ التقديم في `FilingBook`
        'compliance.filing' => ['compliance', 'id'],

        // الناس: `hr:e` في شركةٍ تحسم إجازاتِها وتراجع تقاريرَها
        'recruit.hire' => ['recruit', 'id'], 'leaves.decide' => ['leaves', 'id'], 'mobile.leaves.decide' => ['leaves', 'id'], 'mobile.leaves.decision' => ['leaves', 'id'],
        'reports.review.act' => ['updates', 'id'], 'mobile.reports.review' => ['updates', 'id'],

        // الأصولُ والعهد والمحطات
        'custody.handover' => ['assets', 'id'], 'custody.recover' => ['assets', 'id'], 'custody.status' => ['assets', 'id'], 'custody.station' => ['assets', 'id'],
        'custody.specs' => ['assets', 'id'], 'custody.permit' => ['assets', 'id'], 'custody.permit.cancel' => ['assets', 'id'], 'custody.permit.return' => ['assets', 'id'],
        'mobile.custody.abilities' => ['assets', 'id'], 'mobile.custody.handover' => ['assets', 'id'], 'mobile.custody.recover' => ['assets', 'id'],
        'stations.assign' => ['stations', 'id'], 'stations.vacate' => ['stations', 'id'],
    ],
];
