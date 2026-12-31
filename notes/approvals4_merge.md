## عند الدمج

- **ما بعد `f54ccf18` هنا** يُضمّ إلى `merge8/final4` بلا تعارض، ويزيد اختباراً واحداً وهذا التقرير.
- **`fix/v2.635.4` (`77553de3`) إلى `merge8/final4`:** يُؤخذ ما في `merge8/final4` كلُّه في أربعةٍ تتعارض (`EsignFinalizer`، `ApprovalService`، `SignedDecision`، `approval_exec.blade.php`) **وفي خامسٍ لا يقول git إنه يتعارض: `app/Models/Approval.php`**. تتكرّر فيه `requester()` و`scopeRequestedBy` فلا يعمل شيء (`Cannot redeclare`). جُرّب الضمُّ هكذا في نسخةٍ مؤقّتة: 134 اختباراً نجحت، ومنها `Review14` كلُّه.
- `docs/mobile-readiness/05-offline-sync.md`، السطر 147: `sync_version` يتغيّر كذلك حين تبدأ منحةُ صاحب الحساب أو تنتهي، لا بتبدّل المخطَّط وحدَه. لم أمسّه.

**`fix/masked-fields` (`69a6122a`، وما زال يتغيّر) إلى `merge8/final4`:** 45 ملفّاً تتعارض. منها أربعةَ عشرَ تعارضها من هذا الفرع، أو زاد فيها موضعاً:

| الملف | يُؤخذ |
|---|---|
| `AuditController`، `ReportsController::monthlyEmployee`، `TeamDirectory` (سطرا `use`) | ما في فرع الحجب، ومعه سطرُ `RecordReads::saw` في الثاني قبل `return` |
| `CustodyController`، `JourneyController`، `QuoteController` | سطرُهم وسطرُ `RecordReads::saw` |
| `approval_stamp.blade.php` | شرطُهم `! $apHid('status')`، ونصُّ `closed_as` من الدفعة |
| `ModuleController` (سطرُ حال الموافقة في القائمة) | ما عندهم، وفيه `$a->requester()` و`ApprovalLife::CLOSED[$a->closed_as]` |
| `UserController` (كان يتعارض) | الاثنان: أسطرُ `use`، و`'hid'` مع `'grants'`، و`assignableRoles($user)` |
| `Inbox::approvals` (كان يتعارض) | أعمدةُ الدفعة في `get` ثم `->pipe(... self::seen(...))` كما عندهم، وفي `why` مبلغُهم ثم جملتا الدفعة |
| `helpers.php`، `hub_app_quality` (كان يتعارض) | ما عندهم كلُّه: `AppQuality::perApp` مفتاحُه من `hub_scope_key`، وفيه ختمُ المنح |
| `payroll.blade.php` (كان يتعارض) | ما عندهم، ومعه سطرُ `RecordReads::saw` |
| `approval_exec.blade.php` (كان يتعارض) | ما في الدفعة، ومعه `$apHid` حيث يحجبون: السلسلةُ والمعتمِد، ونصُّ القرار، والمبلغُ والعملة، والنوع |
| `MobileWorkController::approvalCard` (كان يتعارض) | ما عندهم، ومعه `'requested_by' => $a->requester()` |

وبعده، وإلا سقطت اختباراتٌ عندي أو عندهم:

- سطران من قيد القراءة يتبعان حجبَهم، ويسقط `RecordReadsTest::test_a_screen_with_its_own_gate_names_what_it_showed` إن نُسيا: في `payroll.blade.php` يُكتب `name` وحدَه حين يُحجب المجموع، وفي `CostController` يُكتب `budget` و`cost` إن رآهما القارئ (`ProjectEconomics::sees`).
- `UndeclaredColumns` يطلب أعمدةَ `approvals` الجديدة: `closed_as` و`closed_at` و`closed_by` و`closed_note` و`superseded_by` تقول `status`، و`turn_id` يقول `chain` و`approverId`، و`expires_at` لا يقول محجوباً. والبصمتان يحجبهما النموذجُ فلا تُذكران.
- المسحُ الدائم (`SweepGuardTest`): قيمةُ `seen_digest` في الصفحات و`content_digest` في الجوال تتغيّر بتغيّر أيِّ حقلٍ من الطلب، ومنها المحجوب، وهي بمفتاح الخادم فلا يُستخرج منها. تُطرح في `Doors::plain` كما يُطرح رمزُ CSRF. وبابُ `mobile.reads.index` أسماءٌ وأوقاتٌ بلا قيم.
