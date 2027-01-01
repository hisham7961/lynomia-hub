<?php

namespace Tests\Feature\Law;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * الأصل: premier-dash bcbd06372 backend/tests/Architecture/PapersAskedForByNumberTest.php
 *
 * عدُّ قرّاء الأوراق: من يقرأ جدولَ `documents` أو `attachments`، ومن يُخرج بايتاتِ ملفّ، ومن يقرأ جدولاً يُختار اسمُه وقتَ التشغيل.
 *
 * القراءةُ داخل `DocumentPolicy::known()` أو `outward()`، أو جدولٌ داخل `hub_scope()`، لا تُعلَن. وما سواها معلنٌ هنا بعدده وبما يسأله
 * أو لماذا لا يسأل: فيسقط هذا الاختبارُ حين يُضاف قارئٌ لا يسأل، ولا يُصلَح بزيادة رقمٍ قبل أن يُعرف ما يصل إليه من ورقةٍ سريةٍ مهنياً.
 * والمسحُ لفظيّ: يعدّ ما كُتب ولا يُثبت أن الجواب صحيح. ذاك في `PrivilegeDoorsTest` (من لا يعرف بها) و`PrivilegeExitsTest` (ما يخرج).
 */
class PaperReadersTest extends TestCase
{
    /** قارئُ `documents` أو `attachments` بلا `known`/`outward` حوله: [عددُ المواضع، ما يسأله أو لماذا لا يسأل] */
    private const PAPERS = [
        'app/Http/Controllers/Api/MobileDutiesController.php' => [1, 'أرقامٌ من `Proof::read`، وهو يسأل `filterListable` قبلها'],
        'app/Http/Controllers/Web/FileController.php' => [4, 'بالمسار: `Privilege::ofPath` قبل أيِّ جواب، ثم `DocumentPolicy::authorize`'],
        'app/Models/Document.php' => [1, 'يكتب بصمةَ ملفِّها في صفِّها'],
        'app/Support/Apps/CodeHub.php' => [1, '`DocumentPolicy::filterListable` على ما قرأ'],
        'app/Support/Collaboration/AttachmentService.php' => [2, 'رقمُ النسخة التالية، وصفٌّ جديد'],
        'app/Support/Documents/DocumentPolicy.php' => [5, 'القاعدةُ نفسُها'],
        'app/Support/Documents/Esign/EsignFinalizer.php' => [1, 'يكتب الموقَّع مرفقاً جديداً'],
        'app/Support/Documents/Privilege.php' => [14, 'الورقةُ برقمها داخل `hub_scope` لمن `opensPrivileged`، والوسمُ والرفعُ والأثرُ وطلباتُ الموافقة، والبحثُ بالمسار والبصمة'],
        'app/Support/Finance/QuoteAcceptance.php' => [1, 'يكتب قبولَ العرض مرفقاً جديداً'],
        'app/Support/Insights/Decisions/Evidence.php' => [1, '`DocumentPolicy::listable` قبل الاسم'],
        'app/Support/Insights/Duties/ContractDuties.php' => [2, 'مرفقٌ سُجّل مصدراً: يُسأل `listable` لمن يقرأ و`mayLeave` لمن يرسل'],
        'app/Support/Insights/Duties/Filings/FilingBook.php' => [2, '`filterListable` قبل اسم الورقة، وبصمتُها لما يُعتمد'],
        'app/Support/Insights/Duties/Filings/FilingDesk.php' => [1, 'الورقةُ المعلَّقةُ على التقديم: لا يعتمدها إلا من يفتحها (`listable`)، ولا يخرج اسمُها'],
        'app/Support/Insights/Duties/Filings/FilingPapers.php' => [1, 'ورقةُ تقديمٍ بمعرّفها ليُمحى ما استُخرج منها'],
        'app/Support/Insights/Duties/Proof.php' => [2, '`filterListable` لما يُعرض، وتكرارُ الملفِّ نفسِه على السجلّ نفسِه'],
        'app/Support/Law/Hands.php' => [1, 'أرقامُ من رفع ملفّاتِ الورقة الموقعة، ولا يخرج منها اسمُ ملفّ'],
        'app/Support/Law/ActDesk.php' => [2, 'بصمةُ ما يُعتمد، ويفتحها من يفتح ورقةَ المحضر (`opensPaper`)'],
        'app/Support/Mobile/MobilePlatform.php' => [1, 'عددُ ما لم يُفحص بعد'],
        'app/Support/Platform/Approvals/ApprovalContent.php' => [1, 'أرقامُ مرفقات الطلب وبصماتُها تُجمع في بصمته، ولا يخرج منها اسم'],
        'app/Support/Platform/Approvals/ApprovalLife.php' => [1, 'أفيه مرفقٌ بعد القرار؟ نعم أو لا'],
        'app/Support/Security/Scanning/FileScans.php' => [3, 'فحصُ الفيروسات: أعدادٌ وبايتاتٌ لا تخرج'],
        'app/Support/Workforce/Staff.php' => [1, 'داخل `hub_scope(files)`'],
    ];

