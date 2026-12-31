<?php

/** سجلُّ الوحدات — «cases»: القضايا والنزاعات. ما لا يصحّ فيها في `App\Support\Law\CaseRules` */

return [
    'key' => 'cases',
    'table' => 'legal_cases',
    'model' => 'LegalCase',
    'label' => 'القضايا والنزاعات',
    'feature' => 'law.entities',   // مطفأةٌ للشركة = لا وحدةَ ولا سجلّ (ModuleGate)
    'whole' => true,   // قد يكون الخصمُ عميلَ غيره أو شريكاً، ولا عمودَ يُضيَّق به: ليست لمن قُيِّد بمشاريع أو عملاء (ModuleGate)
    'display' => 'title',
    'status' => 'status',
    'requires' => [
        'مقيدة' => ['fields' => ['filedOn'], 'why' => 'القضيةُ المقيَّدةُ لها يومُ قيد'],
        'صدر الحكم' => ['fields' => ['decidedOn', 'outcome', 'decision'], 'why' => 'الحكمُ له يومٌ ونتيجةٌ ونصّ'],
    ],
    'columns' => ['title', 'kind', 'companyId', 'opponent', 'nextHearing', 'status'],
    'fields' => [
        ['key' => 'title', 'col' => 'title', 'label' => 'عنوان القضية', 'type' => 'text', 'required' => true],
        ['key' => 'companyId', 'col' => 'company_id', 'label' => 'الشركة', 'type' => 'ref', 'ref' => 'companies', 'required' => true],
        ['key' => 'kind', 'col' => 'kind', 'label' => 'النوع', 'type' => 'sel', 'required' => true,
         'options' => ['مخالفة', 'نزاع', 'مطالبة', 'اعتراض', 'استئناف', 'دعوى']],
        ['key' => 'stance', 'col' => 'stance', 'label' => 'صفتنا فيها', 'type' => 'sel', 'options' => ['نحن من رفعها', 'مرفوعة علينا']],
        ['key' => 'opponent', 'col' => 'opponent', 'label' => 'الخصم', 'type' => 'text'],
        ['key' => 'forum', 'col' => 'forum', 'label' => 'أين تنظر', 'type' => 'sel', 'options' => ['محكمة', 'جهة حكومية', 'تحكيم', 'بين الطرفين']],
        ['key' => 'authority', 'col' => 'authority', 'label' => 'اسم المحكمة أو الجهة', 'type' => 'text'],
        ['key' => 'caseNo', 'col' => 'case_no', 'label' => 'رقم القضية', 'type' => 'text'],
        ['key' => 'aboutId', 'col' => 'about_id', 'label' => 'على أي قضية هذا الاعتراض أو الاستئناف', 'type' => 'ref', 'ref' => 'cases'],
        ['key' => 'lawyerId', 'col' => 'lawyer_id', 'label' => 'المحامي', 'type' => 'ref', 'ref' => 'suppliers', 'hint' => 'من سجل الموردين.'],
        ['key' => 'ownerId', 'col' => 'owner_id', 'label' => 'من يتابعها عندنا', 'type' => 'ref', 'ref' => 'users'],
        ['key' => 'claimed', 'col' => 'claimed', 'label' => 'المبلغ المطالب به', 'type' => 'num', 'money' => true, 'min' => 0],
        ['key' => 'currency', 'col' => 'currency', 'label' => 'عملة المبلغ', 'type' => 'sel', 'options' => ['د.ك', 'دولار', 'ريال', 'درهم', 'يورو', 'KWD']],
        ['key' => 'status', 'col' => 'status', 'label' => 'الحالة', 'type' => 'sel', 'required' => true,
         'options' => ['قيد الإعداد', 'مقيدة', 'قيد النظر', 'تبادل المذكرات', 'بانتظار الحكم', 'صدر الحكم', 'انتهت بتسوية', 'مسحوبة', 'سقطت']],
        ['key' => 'filedOn', 'col' => 'filed_on', 'label' => 'يوم قيدها لدى الجهة', 'type' => 'date'],
        ['key' => 'nextHearing', 'col' => 'next_hearing', 'label' => 'الجلسة القادمة', 'type' => 'date'],
        ['key' => 'stepBy', 'col' => 'step_by', 'label' => 'مهلة الخطوة القادمة', 'type' => 'date', 'hint' => 'كما بلّغتك الجهة أو المحامي. لا يحسبها النظام.'],
        ['key' => 'decidedOn', 'col' => 'decided_on', 'label' => 'يوم الحكم أو التسوية', 'type' => 'date'],
        ['key' => 'outcome', 'col' => 'outcome', 'label' => 'النتيجة', 'type' => 'sel', 'options' => ['لنا', 'علينا', 'لنا في بعضه']],
        ['key' => 'decision', 'col' => 'decision', 'label' => 'نص الحكم أو التسوية', 'type' => 'ta'],
        ['key' => 'summary', 'col' => 'summary', 'label' => 'موضوعها', 'type' => 'ta'],
        ['key' => 'notes', 'col' => 'notes', 'label' => 'ملاحظات', 'type' => 'ta'],
        ['key' => 'tags', 'col' => 'tags', 'label' => 'وسوم', 'type' => 'tags'],
    ],
    'search' => ['title', 'case_no', 'opponent', 'authority', 'summary', 'notes'],
];
