# الدفعة ٢٤ — فجواتُ عقد الجوال

الفرع `merge8/mobile-gaps` فوق `bf92ca8e` (v2.643.0). المصدر: البنود ٨ إلى ١٢ في `docs/backend-change-requests.md` بمستودع التطبيق. لا صفوفَ من المصفوفة، ولا شيءَ منقولٌ من Premier. لا هجرةَ ولا إعدادَ جديد.

لم يُحذف حقلٌ ولم يتغيّر معنى حقل: قورنت المواصفةُ قبل الفرع وبعده عمليّةً عمليّة، فلم يخرج منها إلا وصفٌ خاطئ (`OpsPlan` على مسارات الاستمرارية). وتغيّرت القيمةُ حيث كانت خاطئة: حالُ الموعد المحجوب، و`document_bank_unlisted` للحساب المحجوب، و`can_record` لخطّةٍ لم تُعتمد، و`risk` لخطرٍ مغلق، و`task.digital` لمن حُجب عنه المسؤول.

## التسريبان

| التسريب | من أين كان يخرج | السدّ |
|---|---|---|
| `assignee_deployment_id` لمن حُجب عنه المسؤول | قائمةُ الجوال وسجلُّه ومزامنتُه وردُّ تعديله، وقائمةُ `/api/v1` وسجلُّها. واسمُه في سجلّ التدقيق وقيده. والبحثُ وCSV ولوحةُ الويب لا تقوله | `Modules/GovernedColumns`: عمودٌ غيرُ معلنٍ يحكمه حقلٌ معلن. يقرؤه مشكِّلُ السجلّ وفرقُ التدقيق |
| حسابُ المستند لمن حُجب عنه حقلُه | `document_bank_unlisted: true` ولو كان المستندُ بلا حساب، ومعرّفُ الحساب نفسِه في ردِّ الدفعة `payment.bank_id` | `bank_hidden` منفصل، و`bank_id: null` لدفعةٍ لم يختر لها صاحبُها حساباً |

ووُجد معهما: قيدُ «إعادة تشغيل عمل موظف رقمي» كان يكتب اسمَ الموظف مكانَ عنوان المهمّة، فصار بعنوانها. والقيودُ المكتوبةُ قبل هذا الفرع تبقى كما كُتبت.

## ما سُدّ

**٨. الموظفون الرقميون.** الشروطُ المنتظرةُ تُقرأ وتُعتمد وتُرفض، والعملُ يُسند ويُسحب ويُعاد، والمتابعةُ المقترحةُ يُحكم عليها. كلُّها من `Staff` و`Orders` و`ProposalService` كما تفعل الويب، وما كان في متحكّم الويب (قواعدُ الإسناد ومشاريعُه) نُقل إلى `Orders`. وإشعارُ «شروطٌ تنتظر موافقتك» يحمل `screen: workforce`.

**٩. الخطط.** نسخُها وفروقُها وسببُ إنهائها، وجملةُ الحال في كلِّ مراجعة، و`decision_hidden`.

**١٠. الامتثال والاستمرارية.**
- **الموعدُ المحجوب حالُه `withheld` «لا يظهر لك».** القاعدةُ في `DutyBook` التي تقرأ منها الويبُ والجوالُ و«اسأل Hub» وقائمةُ السجلّ. فُحصت كلُّ مواضع العدّ: لوحةُ المالك والرادارُ لا تعدّانه، والواردُ والشاشةُ القانونيّةُ لا تعيدان ما ثبت بدليله، و«اسأل Hub» يقول كم لا يُعرف حالُه.
- الدليلُ يُفتح ملفُّه ويُسحب ويُسند سجلّاً، والمسؤولُ المحجوبُ غيرُ من لم يُعيَّن، والمخاطرُ بصفحات، والمغلقةُ بلا دليلٍ وإجراءاتُ العمل تصل.
- التمرينُ لا يُعرض لخطّةٍ لم تُعتمد قطّ، ويُقال أوّلُ يومٍ يُقبل فيه. وزمنٌ محجوبٌ لا يُقاس به: `null` في كلِّ موضع.
- المخطّط `OpsContinuityPlan` للاستمرارية، و`OpsPlan` للاستراتيجية. واختبارٌ يُسقط كلَّ اسمِ مخطّطٍ يُعلن مرّتين.

