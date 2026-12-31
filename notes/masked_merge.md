# ملاحظات ضم `fix/masked-fields`

## إلى الإصدار المنشور (`release/v2.635.4`)
- `approvalCard`: سطرُ المحجوب، ومعه `'requested_by' => $a->requester()`.
- `ModuleController`: سطرا `use` معاً، وسطرُ الحالة المحجوب مع `$names[(string) $a->requester()]`.
- `QuoteController`: سطرا `use` معاً.
- ضمٌّ تجريبيّ بحلوله: الفرع `trial/masked-into-2.635.4` (قائمة phpstan هناك 279). يحوي كودَ أسماء القوائم المنسدلة نفسَه.
- `StructureSnapshot` يفشل إلى أن تُولَّد اللقطة. الحزمةُ الكاملة لم تُشغَّل على الفرع.
- الحارسُ الدائم `SweepGuardTest` (SQLite فقط، نحو 4 دقائق) والاستثناءات في `tests/Support/HiddenFields/Exceptions.php`.

## إلى `claude/premier-merge` (45 ملفاً متعارضاً)
- `MobileWorkController`: سطرا `use` معاً، و`pending()` بطابور premier وترتيب المحجوب.
- `hub_notif_text`: الاثنان؛ `withheld` ثم `FieldMask::note`.
- شاشات المال: تنسيقُ مبالغ premier مع شرط الحجب، ومنها `$plNet`.
- `approval_exec`: يُخفى `$apChain` مع `chain`، و`closed_as` و«السابق والتالي» مع الحالة.
- `RecordReads::saw` يسجّل في نحو 15 موضعاً بحقولٍ ثابتة: أسقِط منها داخلَه ما حُجب عن `$by`.
- كلُّ `hub_audit` جديد يكتب قيمةَ حقلٍ في اسم القيد أو تحت كلمةٍ عربية يدخل `FieldMask::ENTRY_SAYS` أو `Audit::SAID`.
- أبقِ أسطرَ `Currency::price` في `Proposal.php` و`quotes/doc` و`purchases/doc` مع الحجب.
- صفحةُ الرواتب تكتب `name` فقط حين يُحجب المجموع. وراجع `CostController`.
- `UndeclaredColumns`: ‏`closed_as, closed_at, closed_by, closed_note, superseded_by` ← `status`؛ `turn_id` ← `chain`/`approverId`؛ `expires_at` لا يحجب شيئاً.
- `SweepGuardTest`: احذف `seen_digest`/`content_digest` في `Doors::plain`.
- أبوابٌ في premier وحدَه تُصلح بعد الضمّ: `workforce.overview` (‏`tasks.lateReason`، ‏`updates.problems`) وما يكشفه الحارس.
- يبقى أحدُ نصَّي «التاريخ محجوب» (`Inbox::DUE`)، وأعمدةُ `quotes, approvals, attend, updates, endpoints` غيرُ المُعلَنة تحتاج سطراً لكلٍّ في `GovernedColumns::BY`.