    /** من يفتح بايتاتِ ملفٍّ محفوظٍ أو يردّ ملفّاً */
    private const BYTES = [
        'app/Http/Controllers/Api/EndpointProtocolController.php' => [1, 'حزمةُ وكيل الأجهزة، لا ورقةُ سجلّ'],
        'app/Http/Controllers/Api/MobileAskController.php' => [1, 'جوابُ «اسأل Hub» نصّاً، وأدواتُه في `AskTools`'],
        'app/Http/Controllers/Web/AskController.php' => [1, 'كذلك'],
        'app/Http/Controllers/Web/AttachmentController.php' => [2, 'الحزمة: `outward` على ما يدخلها'],
        'app/Http/Controllers/Web/ClientPortalController.php' => [2, 'ما في `ClientPortalData::document`، وقراءتُه `outward`'],
        'app/Http/Controllers/Web/DataRoomController.php' => [3, '`Privilege::heldContent` عند الرفع وعند الفتح'],
        'app/Http/Controllers/Web/EndpointReleaseController.php' => [1, 'حزمةُ وكيل الأجهزة'],
        'app/Http/Controllers/Web/FileController.php' => [3, '`Privilege::ofPath` ثم أثرُ الفتح ثم البايتات'],
        'app/Http/Controllers/Web/ReportCenterController.php' => [1, 'تقريرٌ حُفظ لصاحبه، وسطورُه من `ModuleController::leaving`'],
        'app/Http/Controllers/Web/ReportsController.php' => [2, 'تقاريرُ الدوام والتنفيذ، ولا ورقةَ فيها'],
        'app/Support/Ai/Sources/DocumentText.php' => [1, '`DocumentPolicy::mayLeave` أوّلاً'],
        'app/Support/Collaboration/AttachmentService.php' => [4, '`authorize` ثم أثرُ الفتح ثم البايتات'],
        'app/Support/Connect/Files/ForAWhile.php' => [2, 'كشفٌ رفعه صاحبُه يُختم ساعةً ثم يُمحى، ولا يصير مرفقَ سجلّ'],
        'app/Support/Documents/Privilege.php' => [1, 'بصمةُ الملفّ'],
        'app/Support/Documents/Sealing/Resealing.php' => [2, 'ختمُ الملفات على القرص'],
        'app/Support/Documents/Sealing/SealedDisk.php' => [1, 'كذلك'],
        'app/Support/Insights/Books/BooksExport.php' => [1, 'دفاترُ المال، ولا ورقةَ فيها'],
        'app/Support/Mobile/MessageAttachment.php' => [2, 'ملفُّ رسالةٍ لا مرفقُ سجلّ'],
        'app/Support/Platform/Modules/ModuleExport.php' => [1, 'ما يعطيه `ModuleController::leaving`، وهو `outward`'],
        'app/Support/Security/Scanning/FileScans.php' => [1, 'فحصُ الفيروسات'],
    ];

    private const SCOPED = 'يمرّ بـ`hub_scope` أو `hub_read` أو `findScoped` قبل أن يُعرض منه شيء';