**١١. الدخول برمز.** `details.reason` مع بقاء `MFA_REQUIRED`، و`recovery_left`. وتحدٍّ مجهولٌ أو منتهٍ أو مستعملٌ جوابُه واحد.

**١٢. الدفعة.** `bank_hidden`. ورسائلُها عربيةٌ من قبل ووصفُها صحيح، فأُثبتا باختبار.

**الرسائل.** «بعد today» صارت «بعد اليوم» في رسائل التحقّق كلِّها (`Platform/DateWords`)، والصيغةُ بمثالٍ منها. وأُعطيت الحقولُ أسماءها في كلِّ مسارٍ يكتب من البنود ٨ إلى ١٢، واختبارٌ لكلِّ بندٍ يُسقط أيَّ كلمةٍ إنجليزيّةٍ في رفضه.

## المفاتيحُ الجديدة في العقد

كلُّها إضافة. و`؟` قد تكون `null`.

| العمليّة | المفتاح |
|---|---|
| الإشعارات | `AppScreen.name` يزيد `workforce` بـ`params.id` (و`plan` معلنةٌ من قبل) |
| `GET tasks`، `GET tasks/{id}`، `PATCH` | `refs.assignee_deployment_id` ‏`{المعرّف: الاسم}` |
| `GET ops/workforce/{deployment}` | `draft؟` بشكل `terms` ومعه `can_decide` و`why_not؟`. و`give؟` ‏`{needs_project, projects[{id, name}]}` |
| `GET ops/workforce/tasks/{task}` | `can_take`، `give_to[{id, name}]`، `rounds[].followup.can_decide`، و`task.digital` صار `؟` |
| الإيقاف | `hold.company؟` |
| `GET ops/plans`، `GET ops/plans/{id}` | `ended_why؟`، و`version_state` يزيد `cancelled` |
| `GET ops/plans/{id}` | `reviews[].sentence؟`، و`versions[]` ‏`{version, state, state_label, from, to, base_version؟, because؟, decided_on؟, cancelled_why؟, can_open, has_difference}` |
| `GET ops/plans/{id}/reviews/{rid}` | `decision_hidden` |
| `GET ops/compliance` | `states[]` و`items[].state` و`counts` و`?state=` تزيد `withheld`. و`closed_unproven[{id, title}]`، `closed_unproven_count`، `procedures_count`، و`procedures[]` (`OpsProcedure`) ‏`{id, title, version؟, approved_on؟, waiting, draft, review؟, review_late, claimed, ack, owner؟, owner_id؟, owner_hidden}`. و`week[].do`، `week[].state؟` |
| الالتزامُ والخطر أينما وردا | `owner_id؟`، `owner_hidden`، و`owner؟` في السجلّ المفرد أيضاً. وللخطر `closed؟` |
| `GET ops/compliance/{module}/{id}` | `evidence[].attachment؟` ‏`{id, original_name؟, mime؟, size, can{download, preview}, download, stream}`، `evidence[].record؟` ‏`{module, id}`، `evidence[].can_withdraw`، `linkable[{key, label}]`، `upload_max_bytes`. ويعود `risk` ولو أُغلق |
| `GET ops/continuity`، `/{id}` | المخطّط `OpsContinuityPlan`. و`deps[].slower` و`slower` و`last.in_time` صارت `؟` |
| `GET ops/continuity/{id}` | `record_from؟`، و`can_record` صادق |
| `POST auth/login`، `auth/mfa/verify` | `details.reason`: ‏`code_required` أو `code_invalid` أو `challenge_expired`. و`data.recovery_left؟` |
| `GET fin/{id}/pay-options` | `bank_hidden` |

