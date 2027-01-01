# دفعة 45: كتابة الموصلات (A-048) — غير مكتملة، توقّفت للتسليم

الفرع `merge/build45` من `merge/int8` (`b0589833`). الأصل: `premier-dash bcbd06372 backend/app/Domain/Connect/Build/*`. المرجع: `docs/v7/handoff/briefs/builder.md` و`docs/v7/OWN_SYSTEMS_CONTRACT.md` في الأصل.

## ما وُجد (البند ١، بلا الجوال والنسخ الاحتياطي)

- الهجرة `2027_01_26_000101`: `connect_manifests` (نسخ لا تتغيّر) و`connect_proposals` (مسودّات). والنموذجان `ConnectManifest` و`ConnectProposal` يمنعان تغيير المكتوب وحذفه.
- `app/Support/Connect/Build`: ‏`Steps` و`Lines` و`Difference` و`LooksLikeAKey` و`OwnContracts` و`NotBuilt` و`Words` و`WrittenManifests` و`Writers` و`Builder` و`VersionDesk` و`StepForm`. والكلمات في `resources/data/connect_build_words.php`.
- الصفحات: `ConnectBuildController`، ومسارات `connectbuild.*` (تحت `admin/connect/build`)، و`resources/views/connect/build/*`، و`Shown/DraftPage` و`Shown/VersionPage`، وأنماط `cw-` في `design/pages/rest.css`، ومدخل القائمة في `config/hub_ia.php` مع الحارس `connect_build`.
- القدرة `connect.build` في `config/hub_features.php`: مطفأة لكل شركة وتعتمد على `connect.sources`. ووصف حق `connect` في `config/hub_permissions.php` صار يذكر الكتابة والاعتماد.
- تعديلات على القائم: `Manifests::all` و`Connectors::all` يقبلان قائمة شركات، و`Reason` يقرأ `LooksLikeAKey::FORMS`، و`ConnectAccountController::store` يأخذ أصل البيان من `originOf`.

## ما جُرّب وما لم يُجرَّب

- آخر تشغيل على SQLite لمجلد `tests/Feature/Connect/Build`: 21 اختباراً، منها 16 نجحت (كل اختبارات الطبقة الداخلية و`StepForm`) و4 سقطت لدالة `confirmed()` غير موجودة في الاختبار، فأُضيفت.
- ثم شُغّل `TheBuilderOnItsPagesTest` وحده: 5 اختبارات، سقط 2. السببان في الاختبار لا في الكود: عنوان `stepup` يحمل `?next=`، والحقل الذي يوقف المستخدم هو `status` لا `active`. **صُحّح الاثنان ولم يُعد التشغيل.**
- لم يُشغَّل شيء من: اختبارات الموصلات القائمة، MariaDB، phpstan، الطفرات، الشاشات (390 و1280، فاتح وداكن).

## ما لا يوجد بعد

1. بقية البند ١: الجوال (قائمة وواحدة وقرار، بـ`idempotent` وتأكيد هوية، في `MobileConnectSpec`). أسماء مساراته الثلاثة مكتوبة في `config/hub_features.php` **والمسارات نفسها غير موجودة**.
2. **النسخ الاحتياطي**: الجدولان ليسا في `HubBackup::RAW_TABLES` ولا في `BackupReturn::AS_HERE`، ولا اختبار أن ما أُوقف يبقى موقوفاً بعد الاستعادة.
3. `connect/build/_lines.blade.php`: تطلبه `draft.blade.php` حين توجد اقتراحات، ولا يوجد. ولا يُنشئ شيء اقتراحات الآن، و`DraftPage` لا يعيد `lines`. يلزم مع البند ٤.
4. رابط من شاشة الموصلات والدليل إلى «كتابة الموصلات».
5. تحديث: `PremierWorld` و`Exceptions` (الحقول المحجوبة)، `PaperReadersTest`، `NameBookTest`، `TheConnectorsOnAMobileTest`، `MergedScreensSpeakArabicTest`، واختبار كلمات مثل `EveryWordIsSaidInArabicTest`.
6. البنود ٢ (OpenAPI) و٣ (المعاينة) و٤ (اقتراح المعاني) و٥ (صفحات الوثائق): لم تبدأ. ومن `Builder` الأصل لم يُنقل: `answer` و`describe` و`match` و`tryOut` و`askOnce` و`mappings` و`beside` و`lookUp`/`pagesCame`. ولم تُنقل اختبارات الأصل الستة في `backend/tests/Feature/Enterprise/Builder`.
7. من قائمة الموجز لم يُثبت بعد: وصف بـ500 مسار، خادم داخلي أو `file:` أو تحويل، صفحة تأمر بإرسال مفتاح، معاينة تحفظ صفاً، معنى يغيّر ثلاثة أشهر من المال، مثال فيه مفتاح. صف المصفوفة A-048 لم يُحدَّث.

## قرارات التصميم

- مكتب اعتماد خاص لا جدول `approvals` العام: استثناء المالك هناك يُرخي شرط الشخصين. ولا حق جديد: يعتمد من يحمل `connect` ولم يكتب في النسخة، ويُسأل ثانيةً بعد القفل.
- الاعتماد مربوط ببصمة ما عُرض: كلمات النسخة وكلمات ما قورنت به. والاعتماد والرجوع والمشاركة تطلب تأكيد الهوية، والرفض والإيقاف لا يطلبانه.
- شركة بشخص واحد: تبقى مسودة، وتقول الصفحة ذلك من أولها. الشرط لم يُرخَ.
- رمز الموصل `own<معرف الشركة>_<الاسم>`. والمشاركة مع الشركات الأخرى للمالك وحده.
- إطفاء القدرة يُغلق الكتابة ويمنع البيانات المكتوبة معاً، فتقف حساباتها بـ`manifest_gone`.
- `StepForm`: ما ليس له حقل يبقى JSON تحت الخطوة، وما لم يُمسّ يعود كما كان.
- لا ينقل Hub حساباً إلى نسخة أحدث، فتبقى الحسابات على نسختها. لذلك «معنى يغيّر ثلاثة أشهر من المال» إما يُنقل له `WouldChange`، أو يُثبت باختبار أن اعتماد نسخة لا يغيّر حساباً ولا رقماً قائماً. لم يُحسم.

## ملاحظة على القائم

`HostDesk::decide` يقارن `asked_by` بمن يقرّر ولا ينادي `TwoPeople::samePerson`، فحسابان لشخص واحد قد يكفيان لاعتماد خادم. لم يُغيَّر هنا.
