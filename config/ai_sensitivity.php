<?php

/**
 * درجةُ كلِّ حقلٍ في كلِّ وحدة: ما الذي يجوز أن يخرج إلى أيِّ مزوّد. هذا هو المكانُ الوحيد، ويقرؤه
 * `App\Support\Ai\Privacy\Sensitivity`. رؤيةُ القارئ للحقل قرارٌ آخر (`hub_field_mode`) ولا يغني عن هذا.
 *
 *  public        منشورٌ خارج الشركة أصلاً.
 *  internal      أحوالُ الشركة وأرقامُها وأسماءُ ما تملكه، دون تسمية شخصٍ أو عميلٍ أو مورّد.
 *  confidential  العملاءُ والموردون والموظفون بأسمائهم، وما كتبه الناس، ومبالغُ السجلّات والعقود.
 *  restricted    ما يخصّ فرداً (هاتف، هوية، راتب، حضور، إجازة، تقييم)، وأرقامُ الحسابات، وكلُّ سرّ.
 *
 * حقلٌ أو وحدةٌ أو أداةٌ أو ميزةٌ ليست هنا «مقيدة». و`AiSensitivityMapTest` يسمّي الناقصَ عند إضافة جديد.
 */
return [

    /*
     * أدنى ما تحمله كلُّ ميزة، باسمها في سجلّ الاستهلاك. وما يحمل أكثرَ من درجة ميزته في نداءٍ بعينه يعلنها
     * (`GovernedCompletion::carrying`): «اسأل Hub» والموظفُ الرقميُّ بما قرآه، والمسودةُ بحقول سجلّها، والموجزُ بإشاراته.
     */
    'features' => [
        'probe' => 'public',                    // جملةٌ ثابتةٌ من الشيفرة
        'ask' => 'confidential',                // سؤالٌ كتبه إنسانٌ وقد يسمّي أحداً
        'assist' => 'confidential',
        'brain' => 'confidential',
        'workforce' => 'confidential',
        'report_digest' => 'confidential',      // تقاريرُ الموظفين بنصّها، وأسماؤهم رموز
        'employee_performance' => 'restricted', // أداءُ شخص، ولو برمز
        'audit' => 'confidential',
        'dev' => 'confidential',                // أثرُ خطأٍ قد يحمل قيمةً من سجلّ
        'followup' => 'confidential',
        'exec_brief' => 'confidential',
        'request_estimate' => 'confidential',
        'kpi_insights' => 'internal',           // مؤشّراتٌ ومجاميع
        'understanding' => 'confidential',
        'strategy_draft' => 'confidential',
        'custody_insight' => 'confidential',
        'transcribe' => 'restricted',           // صوتٌ لا يُعرف ما فيه قبل أن يُسمع
        'benchmark' => 'public',                // شركةٌ مصنوعة، لا سجلَّ حقيقيّاً فيها
    ],

    // سجلاتٌ عن شخص: كلُّ جملةٍ تُقال عنها (إشارة، ملاحظة) مقيدةٌ، ولو كان اسمُه وحدَه سرياً
    'people' => 'hr leaves attend recruit hrlog skills',

    // قيمةُ حقلٍ تقول إنّ السجلَّ راتبُ أحدٍ أو إجازتُه: فهو كلُّه مقيد (اسمُه ومبلغُه وسببُه)، وكذلك العدُّ عنه باسمه
    'raises' => [
        'recur' => ['cat' => 'رواتب راتب أجور'],
        'fin' => ['cat' => 'رواتب راتب أجور'],
        'approvals' => ['type' => 'إجاز'],
    ],

    // حقولٌ سريةٌ قيمتُها رقمُ مستندٍ لا رقمُ شخص، فلا يُعدّ ما فيها هاتفاً مهما كان شكلُه
    'numbers' => 'no docNo doc_no invoiceNo refNo regNo taxNo odooId extId ref',

    'modules' => [
        // الشركات
        'companies' => [
            'public' => 'nameAr nameEn logo country website',
            'internal' => 'city type status founded activity currency tags',
            'confidential' => 'regNo taxNo social address notes',
            'restricted' => 'email phone owner partners',
        ],
        // المشاريع
        'projects' => [
            'public' => 'logo url prod brandColors brandFonts',
            'internal' => 'companyId type status priority progress startDate launchExp launchAct market countries currency tags',
            'confidential' => 'name clientId engagementId managerId members staging git desc budget cost revExp brandDesignerId notes',
        ],
        // التطبيقات
        'apps' => [
            'public' => 'name logo platform downloads rating reviews play appstore huawei published privacy terms delAcc countries',
            'internal' => 'projectId status ver build autoStore pkg bundle lastUp nextUp fw appleRev googleRev supEmail supPhone subTypes iap desc',
            'confidential' => 'devId api git firebase adminUrl testUrl gcloud appleDev playCon shots certs notes',
            'restricted' => 'keystore vaultId',
        ],
        // الكود المصدري
        'code' => [
            'internal' => 'ver projectId appId type status date branch commit tags',
            'confidential' => 'file repo notes',
        ],
        // المواقع
        'websites' => [
            'public' => 'name url prod',
            'internal' => 'domainId serverId projectId type status tech cms cloudflare gsc ga pixels ga4Id gtmId sitemap monitorOn sslExpiry lighthouse lastAudit supEmail lastUp',
            'confidential' => 'devId adminUrl staging host git dbName monitorUrl cfZone notes',
        ],
        // الدومينات
        'domains' => [
            'public' => 'name',
            'internal' => 'companyId projectId registrar regDate expiry autoRenew currency ns dns ssl sslExp alert',
            'confidential' => 'cost ownerId notes',
        ],
        // السيرفرات
        'servers' => [
            'internal' => 'name provider type projectId companyId stationId assetId os specs monitorOn region cores ramGb diskGb backupPolicy lastPatch expiry cycle currency status',
            'confidential' => 'ip hrId monitorUrl statusUrl cfZone costMonth panel cost ownerId notes',
            'restricted' => 'vaultId',
        ],
        // حسابات المنصات
        'accounts' => [
            'internal' => 'twoFA platform companyId projectId loginUrl country status verified created subExp',
            'confidential' => 'ownerId managerId cost att notes',
            'restricted' => 'vaultId email phone username pay',
        ],
        // البريد الإلكتروني
        'emails' => [
            'internal' => 'domainId type companyId projectId provider twoFA created status',
            'confidential' => 'ownerId notes',
            'restricted' => 'vaultId address recovery recPhone',
        ],
        // أرقام الهواتف
        'phones' => [
            'internal' => 'country carrier lineType planName planData planVoice planSms roaming billingCycle carrierId stationId companyId projectId usage sms wa expiry status activatedAt deactivatedAt',
            'confidential' => 'employeeId deviceId ownerId cost notes',
            'restricted' => 'number iccid imsi msisdn apn pin puk',
        ],
        // مزوّدو الاتصالات
        'carriers' => [
            'internal' => 'name companyId portalUrl supportPhone',
            'confidential' => 'notes',
            'restricted' => 'portalUsername portalPassword accountNo',
        ],
        // الخزنة الآمنة
        'vault' => [
            'internal' => 'companyId projectId appId serverId',
            'restricted' => 'title type username secret allowedIds url notes',
        ],
        // المهام
        'tasks' => [
            'internal' => 'projectId private featId priority status startDate due estH actH progress dept ticketId approval tags',
            'confidential' => 'title assigneeId parts lateReason att desc decisionId',
        ],
        // تحديثات العمل
        'updates' => [
            'internal' => 'workDate projectId taskId progress hours billable',
            'confidential' => 'clientId done doing problems needs next links att',
        ],
        // المشاكل والمخاطر
        'issues' => [
            'internal' => 'likelihood kind projectId appId siteId ticketId severity priority riskCat exposureCur exposureBasis reviewOn found due status closed',
            'confidential' => 'title affected att assigneeId exposure controls cause fix finalFix',
        ],
        // الملفات والمستندات
        'files' => [
            'internal' => 'cat legalCat brandKind folder taskId companyId projectId ver secrecy audience link issueDate expiry docStatus alert tags',
            'confidential' => 'name clientId att issuer docNo ownerId desc',
        ],
        // الاشتراكات والتجديدات
        'subs' => [
            'internal' => 'service companyId projectId type cycle start renew currency autoRenew status accUrl alerts',
            'confidential' => 'amount ownerId invoiceUrl att notes',
            'restricted' => 'pay card cardExp',
        ],
        // الاجتماعات
        'meetings' => [
            'internal' => 'status dt projectId companyId link repeat',
            'confidential' => 'title parts clientId agenda notes decs att',
        ],
        // سجل القرارات
        'decisions' => [
            'internal' => 'projectId due status date',
            'confidential' => 'title clientId execId meetingId ownerId reason parts att notes',
        ],
        // الموافقات
        'approvals' => [
            'internal' => 'status type currency due projectId appId',
            'confidential' => 'title amount reason att chain approverId details',
        ],
        // السوشال ميديا
        'social' => [
            'public' => 'platform handle url followers',
            'internal' => 'companyId projectId goal status tags',
            'confidential' => 'ownerId notes',
        ],
        // منشورات ومشاهدات
        'posts' => [
            'public' => 'url',
            'internal' => 'title socialId projectId type status pubAt designId views reach impr likes comments2 shares saves clicks tags',
            'confidential' => 'authorId spend notes',
        ],
        // المحاسبة والفواتير
        'fin' => [
            'internal' => 'serviceId kind projectId companyId date due currency state cat method bankId ccId tags',
            'confidential' => 'no partner clientId amount tax total paid ref odooId desc att',
        ],
        // دليل الحسابات
        'accounts2' => [
            'internal' => 'code name type sub projectId odooId',
            'confidential' => 'notes',
        ],
        // قيود اليومية
        'entries' => [
            'internal' => 'companyId date projectId state odooId',
            'confidential' => 'no desc ref finId',
        ],
        // ارتباطات العملاء
        'engagements' => [
            'internal' => 'type status start end renewal billing currency companyId tags',
            'confidential' => 'name clientId contractId amId pmId revenue budget scope clientNote notes',
        ],
        // مقدمو الرعاية الصحية
        'hcps' => [
            'internal' => 'title kind specialty class territoryId city status companyId tags',
            'confidential' => 'name facilityIds notes',
            'restricted' => 'phone email area',
        ],
        // المنشآت الصحية
        'facilities' => [
            'internal' => 'type territoryId city area lat lng radiusM status companyId tags',
            'confidential' => 'name address clientId notes',
            'restricted' => 'phone',
        ],
        // المناطق الميدانية
        'territories' => [
            'internal' => 'name code parentId kind status companyId tags',
            'confidential' => 'managerId notes',
        ],
        // إسناد المناطق
        'terrassigns' => [
            'internal' => 'territoryId role dateStart dateEnd status companyId',
            'confidential' => 'name empId notes',
        ],
        // الدورات والحملات
        'cycles' => [
            'internal' => 'name code type territoryId productIds dateStart dateEnd targetVisits frequency status companyId tags',
            'confidential' => 'notes',
        ],
        // الزيارات
        'visits' => [
            'internal' => 'cycleId kind status plannedDate visitAt productIds companyId tags',
            'confidential' => 'name hcpId facilityId empId objective discussion outcome nextAction samples clientId notes',
            'restricted' => 'geo',
        ],
        // العملاء (CRM)
        'clients' => [
            'internal' => 'lostReason country companyId source stage tags',
            'confidential' => 'competitorId name vip contact ownerId value prob services lastTouch nextStep nextDate notes',
            'restricted' => 'email phone',
        ],
        // الخدمات والمنتجات
        'services' => [
            'public' => 'name',
            'internal' => 'kind price cycle projectId serverId domainId sla ver brandId competitorIds ideaIds unit currency setupFee priceReview valueProp audience features deliverables requirements leadTime warranty docsUrl stage launchAt retireAt status desc',
            'confidential' => 'cost teamId ownerId minPrice',
        ],
        // العقود والالتزامات
        'contracts' => [
            'internal' => 'serviceId planId type companyId projectId currency start end renewal notice status alerts',
            'confidential' => 'title doc_no clientId engagementId party value ownerId obligations att notes',
        ],
        // القضايا والنزاعات. لا «داخليَّ» فيها: مجرَّدُ وجود النزاع سرّ. وما قد يحمل رأيَ المحامي أو ما اتُّفق عليه في تسويةٍ مقيد
        'cases' => [
            'confidential' => 'title companyId kind stance opponent forum authority caseNo aboutId lawyerId ownerId claimed currency status filedOn nextHearing stepBy decidedOn outcome tags',
            'restricted' => 'summary decision notes',
        ],
        // المحاضر الرسمية: عن الملّاك والمديرين ومالهم، ولا يقرؤها إلا من يحمل إذنَ الخاصّ، فلا تخرج إلى مزوّد
        'acts' => [
            'restricted' => 'title companyId kind status body minuteNo decidedOn effectiveOn attended resolution documentId meetingId decisionId amount currency notes tags',
        ],
        // المراسلات الرسمية
        'letters' => [
            'confidential' => 'title companyId direction authority kind status refNo letterOn handedOn proof replyBy answersId caseId documentId ownerId asks tags',
            'restricted' => 'notes',
        ],
        // سجل المنتجات
        'products' => [
            'internal' => 'code name brand manufacturer model type barcode mpn origin companyId descr status tags',
            'confidential' => 'supplierId notes',
        ],
        // الأصول والعهد
        'assets' => [
            'internal' => 'code tag serial type owner productId companyId stationId loc buyDate warranty status maint life disposal',
            'confidential' => 'name clientId holderId vendor price parts notes',
        ],
        // المحطات
        'stations' => [
            'internal' => 'code facility floor zone room desk type dept companyId projectId status',
            'confidential' => 'currentEmployeeId',
        ],
        // النقاط الطرفية
        'endpoints' => [
            'internal' => 'os companyId assetId stationId status lastHeartbeatAt',
            'confidential' => 'hostname employeeId pubkeyFp',
            'restricted' => 'deviceUuid',
        ],
        // سجل الصيانة
        'assetlog' => [
            'internal' => 'companyId assetId kind date part next status',
            'confidential' => 'title byId vendor cost notes',
        ],
        // المخزون
        'stock' => [
            'internal' => 'name sku barcode wh qty reorder unit cartonQty batch prod expiry companyId status',
            'confidential' => 'cost price notes',
        ],
        // ملفات الموظفين
        'hr' => [
            'internal' => 'companyId',
            'confidential' => 'name userId dept title fieldRole managerId',
            'restricted' => 'email phone nationality civilId iban emergency hired contract salary allow iqama iqamaExp passport passExp leaveBal status perf assetIds endDate notes att',
        ],
        // الإجازات والطلبات
        'leaves' => [
            'internal' => 'companyId',
            'restricted' => 'empId type from to days reason status mgrId note',
        ],
        // البنوك والصناديق
        'banks' => [
            'internal' => 'name kind bank currency companyId accId status',
            'confidential' => 'balance minBal notes',
            'restricted' => 'iban',
        ],
        // الأهداف والنتائج (OKR)
        'okrs' => [
            'internal' => 'title level companyId projectId period start due progress status desc',
            'confidential' => 'ownerId',
        ],
        // النتائج الرئيسية (KR)
        'krs' => [
            'internal' => 'title objectiveId source srcModule srcCol srcStatus srcMetric kpiId startValue targetValue currentValue unit weight companyId projectId status notes',
            'confidential' => 'srcRecord',
        ],
        // قاعدة المعرفة والسياسات
        'kb' => [
            'internal' => 'title cat companyId ver mustRead status endsOn body tags',
            'confidential' => 'ownerId att',
        ],
        // الأتمتة (مؤرشفة — انظر مسارات العمل)
        'autos' => [
            'internal' => 'name trigger act1 act2 act3 status',
            'confidential' => 'assigneeId notes',
        ],
        // قواعد البيانات
        'dbs' => [
            'internal' => 'name engine projectId serverId size backup lastBk env status',
            'confidential' => 'host port dbUser notes',
            'restricted' => 'vaultId',
        ],
        // التكاملات و APIs
        'apis' => [
            'internal' => 'name kind projectId appId provider docs authType env quota expiry status',
            'confidential' => 'baseUrl ownerId cost notes',
            'restricted' => 'vaultId',
        ],
        // عروض الأسعار
        'quotes' => [
            'internal' => 'serviceId qtype projectId companyId date valid currency status billing isTemplate',
            'confidential' => 'no title clientId items amount tax total ownerId amId pmId engagementId discount cost execSummary objective scope assumptions exclusions terms att',
        ],
        // أوامر التغيير
        'changeorders' => [
            'internal' => 'projectId timelineDays currency companyId status',
            'confidential' => 'no title clientId quoteId engagementId description reason valueDelta costDelta ownerId',
        ],
        // الميزانيات
        'budgets' => [
            'internal' => 'scope companyId projectId ccId dept cat period from to currency alertPct status',
            'confidential' => 'name amount notes',
        ],
        // مراكز التكلفة
        'costc' => [
            'internal' => 'code name kind companyId status',
            'confidential' => 'managerId notes',
        ],
        // المصروفات المتكررة
        'recur' => [
            'internal' => 'kind currency cycle next projectId companyId ccId cat method autoPost status',
            'confidential' => 'name partner amount notes',
        ],
        // حركات المخزون
        'stockmv' => [
            'internal' => 'companyId no kind itemId qty fromWh toWh date ref status',
            'confidential' => 'byId partner notes',
        ],
        // الحضور والانصراف
        'attend' => [
            'internal' => 'companyId',
            'restricted' => 'empId mode clientId projectId date in out overnight hours status notes',
        ],
        // مسيّرات الرواتب
        'payroll' => [
            'internal' => 'month companyId currency status payDate',
            'confidential' => 'name total notes',
        ],
        // التوظيف
        'recruit' => [
            'internal' => 'companyId dept',
            'restricted' => 'name job email phone source stage expect rating interviewer nextDate cv notes',
        ],
        // سجلات الموظفين
        'hrlog' => [
            'internal' => 'companyId',
            'restricted' => 'empId title kind date expiry byId provider score cost status desc att',
        ],
        // قواعد التنبيه
        'rules' => [
            'internal' => 'name mod field op msg chan every status severity domain source windowMin cooldownMin autoIncident',
            'confidential' => 'val toId notes',
        ],
        // خطة العمل والمزايا
        'feats' => [
            'internal' => 'type projectId requestId start due weight status progress test testNote',
            'confidential' => 'title assigneeId desc',
        ],
        // التصاميم
        'designs' => [
            'internal' => 'projectId type status priority due refLink art',
            'confidential' => 'title assigneeId brief notes',
        ],
        // تذاكر العملاء
        'tickets' => [
            'internal' => 'projectId appId channel cat priority status tags',
            'confidential' => 'clientId subject body customer assigneeId extId notes',
            'restricted' => 'email phone',
        ],
        // المستخدمون
        'users' => [
            'internal' => 'roleId status',
            'confidential' => 'name title expiry',
            'restricted' => 'email phone allowedIp',
        ],
        // الموردون
        'suppliers' => [
            'internal' => 'country cat companyId rating tags',
            'confidential' => 'name contact terms notes',
            'restricted' => 'email phone iban',
        ],
        // المشتريات
        'purchases' => [
            'internal' => 'receivedAt projectId companyId date due currency status payState billable tags',
            'confidential' => 'no supplierId items amount clientId markup charge invoiceNo att notes',
        ],
        // التغييرات التقنية
        'changes' => [
            'internal' => 'target serverId appId domainId projectId taskId risk window doneAt status result tags',
            'confidential' => 'title plan rollback ownerId affected att notes',
        ],
        // المهارات والشهادات
        'skills' => [
            'internal' => 'companyId cat',
            'confidential' => 'name',
            'restricted' => 'empId level reqLevel gap cert certBody certDate certExp trainPlan reviewAt att status notes tags',
        ],
        // السياسات والإقرارات
        'policies' => [
            'internal' => 'companyId title cat ver body effDate reviewDate endsOn ackRequired roles status tags',
            'confidential' => 'ownerId att notes',
        ],
        // التزامات العقود
        'obligations' => [
            'internal' => 'due everyMonths currency companyId projectId status tags',
            'confidential' => 'title contractId source amount ownerId notes',
        ],
        // سجل الامتثال
        'compliance' => [
            'internal' => 'title kind authority companyId due everyMonths renewedAt source req status tags',
            'confidential' => 'refNo fee ownerId att notes',
        ],
        // مركز الابتكار
        'ideas' => [
            'internal' => 'cat impact confidence ease projectId serviceId status tags',
            'confidential' => 'title problem idea byId notes',
        ],
        // إقرارات السياسات
        'policyacks' => [
            'internal' => 'companyId policyId ver status',
            'confidential' => 'title userId ackAt notes',
            'restricted' => 'ip device',
        ],
        // إدارة الحوادث التقنية
        'incidents' => [
            'internal' => 'severity status startedAt detectedAt resolvedAt downtimeMin appId serverId projectId postmortem reviewDate tags',
            'confidential' => 'title affected clientsHit leadId parts steps rootCause lessons prevention att notes',
        ],
        // سجل النشر والإصدارات
        'deploys' => [
            'internal' => 'ver appId projectId env deployedAt commit migrations tests status rollbackable durationMin changeId releaseId incidentId tags',
            'confidential' => 'byId changesLog att notes',
        ],
        // اختبار استعادة النسخ
        'restores' => [
            'internal' => 'dbId nextTest title testDate serverId backupName backupDate sizeMb durationMin status encrypted offsite tags',
            'confidential' => 'byId missing offsiteLoc fix att notes',
        ],
        // الطلبات الواردة
        'requests' => [
            'internal' => 'reqType dept prioReq prioFinal estDays decision projectId taskId reqDate needBy status tags',
            'confidential' => 'title requesterId description justification estCost reviewerId reviewNotes rejectReason att',
        ],
        // سجل الاعتماديات
        'deps' => [
            'internal' => 'srcType projectId appId serverId depType depName apiId criticality rtoHours reviewedAt status tags',
            'confidential' => 'title supplierId empId impact fallback notes',
        ],
        // المنافسون
        'competitors' => [
            'public' => 'name website market products pricing highlights social instagram tiktok x linkedin youtube facebook snapchat followers priceFrom priceTo currency billing freeTier trialDays play appstore appDownloads appRating hq founded size funding positioning',
            'internal' => 'strengths weaknesses comparison serviceId threat lastSeen sources nextReview reviewCycle status tags',
            'confidential' => 'ourEdge theirEdge notes',
        ],
        // العلامات التجارية
        'brands' => [
            'public' => 'name nameEn slogan logo colors fonts website',
            'internal' => 'companyId projectId desc tone social services guidelines tmStatus tmNo tmClasses tmCountries tmOffice tmFiledAt tmRegAt tmExpiry domains socialIds appIds status tags',
            'confidential' => 'ownerId kit tmAgent notes',
        ],
        // مركز الإعلام
        'media' => [
            'public' => 'title type outlet date url lang',
            'internal' => 'brandId companyId summary reach impact status tags',
            'confidential' => 'speakerId att notes',
        ],
        // الملكية الفكرية
        'ip' => [
            'internal' => 'title type companyId regNo authority country regDate expiry autoRenew projectId descr currency status',
            'confidential' => 'authorId cost att notes',
        ],
        // الأحداث والمعارض
        'events' => [
            'public' => 'title type venue dateStart dateEnd',
            'internal' => 'companyId brandId currency goals leads status tags',
            'confidential' => 'ownerId team budget actualCost results roi att',
        ],
        // الباقات والتسعير
        'plans' => [
            'public' => 'name',
            'internal' => 'serviceId price currency cycle market limits features freeTier addons effectiveFrom prevPrice priceChangedAt status',
            'confidential' => 'discounts unitCost',
        ],
    ],

    // ما تعيده كلُّ أداةٍ في «اسأل Hub». وما يُقرأ من وحدةٍ بعينها (قائمة، سجلّ، بحث) تُحسب درجتُه من حقوله
    'tools' => [
        'hub_modules' => 'internal',
        'hub_count' => 'internal',
        'hub_report_compliance' => 'restricted',      // من سلّم تقريرَه ومن لم يسلّم، بالاسم
        'hub_books_profit' => 'internal',             // حساباتٌ ومجاميع
        'hub_stock_cover' => 'internal',              // أصنافٌ وكميّات
        'hub_sales_change' => 'confidential',         // قد يفصّل بالعميل
        'hub_books_debts' => 'confidential',
        'hub_customers_stopped' => 'confidential',
        'hub_data_quality' => 'internal',             // إلى متى اكتمل كلُّ مصدر
        'hub_sources_health' => 'confidential',       // أسماءُ حساباتٍ كما سمّاها المزوّدُ أو شخص، وقد تحمل اسمَ أحد
        'hub_stores_ordered' => 'confidential',       // مبالغُ كلِّ متجرٍ باسمه كما سمّاه المزوّدُ أو شخص
        'hub_source_cases' => 'confidential',         // أرقامُ طلباتٍ وتحويلاتٍ وما نقص من مالها
        'hub_office_knowledge' => 'internal',         // مقالاتُ قاعدة المعرفة بنصّها
        'hub_decision_case' => 'confidential',        // قضيةُ القرار: خياراتُها ودليلُها
        'hub_meeting' => 'confidential',              // جدولُ الاجتماع ومحضرُه
        'hub_file' => 'confidential',                 // كلامٌ كتبه الناس
        'hub_find_report' => 'internal',              // أسماءُ تقاريرَ بلا أرقام
        'hub_run_report' => 'confidential',           // قد تكون سطورُه عملاءَ بأسمائهم
        'hub_sales_forecast' => 'internal',           // مجاميع
        'hub_cash_ahead' => 'confidential',           // فيها مجموعُ الرواتب، وهو سريٌّ في وحدتها
        'hub_what_if' => 'confidential',              // تحمل النقدَ نفسَه
        'hub_plan_standing' => 'confidential',        // المسؤولُ بالاسم وسببٌ كتبه
        'hub_plan_late' => 'confidential',
        'hub_duties_late' => 'confidential',
        'hub_top_risks' => 'confidential',
        'hub_recovery_plans' => 'confidential',
        'hub_competitors' => 'confidential',          // ما نتفوّق به وما يتفوّقون به، كما كتبه الفريق
        'hub_rivals' => 'internal',                   // أسعارٌ معلنةٌ نقلها الفريق
        'hub_watched_pages' => 'internal',
        'hub_presence' => 'internal',
        'hub_opportunities' => 'confidential',        // أرقامُ جدوى قبل أن تُعلن
        'hub_plan_analysis' => 'confidential',        // ضعفُ الشركة كما كتبه الفريق
        'hub_company_facts' => 'internal',            // بلا الملاك والمديرين والحسابات: لا تُحمَّل أصلاً
        'hub_metric_guide' => 'internal',             // تعريفاتٌ بلا أرقام
        'hub_contract_terms' => 'confidential',       // مبالغُ العقود
        'hub_market_entry' => 'confidential',         // خطةُ دخولٍ وأسبابُ قرارها
        'hub_improvements' => 'confidential',         // قد يكون مقياسُه رقماً ماليّاً
        'hub_processes' => 'internal',
        'hub_source_check' => 'internal',             // رقمان لشهرٍ وفرقُهما
        'hub_closed_periods' => 'internal',
        'hub_exchange_rates' => 'internal',
        'hub_books_findings' => 'confidential',       // سببُ القرار كما كُتب، وقد يسمّي طرفاً
        'hub_law_entities' => 'confidential',         // ما ينقص الملفَّ العامّ، بلا الملاك والمديرين والحسابات
        'hub_law_verdicts' => 'confidential',         // وما يقوم على بيانٍ خاصٍّ لا يُقال حكمُه
        'hub_law_filings' => 'confidential',
        'hub_law_contracts' => 'confidential',        // الطرفُ الآخر باسمه، بلا نصِّ العقد
        'hub_law_changes' => 'internal',              // صفحاتٌ معلنةٌ تغيّرت، بلا نصِّها
        'hub_company_changes' => 'confidential',      // قد يسمّي عميلاً أو مورّداً وما دُفع له
    ],
];