والعمليّاتُ الجديدة، وكلُّ كاتبةٍ منها تقبل `Idempotency-Key`:

| العمليّة | ما ترسله | الردّ |
|---|---|---|
| `POST ops/workforce/{deployment}/terms/{version}` | `decision` ‏(`approve`، `reject`)، `seal` للاعتماد، `why` للرفض | 200 ‏`{terms, employee؟}`. و428 بغرض `action:workforce:terms`، و409 `VERSION_CONFLICT` لما تغيّر بعد أن قُرئ |
| `POST ops/workforce/{deployment}/tasks` | `title`، `what`، `due`، `project`، أو `task` لمهمّةٍ قائمة | 201 بشكل المهمّة |
| `POST ops/workforce/tasks/{task}/take` | لا شيء | 200 بشكل المهمّة |
| `POST ops/workforce/runs/{run}/again` | لا شيء | 200 ‏`{round}` |
| `POST ops/workforce/runs/{run}/followup`، و`/reject` | لا شيء، و`reason` | 200 ‏`{round}` |
| `GET ops/plans/{id}/versions/{version}` | | غلافُ النسخة، و`plan_id, name, owner؟, aim؟, trade_off؟, parts[{title, items[{name, fields[{label, text}]}]}], analysis[]` |
| `GET ops/plans/{id}/difference?to=&from=` | | `plan_id, name`، و`from` و`to` بغلاف النسخة، و`because؟, trade_off؟, eased[], rows[{part, how, how_label, name, fields[{label, from؟, to؟}]}]` |
| `GET ops/compliance/risks?company=&page=` | | القائمةُ بـ`meta` كبقية القوائم، ٥٠ في الصفحة |
| `POST ops/compliance/{module}/{id}/evidence/link` | `link` ‏(`m/{module}/{id}` أو رابطُ الصفحة)، `seen_on`، `valid_until` | 201 بشكل السجلّ |
| `POST ops/compliance/{module}/{id}/evidence/{evidence}/withdraw` | لا شيء | 200 بشكل السجلّ |

وصُحّحت في المواصفة أكوادٌ كان الخادمُ يعيدها من قبل: 201 لإرفاق الدليل والتمرين ومراجعة الخطّة والإيقاف، و200 أو 201 لمهمّة المتابعة.

## ما تغيّر على الويب

- «لا يظهر لك» للموعد المحجوب في شاشة الامتثال وصفحة السجلّ وقائمته، وللمسؤول المحجوب مكانَ «بلا مسؤول».
- سحبُ المهمّة من الموظف الرقميّ يحتاج أن يملك القارئُ تغييرَ حقل المسؤول، إلا من يُسأل عن ذلك الموظف. والمهمّةُ المغلقةُ لا تُسحب.
- من حُجب عنه المسؤولُ لا يرى في صفحة المهمّة جولاتِ الموظف الرقميّ، إلا ما ينتظر قرارَه.
- **عيبٌ كان قائماً:** تاريخُ السجلّ المسنَد دليلاً كان يُطلب ولا يُحفظ، فيبقى «بلا تاريخ» ولا يُعتدّ به. ما أُسند قبل هذا يُسحب ويُسند ثانيةً.
- عنوانُ الإجراء والخطّة ومسؤولُهما المحجوبان لا يُقرآن من القوائم.

## الاختبارات