    private const LEAVES = 'يخرج من النظام أو يُحفظ للجميع: `DocumentPolicy::outward` على الوثائق، ولو كان الطالبُ يقرؤها';

    private const NAMELESS = 'رقمٌ أو عددٌ أو عمودُ شركةٍ ومشروع، لا اسمَ ولا محتوى';

    private const OTHERS = 'جداولُ أو وحداتٌ مسمّاةٌ في الملفِّ نفسِه، وليست الوثائقَ ولا المرفقات';

    private const OWNER = 'شاشةٌ للمالك وحده، وهو يعرف بها';

    private const SYSTEM = 'نسخةٌ أو مزامنةٌ أو ترحيلٌ أو مفاتيح: لا قارئَ لها';

    /** قارئٌ يُختار جدولُه أو نموذجُه وقتَ التشغيل: ما الذي يمنعه أن يسمّي ورقةً سرية */
    private const ANY = [
        self::SCOPED => [
            'app/Http/Controllers/Api/MobileDutiesController.php' => 1, 'app/Http/Controllers/Api/MobileResourceController.php' => 1, 'app/Http/Controllers/Api/V1Controller.php' => 1,
            'app/Http/Controllers/Web/AckController.php' => 1, 'app/Http/Controllers/Web/AttachmentController.php' => 1, 'app/Http/Controllers/Web/ComplianceController.php' => 1,
            'app/Http/Controllers/Web/FileController.php' => 3, 'app/Http/Controllers/Web/ImportController.php' => 2, 'app/Http/Controllers/Web/ModuleController.php' => 1,
            'app/Http/Controllers/Web/MonitorController.php' => 1, 'app/Http/Controllers/Web/OdooController.php' => 1, 'app/Http/Controllers/Web/PolicyController.php' => 1,
            'app/Http/Controllers/Web/SearchController.php' => 3, 'app/Http/Controllers/Web/TechWorkspaceController.php' => 1, 'app/Http/Controllers/Web/TraceController.php' => 2,
            'app/Http/Controllers/Web/WorkspaceController.php' => 1, 'app/Support/Ai/Ask/AskTools.php' => 1, 'app/Support/Ai/Auditor/AuditorSignals.php' => 2,
            'app/Support/Ai/Proposals/ProposalService.php' => 3, 'app/Support/Collaboration/AttachmentService.php' => 3, 'app/Support/Collaboration/CommentService.php' => 2,
            'app/Support/Collaboration/NotificationInbox.php' => 1, 'app/Support/Insights/Decisions/Evidence.php' => 1, 'app/Support/Platform/ApprovalService.php' => 1,
            'app/Support/helpers.php' => 10, 'app/Support/Access/RecordReads.php' => 1, 'app/Support/Insights/Strategy/Flow/FlowBook.php' => 1, 'app/Support/Platform/Modules/ProjectLens.php' => 1,
            // سجلّاتُ المسار الذي يبدأ عمل موظفٍ رقمي: `hub_can` ثم `hub_scope` للشخص المسؤول، ولا يخرج إلا المعرّف
            'app/Support/Ai/Workforce/Heard.php' => 1,
        ],
        self::LEAVES => [
            'app/Support/Ai/Brain/Brain.php' => 2, 'app/Support/Insights/DataQuality.php' => 1, 'app/Support/Insights/ExpiryRadar.php' => 2, 'app/Support/Insights/KpiMath.php' => 2,
            // والثاني صفٌّ أعطى معرّفَه الأوّلُ (`matching`، وهو `outward`)، يُقرأ كاملاً ليسمعه المسار
            'app/Support/Ops/AlertEngine.php' => 2,
        ],
        self::NAMELESS => [
            // أوامرُ البيع والشراء وفواتيرُها وتسوياتُها من مرآة أودو (`MirrorScope`)، واسمُ الجدول من ثابتين: أعدادٌ وأيّامٌ لا ورقةَ فيها
            'app/Support/Insights/Strategy/Flow/OrderFlows.php' => 6,
            'app/Http/Controllers/Web/AuditController.php' => 2, 'app/Http/Controllers/Web/QualityController.php' => 1, 'app/Support/Apps/AppsProjects.php' => 1, 'app/Support/Collaboration/ChatCommands.php' => 3,
            'app/Support/Collaboration/CommentActions.php' => 2, 'app/Support/Documents/DocumentPolicy.php' => 1, 'app/Support/Documents/Privilege.php' => 1, 'app/Support/Insights/Duties/Proof.php' => 2,
            'app/Support/Insights/Ownership.php' => 1, 'app/Support/Insights/Strategy/PlanView.php' => 1, 'app/Support/Ops/Integrations.php' => 1, 'app/Support/Ops/Metrics.php' => 1, 'app/Support/Ops/Remediation.php' => 1,
            'app/Support/Ops/SysMonitor.php' => 2, 'app/Support/Platform/Modules/ModuleTenancy.php' => 2, 'app/Support/Platform/Modules/ModuleValidation.php' => 2, 'app/Support/Access/RecordLimits.php' => 1, 'app/Support/Platform/RecordCompany.php' => 9, 'app/Support/Platform/Modules/ModuleGate.php' => 1,
            'app/Models/Approval.php' => 1, 'app/Support/Ai/Ask/AskMemory.php' => 2, 'app/Support/Collaboration/HeldMessage.php' => 1, 'app/Support/Platform/Approvals/ApprovalContent.php' => 1, 'app/Support/Platform/Modules/VersionRestore.php' => 1,
            'app/Support/Security/PermissionInspector.php' => 1,
        ],
        self::OTHERS => [
            'app/Http/Controllers/Api/MobileContextController.php' => 1, 'app/Http/Controllers/Web/EsignController.php' => 5, 'app/Http/Controllers/Web/ReportController.php' => 1, 'app/Models/SignRequest.php' => 1,
            'app/Support/Ai/Privacy/NameBook.php' => 2, 'app/Support/Security/Escalation.php' => 1, 'app/Support/Sources/Odoo/ConnectionData.php' => 2, 'app/Support/Sources/Odoo/ConnectionPurge.php' => 1,
            'app/Support/Sources/Odoo/ConnectionRestore.php' => 2, 'app/Support/Assets/DigitalAssets.php' => 1, 'app/Support/Collaboration/Acknowledgement.php' => 1, 'app/Support/Documents/ContractVars.php' => 1, 'app/Support/Finance/Pricing.php' => 1,
            'app/Support/Finance/Closing/Closings.php' => 2, 'app/Support/Metrics/Commerce/PurchaseBook.php' => 1,
            'app/Support/Insights/Duties/DutyBook.php' => 1, 'app/Support/Insights/MediaCenter.php' => 1, 'app/Support/Metrics/SalesFacts.php' => 2, 'app/Support/Ops/Uptime.php' => 1, 'app/Support/Platform/Audit.php' => 2,
            // تعليقاتُ سجلّات العمل المسمّاة في `ON` (لا وثائقَ فيها)، وجداولُ الحقائق في `fabric_*` من مصادرها
            'app/Support/Ai/FollowUp/CommitmentsElsewhere.php' => 1, 'app/Support/Fabric/FactScope.php' => 1, 'app/Support/Fabric/Identity/Matcher.php' => 1, 'app/Support/Fabric/Identity/Sides.php' => 1, 'app/Support/Fabric/Identity/Told.php' => 1,
            'app/Support/Connect/Files/FilesReturn.php' => 1, 'app/Support/Fabric/Intake/Tables.php' => 7, 'app/Support/Fabric/Keep/Clearing.php' => 4, 'app/Support/Fabric/Keep/FactsReturn.php' => 7, 'app/Support/Fabric/Keep/Forget.php' => 1,
        ],
        self::OWNER => ['app/Http/Controllers/Web/FlowController.php' => 1],
        self::SYSTEM => [
            'app/Console/Commands/HubAskSecretExposure.php' => 1, 'app/Console/Commands/HubAuditVerify.php' => 1, 'app/Console/Commands/HubBackup.php' => 2, 'app/Console/Commands/HubDemo.php' => 2,
            'app/Console/Commands/HubEncryptVault.php' => 1, 'app/Support/Ops/BackupReturn.php' => 8, 'app/Support/Ops/BackupRoom.php' => 9, 'app/Support/Ops/BackupStopped.php' => 3, 'app/Console/Commands/HubImportJson.php' => 5, 'app/Support/Ops/SchemaGuard.php' => 1, 'app/Support/Security/KeyRotation.php' => 3, 'app/Support/Sources/Odoo/MirrorSync.php' => 7,
        ],
    ];

