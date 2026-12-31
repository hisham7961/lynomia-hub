<?php

/** سجلُّ الوحدات — «letters»: كتبُ الجهات الرسمية إلينا وكتبُنا إليها. ما لا يصحّ فيها في `App\Support\Law\LetterRules` */

return [
    'key' => 'letters',
    'table' => 'legal_letters',
    'model' => 'LegalLetter',
    'label' => 'المراسلات الرسمية',
    'feature' => 'law.entities',   // مطفأةٌ للشركة = لا وحدةَ ولا سجلّ (ModuleGate)
    'whole' => true,   // كتابُ الجهة عن الشركة كلِّها أو عن قضية: كالقضايا
    'display' => 'title',
    'status' => 'status',
    'columns' => ['title', 'direction', 'authority', 'companyId', 'replyBy', 'status'],
    'fields' => [
        ['key' => 'title', 'col' => 'title', 'label' => 'موضوع المراسلة', 'type' => 'text', 'required' => true],
        ['key' => 'companyId', 'col' => 'company_id', 'label' => 'الشركة', 'type' => 'ref', 'ref' => 'companies', 'required' => true],
        ['key' => 'direction', 'col' => 'direction', 'label' => 'واردة أم صادرة', 'type' => 'sel', 'required' => true, 'options' => ['واردة', 'صادرة']],
        ['key' => 'authority', 'col' => 'authority', 'label' => 'الجهة', 'type' => 'text', 'required' => true, 'hint' => 'من كتبت إلينا، أو من نكتب إليها.'],
        ['key' => 'kind', 'col' => 'kind', 'label' => 'النوع', 'type' => 'sel',
         'options' => ['ربط ضريبي', 'مطالبة رخصة أو تجديد', 'إشعار تفتيش', 'إشعار غرامة', 'طلب معلومات', 'استدعاء', 'موافقة', 'أخرى']],
        ['key' => 'status', 'col' => 'status', 'label' => 'الحالة', 'type' => 'sel', 'options' => ['مسودة', 'مرسلة', 'مستلمة', 'مغلقة'],
         'hint' => 'إن تركتها فارغة كُتبت «مستلمة» للواردة و«مسودة» للصادرة. والنظام لا يرسل شيئاً: «مرسلة» تعني أن أحدكم أرسلها.'],
        ['key' => 'refNo', 'col' => 'ref_no', 'label' => 'رقم الكتاب', 'type' => 'text'],
        ['key' => 'letterOn', 'col' => 'letter_on', 'label' => 'تاريخ الكتاب', 'type' => 'date'],
        ['key' => 'handedOn', 'col' => 'handed_on', 'label' => 'يوم وصوله أو إرساله', 'type' => 'date'],
        ['key' => 'proof', 'col' => 'proof', 'label' => 'ما يثبت وصوله أو إرساله', 'type' => 'text', 'hint' => 'رقم الإيصال أو القيد لدى الجهة، ومن سلّم أو استلم.'],
        ['key' => 'replyBy', 'col' => 'reply_by', 'label' => 'موعد الرد', 'type' => 'date', 'hint' => 'كما ذكره الكتاب. لا يحسبه النظام.'],
        ['key' => 'answersId', 'col' => 'answers_id', 'label' => 'رد على مراسلة', 'type' => 'ref', 'ref' => 'letters'],
        ['key' => 'caseId', 'col' => 'case_id', 'label' => 'القضية', 'type' => 'ref', 'ref' => 'cases'],
        ['key' => 'documentId', 'col' => 'document_id', 'label' => 'الكتاب في الملفات', 'type' => 'ref', 'ref' => 'files'],
        ['key' => 'ownerId', 'col' => 'owner_id', 'label' => 'من يتابعها عندنا', 'type' => 'ref', 'ref' => 'users'],
        ['key' => 'asks', 'col' => 'asks', 'label' => 'ما تطلبه', 'type' => 'ta'],
        ['key' => 'notes', 'col' => 'notes', 'label' => 'ملاحظات', 'type' => 'ta'],
        ['key' => 'tags', 'col' => 'tags', 'label' => 'وسوم', 'type' => 'tags'],
    ],
    'search' => ['title', 'authority', 'ref_no', 'asks', 'notes'],
];