| التشغيل | النتيجة |
|---|---|
| الجديد | 49 اختباراً في ستّة ملفّات: `AssigneeMaskTest` ‏6، `MobileActionsTest` ‏12، `StrategyMobileVersionsTest` ‏8، `DutiesMobileGapsTest` ‏16، `MobileLoginReasonsTest` ‏5، `DateWordsTest` ‏2. و3 في ملفّين قائمين: `MobileFinanceActionsTest` ‏2، `MobileOpenApiTest` ‏1 |
| قبل الإصلاح | سقط من الجديد: التسريبُ الأوّل 4 من 5، والثاني 2 من 2، و§٨ ‏10 من 11، و§٩ ‏7 من 7، و§١٠ ‏15 من 15، و§١١ ‏5 من 5، واسمُ الموظف في التدقيق 1، والواردُ 1. و§١٢ (الرسائلُ والوصف) نجح بلا تغيير |
| الجديدُ وما يجاوره، 109 ملفّات، SQLite | 1108 اختبارات، 15446 تأكيداً، 3 متروكةٌ لـMySQL، وسقط 2 |
| القائمةُ نفسُها، MariaDB 10.11 (`hub_mobgaps`) | 1108 اختبارات، 15450 تأكيداً، وسقط الاثنان نفسُهما |
| phpstan | بلا خطأ، و`phpstan-baseline.neon` وسقوفُ `TechDebtCeilingTest` كما كانت |

الساقطان على المحرّكين هما `MobileHandoffDocTest::test_handoff_route_map_matches_live_routes` و`MobileOpenApiTest::test_capabilities_manifest_matches_generator`، وسببُهما الملفّاتُ المولَّدةُ وحدها (انظر «عند الضمّ»). ولم تُشغَّل الحزمةُ الكاملة، ولا MySQL 8.

كلُّ ردٍّ في الاختبارات يُطابَق بالمواصفة مفتاحاً مفتاحاً (`Tests\Feature\Mobile\MatchesMobileSpec`)، ولكلِّ بندٍ يقرأ سجلّاً مستخدمٌ من شركةٍ أخرى، وللدفعة في اختباراتٍ قائمةٍ من قبل.

**تجربةٌ حيّة** على المنفذ 8200 بقاعدة هذه الشجرة، بثلاثة حسابات: مسؤولٌ، وقارئٌ حُجبت عنه الحقول، وآخرُ من شركةٍ أخرى. جُرّبت العمليّاتُ المتغيّرةُ والجديدةُ وستُّ صفحات ويب، ولم يظهر عيبٌ في هذا الفرع. ولم تُجرَّب حيّةً `again` و`followup` و`followup/reject` (تحتاج جولةً بنموذج) ورفضُ الشروط وفروقُ نسختين، وتغطّيها الاختبارات. ثم أُعيدت القاعدةُ كما كانت.

**اختبارٌ قائمٌ تغيّر توقّعُه:** `MobileActionEligibilityTest::test_pay_options_mirror_the_web_pay_form` كان يثبت أنّ من حُجب عنه الحقلُ يصله `document_bank_unlisted: true`، وهو التسريبُ المطلوبُ سدُّه. صار يثبت `false` و`bank_hidden: true`.

## ما لم يُسدّ ولماذا

- **`op`:** لا مفتاحَ بهذا الاسم في Hub. محوُ التكرار على الجوال بـ`Idempotency-Key`، وعليه الأفعالُ الجديدةُ كلُّها، ثم فحصُ الحال في الخدمة.
- **رفعُ الدليل مقطَّعاً:** أُعلن حدُّ الطلب الواحد `upload_max_bytes`، ولم يُبنَ رفعٌ مقطَّع.
- **التقويم:** `sections` تعلنه ولا تصل بياناتُه. لم يُطلب في البنود، ويكتبه المالكُ على الويب.
- **إجراءاتُ العمل:** قائمةٌ تُقرأ. نصُّها ونسخُها واعتمادُها على الويب، وكذلك كتابةُ شروط الموظف الرقميّ.
- **الرادارُ القديم** المطويُّ في صفحة الامتثال (`Compliance.php`) يقول لمن حُجب عنه الموعدُ تاريخَه وكم تأخّر. أصلحه `fix/masked-fields` ‏(`Compliance::seesDue`)، فيُسدّ بضمّه ولم أمسّه هنا.
- **اسمُ الفعل في سجلّ النشاط:** من حُجب عنه المسؤولُ يقرأ «إسناد مهمة إلى موظف رقمي» بلا اسمه ولا معرّفه. هو اسمُ فعلٍ في سجلّ التدقيق فلم يُبدَّل.
- **رفضُ الدفعة:** من حُجب عنه حسابُ المستند ولا يملك تحريكَ أرصدة البنوك تُرفض دفعتُه بلا اختيارٍ إن كان على المستند حساب، فيعرف من الرفض أنّ عليه حساباً. القاعدةُ قائمةٌ من قبل في `FinPayment` ومشتركةٌ مع الويب، ومخرجُه «بلا حساب».