    public function test_whoever_reads_a_paper_asks_or_says_here_why_not(): void
    {
        $call = '(?<![\w\\\\])\\\\?(?:App\\\\Models\\\\)?(?:Attachment|Document)';
        $this->declared(self::PAPERS, '~(DocumentPolicy::(?:known|outward)\(\s*)?(?:' . $call . '::(?!class\b)[a-z]\w*\(|(?<![\w\\\\])new \\\\?(?:App\\\\Models\\\\)?(?:Attachment|Document)\b'
            . '|(?:\\\\?(?:Illuminate\\\\Support\\\\Facades\\\\)?DB::|->)(?:table|from|join|leftJoin|rightJoin)\(\s*[\'"](?:attachments|documents)\b'
            . '|\b(?:hasOne|hasMany|belongsTo|belongsToMany|morphMany|morphOne|hasManyThrough|hasOneThrough)\(\s*\\\\?(?:App\\\\Models\\\\)?(?:Attachment|Document)::class)~');
    }

    public function test_whoever_hands_over_a_file_asks_or_says_here_why_not(): void
    {
        $this->declared(self::BYTES, '~()(?:KeptFile::(?:at|toServe|copy|plainly|pieces)\(|response\(\)->(?:download|file|streamDownload|stream)\(|Storage::(?:disk\([^)]*\)->)?(?:download|response|readStream|temporaryUrl)\()~');
    }

