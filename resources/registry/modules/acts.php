<?php

/** سجلُّ الوحدات — «acts»: محاضرُ الشركاء والإدارة. ما لا يصحّ فيها في `App\Support\Law\ActRules`، واعتمادُها وإلغاؤها في `ActDesk` */

return [
    'key' => 'acts',
    'table' => 'legal_acts',
    'model' => 'GovernanceAct',
    'label' => 'المحاضر الرسمية',
    'feature' => 'law.entities',             // مطفأةٌ للشركة = لا وحدةَ ولا سجلّ (ModuleGate)
    'whole' => true,   // عن ملّاك الشركة ومالهم: ليست لمن قُيِّد بمشاريع أو عملاء، كملفِّ الكيان
    'also' => ['companies', 'lawPrivate'],   // عن الملاك والمديرين ومالهم: لا صلاحيةَ عليها بلا إذن الخاصّ (hub_can)
    'display' => 'title',
    'status' => 'status',
    'settled' => ['معتمد', 'ملغى'],          // لا يُعدّل بعدهما ولا يُحذف (RecordDesk)
    'columns' => ['title', 'kind', 'companyId', 'decidedOn', 'status'],
    'fields' => [
        ['key' => 'title', 'col' => 'title', 'label' => 'عنوان المحضر', 'type' => 'text', 'required' => true],
        ['key' => 'companyId', 'col' => 'company_id', 'label' => 'الشركة', 'type' => 'ref', 'ref' => 'companies', 'required' => true],
        ['key' => 'kind', 'col' => 'kind', 'label' => 'النوع', 'type' => 'sel', 'required' => true,
         'options' => ['اجتماع جمعية', 'اجتماع مجلس إدارة', 'قرار شركاء', 'تعيين مدير أو عزله', 'تغيير رأس المال', 'نقل حصص', 'توزيع أرباح', 'تعديل عقد التأسيس', 'حل وتصفية', 'أخرى']],
        // تكتبه صفحةُ المحضر بالاعتماد والإلغاء، لا نموذجٌ ولا سحبُ بطاقة (RecordDesk)
        ['key' => 'status', 'col' => 'status', 'label' => 'الحالة', 'type' => 'sel', 'options' => ['مسودة', 'معتمد', 'ملغى'], 'locked' => true],
        ['key' => 'body', 'col' => 'body', 'label' => 'من قرّر', 'type' => 'sel',
         'options' => ['الجمعية العامة العادية', 'الجمعية العامة غير العادية', 'مجلس الإدارة', 'الشركاء', 'المالك الوحيد', 'المدير', 'المصفّي', 'محكمة', 'جهة حكومية']],
        ['key' => 'minuteNo', 'col' => 'minute_no', 'label' => 'رقم المحضر', 'type' => 'text'],
        ['key' => 'decidedOn', 'col' => 'decided_on', 'label' => 'يوم القرار', 'type' => 'date', 'hint' => 'والأرباحُ تُقسم على ملّاك هذا اليوم.'],
        ['key' => 'effectiveOn', 'col' => 'effective_on', 'label' => 'يسري من', 'type' => 'date'],
        ['key' => 'attended', 'col' => 'attended', 'label' => 'من حضر', 'type' => 'ta'],
        ['key' => 'resolution', 'col' => 'resolution', 'label' => 'نص القرار', 'type' => 'ta'],
        ['key' => 'documentId', 'col' => 'document_id', 'label' => 'الورقة الموقعة', 'type' => 'ref', 'ref' => 'files', 'hint' => 'من الملفات والمستندات. لا يُعتمد المحضرُ بلا ورقته.'],
        ['key' => 'meetingId', 'col' => 'meeting_id', 'label' => 'الاجتماع', 'type' => 'ref', 'ref' => 'meetings'],
        ['key' => 'decisionId', 'col' => 'decision_id', 'label' => 'القرار في سجل القرارات', 'type' => 'ref', 'ref' => 'decisions'],
        ['key' => 'amount', 'col' => 'amount', 'label' => 'المبلغ الموزع', 'type' => 'num', 'money' => true, 'min' => 0, 'hint' => 'لتوزيع الأرباح وحدَه.'],
        ['key' => 'currency', 'col' => 'currency', 'label' => 'عملة المبلغ', 'type' => 'sel', 'options' => ['د.ك', 'دولار', 'ريال', 'درهم', 'يورو', 'KWD']],
        ['key' => 'notes', 'col' => 'notes', 'label' => 'ملاحظات', 'type' => 'ta'],
        ['key' => 'tags', 'col' => 'tags', 'label' => 'وسوم', 'type' => 'tags'],
    ],
    'search' => ['title', 'minute_no', 'resolution', 'attended', 'notes'],
];