ورُئيت في الطريق، خارجَ الطلب:
- أعمدةٌ غيرُ معلنةٍ من صنف التسريب الأوّل تخرج من `/api/v1` والجوال في وحداتٍ أخرى: `quotes` ‏(`mrr, arr, tcv, contact_id, accepted_by`)، و`approvals` ‏(`payload, decided_by, decision_note`)، و`attend` ‏(`in_at, out_at`)، و`updates` ‏(`review_status`)، و`endpoints` ‏(`posture, public_key`). سطرٌ في `GovernedColumns::BY` لكلٍّ منها بعد أن يُقرَّر الحقلُ الذي يحكمه.
- نصُّ المتابعة المقترحة للامتثال فيه عددُ المتأخّر ولو حُجب الموعدُ عن قارئها.
- قائمةُ المخاطر المفتوحة تقول ضمناً إنّها لم تُغلق لمن حُجبت عنه الحالة، على الويب والجوال.
- مؤشّرُ البداية «بنود الامتثال الملتزمة» (`HubKpisStarter`) يعدّ الحالةَ المكتوبةَ لا الحكم، كما كان.
- تصديرُ المهامّ CSV يترك خانةَ المسؤول فارغةً لمهمّةٍ بيد موظفٍ رقميّ، ولو كان القارئُ يرى المسؤول.

## عند الضمّ

- لم تُولَّد: `docs/openapi.json` و`docs/mobile-readiness/*` ولقطةُ البنية. لذلك وحدَه يسقط `MobileHandoffDocTest` و`MobileOpenApiTest::test_capabilities_manifest_matches_generator`. وُلِّدت مرّةً للتجربة فنجحا مع `StructureSnapshotTest`، ثم أُعيدت كما كانت. والمساراتُ 212 بعد 201.
- تجربةُ الدمج مع الفروع القائمة اليوم: `MobileOpenApi.php` يتعارض مع `join/batch4` و`merge5/figures` و`merge8/platform` و`merge8/strategy` (سطرُ `AppScreen` أو سطرُ المخطّطات)، و`NotificationLink.php` مع `merge8/strategy`. وما عداهما ليس من هذا الفرع.
- بعد ضمّ `fix/masked-fields` يقول الواردُ عن التزامِ عقدٍ حُجب موعدُه مرّتين إنّه محجوب: مرّةً من الحكم ومرّةً من `Inbox::DUE`. يكفي أن تُترك الثانية.
- نصوصُ `docs/mobile-readiness/02,03,10` عن الدخول تُزاد `details.reason` و`recovery_left`.

## التعطيل والرجوع

لا مفتاحَ ولا هجرة: الرجوعُ عكسُ الفرع. والتطبيقُ 1.4.0 (لم يُدفع) يتجاهل الزائد، ويقرأ قيمتين خطأً **فلا يُنشر على هذا الخادم قبل 1.5.0**:
- من حُجب عنه حسابُ المستند وله رؤيةُ البنوك يجد «بلا حساب» مختاراً سلفاً، لأنّ هذه النسخة تعرف `document_bank_unlisted` ولا تعرف `bank_hidden`.
- `task.digital: null` تقول له الشاشةُ «ليست عند موظف رقمي».