    public function test_whoever_reads_any_table_says_here_what_it_reaches(): void
    {
        $all = [];
        foreach (self::ANY as $why => $files) foreach ($files as $f => $n) $all[$f] = [$n, $why];
        $this->declared($all, '~(hub_scope\(\s*(?:fn \(\) => )?)?(?:\\\\?(?:Illuminate\\\\Support\\\\Facades\\\\)?DB::table\(\s*\(*(?:string\) ?)?\$\w+|->(?:from|join|leftJoin|rightJoin)\(\s*\$\w+|[\'"]\\\\{0,4}App\\\\{1,2}Models\\\\{1,2}[\'"] ?\.)~');
    }

    /** @param array<string, array{0: int, 1: string}> $said */
    private function declared(array $said, string $reads): void
    {
        $found = [];
        foreach (['app', 'routes', 'resources/views'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $f) {
                if ($f->getExtension() !== 'php') continue;
                $src = str_ends_with($f->getFilename(), '.blade.php') ? preg_replace('~\{\{--.*?--\}\}~s', '', $f->getContents()) : php_strip_whitespace($f->getPathname());
                preg_match_all($reads, (string) $src, $m, PREG_SET_ORDER);
                if ($n = count(array_filter($m, fn (array $x) => ($x[1] ?? '') === ''))) $found[$dir . '/' . str_replace('\\', '/', $f->getRelativePathname())] = $n;
            }
        }
        $want = array_map(fn (array $x) => $x[0], $said);
        ksort($found);
        ksort($want);
        $off = [];
        foreach ($found + $want as $f => $_) if (($found[$f] ?? 0) !== ($want[$f] ?? 0)) $off[] = "{$f}: فيه " . ($found[$f] ?? 0) . '، والمعلنُ ' . ($want[$f] ?? 0);
        $this->assertSame([], $off, "قرّاءُ أوراقٍ أُضيفوا أو زالوا. اجعل القراءةَ داخل `DocumentPolicy::known`/`outward` أو `hub_scope`،\nوإن كان لا يصل إلى ورقةٍ سريةٍ مهنياً فأعلنه في هذا الملفّ بعدده وسببه:\n" . implode("\n", $off));
    }
}
