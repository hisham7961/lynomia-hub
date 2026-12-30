# ٠٦ — العملاء: تطبيق الجوال وواجهة الويب وفرعا التطبيق

المسارات نسبية: `P:` مشروع Premier، `H:` خلفية Hub، `A:` تطبيق Hub على الفرع الحالي (`6d2e275`، v0.4.0)،
`V1:` فرع `origin/claude/project-review-code-organization-uj0mco` عند `4a1cf038b` (v1.0.0).
مصدر النتائج قراءة الكود وأوامر git للقراءة. لم تُشغَّل اختبارات ولا بناء ولا خادم.

## ١. الخلاصة

1. **فرعا التطبيق أخوان لا نسختان.** الجد المشترك `2a517db3c` (v0.2.0) تماماً. لم يصل أي عمل من v1.0.0 إلى الفرع الحالي يوماً، فلا شيء «حُذف» منه. الوثائق الحالية تستبعد عمداً أربعة أمور فقط (§٥-أ)، والباقي سقط بلا قرار.
2. **نأخذ من v1.0.0 طبقة المنصة والتشغيل** (بصمة، دفع، روابط، توقيع، أيقونات، مزامنة، استئناف) ونُبقي من الفرع الحالي **كل الشاشات والتصميم والعقد**.
3. **Premier على الجوال لا تُنقل شاشاته**: واجهة API أخرى، ونصوص غير ARB، وحالة تطبيق مركزية. يُنقل منه رسامو التدفق المالي وقواعد كتابة الأرقام وأربع خدمات صغيرة.
4. **Premier على الويب لا يُنقل منه Vue**. هندسة رسومه JavaScript خالص بلا Vue ولا مكتبة رسم، فتدخل طقم `H:design/kit` القائم بلا خطوة بناء جديدة للصفحات.
5. لا عائق PHP 8.2 ولا Laravel 12 في هذا النطاق لأنه عميل، عدا حساب المال: Premier يشترط `ext-bcmath` وHub يقول إنها غير متاحة لديه، فيُستعمل `brick/math`. العائق الثاني هو العقد: شاشات المال التنفيذية تنتظر مسارات `/api/mobile/v1` جديدة من فرق المال.

## ٢. خريطة المشروعين

### ٢-أ. الجوال

| الموضوع | Premier `P:mobile/lib` | Hub `A:lib` |
|---|---|---|
| الإقلاع والحقن | `state/app_state.dart` (1601 سطراً) | `app/di/app_scope.dart`، `app/bootstrap/launch_controller.dart` |
| التنقل | غلاف خاص `ui/screens/shell_screen.dart` | `app/router/app_router.dart` (go_router) والتنقل من الخادم |
| الشبكة | `core/api_client.dart` (حزمة http) | `core/api/api_client.dart` مع SSE وتدوير رمز |
| المال | `core/money.dart` (صنف `Decimal` خاص) | حزمة `decimal`، و`features/modules/record_view.dart:26` |
| الرسوم | `ui/kit/draw/*` (نهر، سقوط، أعمدة، ميزان، تدفق، مقياس، حقول) | `design/viz.dart` (أعمدة أيام، خط صغير، شريط مقسوم، خيط، نبض، قوس) |
| بلا اتصال | `data/last_answers.dart` في الذاكرة مع عمر الجواب | `core/sync/sync_engine.dart` مع خبيئة مشفرة (لا تُملأ، §٧) |
| الصوت | `core/voice.dart`، `ui/screens/assistant_voice.dart` | لا يوجد |
| الأعطال | `platform/fault_reporter.dart` | لا يوجد |
| النصوص | `l10n/strings.dart` (31 ألف سطر، خرائط Dart) | ARB: `l10n/app_ar.arb` و`app_en.arb` |
| الشاشات | مال، تدفق نقدي، مقارنة، عملاء، ميزانيات، قانوني (نحو 150)، مؤسسة، توحيد، استراتيجية، قوة عمل، مكتب افتراضي | وحدات السجلات، محادثات، اعتمادات، مراكز تشغيل، بوابة عميل |

### ٢-ب. الويب

| الموضوع | Premier `P:backend/resources/js` | Hub |
|---|---|---|
| الإطار | Vue 3 و`router.js` | Blade وhtmx |
| الرسوم | `components/charts/*`، `components/current/*` بـSVG مكتوب يدوياً | `H:public/js/lds.js`، `H:resources/views/lds/chart.blade.php`، `H:design/kit/kit.js` |
| الرقم | `components/ui/FigureText.vue`، `components/figureText.js`، `lib/money.js`، `lib/metric.js` | `number_format(…, 2)` في 26 قالباً (63 نداء)، و`hub_money_*` في `H:app/Support/helpers.php:2780` |
| الرموز | `P:design/tokens.json` | `H:design/tokens.json`: ‏276 قيمة متطابقة، واثنتان فقط مختلفتان، و`matter/*` في Hub وحده |
| القواعد | `P:docs/design/CHARTS.md`، `COMPONENTS.md` | `H:design/README.md`، `H:tests/Feature/DesignSystemGuardTest.php` |

الخطوط (Alexandria وGeist وLucide) مشتركة، وهندسة طقم Hub مأخوذة أصلاً من `P:…/lib/pieces.js`. فالإضافة امتداد للهوية القائمة لا هوية ثانية.

## ٣. مفاهيم متشابهة الاسم مختلفة المعنى

| الاسم | في Premier | في Hub | الحكم |
|---|---|---|---|
| Hub | `enterprise/hub`: تبادل أحداث ورسائل | اسم المنتج | لا يُنقل الاسم |
| center | هوية وغلاف كل مركز (`center/*` في الرموز) | صفحة مركز تشغيل | لا تُنقل رموز `center/*` |
| presence | حضور الشركة في الأسواق (استراتيجية) | المتصلون الآن في المحادثة | اسمان منفصلان في العقد |
| flow | تدفق مال بين مصدر ومصرف (`Flow.vue`) | مسار أتمتة (`/flows`، `ops/flows`) | الرسم يسمى «جريان المال» |
| sync | مزامنة حساب Odoo | خبيئة الوحدات بلا اتصال | لا يُخلطان في شاشة |
| health | حالة مصادر البيانات والمؤشرات | `GET health` لحالة الخدمة، و`health` في KPI الفريق | ثلاثة معان |
| dashboard | لوحة يبنيها المستخدم من أدوات | الرئيسية وودجاتها | يُحسم مع فريق اللوحات |
| decisions / approvals | قرارات تحليلية بخيارات | طابور اعتماد | لا يُدمجان |
| office | مكتب افتراضي مرسوم لوكلاء AI | لا يوجد | قرار مالك |
| estimated | حالة رقم معلنة من الخادم مع أساسها | لا توجد | تُضاف لعقد الرقم |
| `Decimal` | صنف خاص | حزمة `decimal` | تبقى الحزمة |

## ٤. مكونات واجهة Premier التي تستحق التكييف

القاعدة: تُنقل الهندسة الخالصة إلى `H:design/kit/` وتُولَّد بـ`node design/build.mjs` إلى `public/js/ux-kit.js` كما اليوم. لا Vue ولا مكتبة. النصوص تأتي من Blade لا من الطقم، والجدول داخل الشكل هو الأصل.

| المكون | المصدر في Premier | الوجهة في Hub | الحكم |
|---|---|---|---|
| **عرض الرقم** | `ui/FigureText.vue`، `figureText.js`، `lib/metric.js`، `lib/money.js` | partial واحد `resources/views/partials/figure.blade.php` ومنسق PHP يقبل نصاً عشرياً | **يُنقل أولاً** |
| شارة التغير | `ChangeBadge` (سهم وإشارة وكلمة) | المنسق نفسه | يُنقل؛ اللون ليس القناة الوحيدة |
| علامة التقدير والمدى | `EstimateMark`، حالة `range` في `lib/metric.js` | المنسق نفسه | يُنقل |
| **نهر المال** | `current/River.vue`، `river.js`، `streams.js`، `parts.js` | عنصر `ux-river` | يُنقل |
| **سقوط المال** | `current/Falls.vue`، `falls.js` | عنصر `ux-falls` | يُنقل |
| جسر بين رصيدين | `charts/Waterfall.vue`، `lib/waterfall.js` | عنصر `ux-bridge` | يُنقل؛ خطوة مجهولة بلا عمود |
| قائمة مالية مرسومة | `charts/Statement.vue` | partial جدول مع أشرطة | يُنقل مع القوائم المالية |
| منحنى بمدى توقع | `charts/Course.vue`، `lines.js` | نوع `course` في `lds.js` | يُنقل: متصل حدث، مخطط متوقع |
| الهدف والمدى والميزان | `Bullet.vue`، `Range.vue`، `Balance.vue` | أنواع في الطقم | يُنقل عند أول شاشة تحتاجه |
| خريطة حرارة | `HeatCalendar.vue`، `HeatGrid.vue`، `heat.js` | `ux-heat` | يُنقل للحضور والنشاط |
| قمع، شجرة مساحات، تشتت، مضاعفات | `Funnel`، `Treemap`، `Points`، `SmallMultiples` | `lds.js` | دفعة لاحقة، عند الطلب |
| إطار الرسم | `ChartFrame.vue`، `FrameActs.vue` | توسيع `lds/chart.blade.php` | يُدمج: حالات فارغ وناقص وقديم |
| أزمنة الرقم | `figure/*` في الرموز (57 رمزاً زائداً) | `H:design/tokens.json` | أحجام `figure/*` فقط |
| Radar، Network، Rose، Shoal، Gauge | `charts/`، `current/` | — | لا تُنقل بلا سؤال يحتاجها؛ لدى Hub `gauge` و`netmap` |
| الغلاف والموجه وthree.js والمكتب | `components/frame/*`، `router.js`، `office/*` | — | مرفوض (الغلاف والموجه بقرار خطة الدمج) |

**عقد الرقم المقترح** يخدم الويب والجوال معاً: `{state, value, low, high, currency, decimals, basis, reason}`. القيمة نص عشري. `state` إحدى `ok` و`estimated` و`range` و`unavailable`. المجهول لا يُكتب صفراً أبداً، بل يُكتب سببه.

## ٥. فرعا التطبيق: ما يوجد في طرف واحد

الأرقام: v1.0.0 فيه 12 التزاماً بعد الجد (خلفية v2.619.0، ‏150 عملية). الحالي 9 التزامات (خلفية v2.635.0، ‏162 عملية). 262 ملفاً مختلفاً. عقد الحالي يحوي عقد v1.0.0 كاملاً ويزيد 12 عملية كلها `ops/*`.

### ٥-أ. ما استُبعد عمداً بوثيقة

المصدر الوحيد `A:docs/mobile-feature-coverage.md`، ومعه `A:docs/push-deep-links.md`:

| الأمر | النص | الأثر على النقل |
|---|---|---|
| الحضور الآني و`…/typing` | السطر 48 `NOT_APPLICABLE` والسطر 54 «بلا واجهة عمداً» | **لا يُعاد** إلا بقرار المالك |
| إدارة الدفع `push/admin/*` | السطر 29 `NOT_APPLICABLE` | لا يُعاد (v1.0.0 لا يبنيها أيضاً) |
| نقطة `health` | يُستدل بها عبر app-config عند الحاجة | تُستعمل عند الاستئناف؛ توسعة لا إحياء ملغى |
| مزود الدفع | السطر 28 و56 `BLOCKED_EXTERNAL_CONFIG` | تأجيل لا إلغاء؛ الوثيقة نفسها تنتظر المزود |

### ٥-ب. في v1.0.0 وحده

«لا» في عمود العمد تعني: غائب بلا وثيقة، لأن الفرع الحالي لم يره.

| # | الميزة | ملفات v1.0.0 | عمداً؟ | القرار |
|---|---|---|---|---|
| 1 | بصمة Android تعمل فعلاً | `MainActivity.kt` ‏(`FlutterFragmentActivity`)، `values*/styles.xml`، `appcompat` في `build.gradle.kts` | لا | **يُنقل أولاً** (إصلاح) |
| 2 | مزود FCM عبر `--dart-define` | `lib/core/push/{fcm_push_provider,firebase_env,firebase_push_boot,messaging_adapter,push_message}.dart`، `lib/app/bootstrap/push_coordinator.dart`، `NotificationChannels.kt`، `firebase.defines.example.json` | مؤجل بوثيقة | يُنقل؛ يبقى معطلاً بلا قيم |
| 3 | روابط عالمية | `lib/core/links/deep_link.dart`، `lib/app/bootstrap/navigation_inbox.dart`، `Runner.entitlements`، `AppIdentity.xcconfig`، مرشح `autoVerify` | مؤجل بوثيقة | يُنقل |
| 4 | هوية وتوقيع ونسخ احتياطي | `build.gradle.kts`، `key.properties.example`، `res/xml/{backup_rules,data_extraction_rules}.xml`، `app_identifiers.dart`، أسماء معربة | لا | يُنقل |
| 5 | أيقونات وشاشة بدء | `tool/generate_brand_assets.py`، `mipmap*`، `AppIcon`، `LaunchImage` | لا | يُنقل المولد؛ الرسم يُعاد بهوية الحالي |
| 6 | خط CI ينتج AAB وiOS | `.github/workflows/app.yml` | لا | يُدمج مع `ci.yml` في ملف واحد |
| 7 | فحص الصحة عند الاستئناف | `lib/app/bootstrap/resume_coordinator.dart`، `HealthStatus` في `app_config_repository.dart` | انظر ٥-أ | يُنقل |
| 8 | مزامنة تعمل فعلاً | `lib/features/modules/sync_scheduler.dart`، زيادات `sync_engine.dart` | لا | يُنقل |
| 9 | تحديث يتوقف في الخلفية | `lib/core/ui/visible_poller.dart` | لا | يُنقل |
| 10 | تحديث المحادثة بالمؤشر | `lib/features/messages/live_events.dart`، `dm …/since` | لا | يُنقل بلا «يكتب الآن» |
| 11 | توسيع مجموعة قائمة | `groups/{id}/participants`، `NewGroupScreen(forkFrom)` | لا | يُكتب بتصميم الحالي |
| 12 | تثبيت العناصر | `prefs_screen.dart` | لا | يُكتب؛ المستودع موجود بلا واجهة |
| 13 | رابط الدعم وتلميح إصدار أحدث | `_AppAboutCard`، `softUpdateAvailable`، `supportUri` | لا | يُنقل |
| 14 | تقريري اليومي حسب الأيام | نداء `work/daily-report` | لا (جزئي عبر `reports/daily?scope=mine`) | يُنقل ما ينقص |
| 15 | سبب منع الإجراء من الخادم | `lib/core/ui/eligibility.dart`، نصوص الحضور | لا | يُنقل |
| 16 | شاشة نسخ السجل | `versions_screen.dart` | لا | **لا**: موجود في `record_extras` |
| 17 | بطاقة الحضور | `attendance_card.dart` | لا | الحالي يغطيها؛ تؤخذ الموافقة لكل ضغطة وأسباب الرفض |
| 18 | بطاقات المال والجرد والتذاكر والعهدة | `lib/features/{finance,inventory,…}` | لا | **لا**: الحالي يغطيها بتصميمه |
| 19 | حقن للاختبار | `location_source.dart`، `AppContainer.custom` | لا | يُنقل |
| 20 | وثائق المالك | `docs/OWNER_SETUP.md`، توسعات `release-checklist`، `security`، `push-deep-links` | لا | يُنقل بعد مراجعة الأرقام |
| 21 | حراس الحوكمة وجرد العقد | `test/governance_test.dart`، `contract_snapshot_test.dart` | لا | يُنقل |
| 22 | الحضور الآني و«يكتب الآن» | `live_events.dart`، نداءات `typing` و`presence` | **نعم** (٥-أ) | لا يُنقل |

### ٥-ج. في الفرع الحالي وحده (كله يبقى)

| الميزة | الملفات |
|---|---|
| طبقة التصميم المعتمدة | `lib/design/*`، `tool/gen_design.py`، الخطوط |
| قوائم بوجوه متعددة ومنتقي مراجع | `lib/features/modules/{faces,faces.g,record_view}.dart` ومنتقي المراجع |
| مراكز التشغيل | `lib/features/ops/*`: المسارات، النشاط، الفريق، المؤشرات، التكاملات، الأمان |
| أدوار القنوات وغلاف محادثة موحد | `lib/features/channels/*` |
| مرفق التعليق ومرفق الرسالة | نداءا `comments/{id}/attachment` و`dm/messages/{id}/attachment` |
| بث «اسأل Hub» بمراحله | `lib/features/ask/*`، `send(onEvent:)` |
| أخطاء الحقول بشكلها الصحيح | `lib/core/errors/api_exception.dart` (**شكل v1.0.0 القديم لا يُؤخذ**) |
| اختبارات الشاشات | `test/widget/{screens,work_screens,live_and_ops}_test.dart` |

## ٦. خطة الجلب ملفاً ملفاً

فحص الدمج أُجري بـ`git merge-file` على نسخ خارج المستودع. الرقم عدد التعارضات.

**أ. يؤخذ من v1.0.0 كما هو** (الحالي لم يمسه منذ الجد):
`.gitignore`، `android/app/build.gradle.kts`، `AndroidManifest.xml`، `MainActivity.kt`، `styles.xml` ×2، `launch_background.xml` ×2، ملفات xcconfig، `project.pbxproj`، `Info.plist`، `account_state.dart`، `launch_controller.dart`، `app_identifiers.dart`، `push_registrar.dart`، `sync_engine.dart`، `app_config_repository.dart`، `bootstrap_repository.dart`، `notification_repository.dart`، `prefs_repository.dart`، `governance_test.dart`، ووثائق `environments` و`offline-sync` و`push-deep-links` و`release-checklist` و`security`. و`test/fakes/fakes.dart` يندمج بلا تعارض.

**ب. دمج يدوي صغير:** `app.dart` ‏(1)، `app_scope.dart` ‏(2)، `app_router.dart` ‏(2)، `api_client.dart` ‏(1: يبقى SSE الحالي)، `launch_gate_screen.dart` ‏(1)، `pubspec.yaml` ‏(1)، `module_repository.dart` ‏(1)، `sessions` ‏(1)، `scanner` ‏(3)، `tracking` ‏(2)، `diagnostics` ‏(2)، `contract_snapshot_test.dart` ‏(4).

**ج. لا يُدمج، بل يُكتب السلوك في تصميم الحالي:** `messages_screens` ‏(12)، `comments_panel` ‏(10)، `attachments_panel` ‏(6)، `record_screen` ‏(6)، `my_work_screen` ‏(6)، `module_list_screen` ‏(5)، `dm_repository` ‏(5)، `account_screen` ‏(4)، `comment_repository` ‏(4)، `home_screen` ‏(3)، `notifications_screen` ‏(2)، و`ask_*` و`inventory_*` (أُنشئا في الطرفين).

**د. يبقى الحالي دون سواه:** `contracts/*`، و`api_exception.dart`، و`lib/design/*`.

**هـ. النصوص:** v1.0.0 يضيف 322 مفتاحاً غير موجود في الحالي، و38 مفتاحاً أُضيف في الطرفين، منها 27 بنص مختلف: يبقى نص الحالي. يُضاف المستعمل فعلاً فقط ثم يُولَّد `l10n`.

**و. الإصدار:** للفرعين مدخلان مختلفان باسم v0.3.0 ومدخلان باسم v0.4.0. رقم البناء في v1.0.0 هو `+10` وفي الحالي `+5`، فلا يقبل Android ترقية من الأول إلى الثاني. الإصدار الموحد لا يقل عن `1.1.0+11`.

**ترتيب التنفيذ:**

| خ | الدفعة | الملفات | تعتمد على |
|---|---|---|---|
| 0 | رقم الإصدار الموحد وسجل التغييرات | `VERSION`، `pubspec.yaml`، `README.md`، `CHANGELOG.md` | قرار المالك |
| 1 | المنصة الأصلية والبصمة وحراسها | المجموعة (أ) الأصلية، `governance_test.dart` | 0 |
| 2 | الهوية والتوقيع والنسخ الاحتياطي والأيقونات وCI | `build.gradle.kts`، المولد، `app.yml` | 1، ورسم الأيقونة |
| 3 | الحقن والاستئناف وصندوق الروابط | `app_scope.dart`، `launch_controller.dart`، `resume_coordinator.dart`، `navigation_inbox.dart`، `deep_link.dart` | 1 |
| 4 | الدفع | `lib/core/push/*`، `push_coordinator.dart`، `NotificationChannels.kt`، `firebase_*` في pubspec | 3 |
| 5 | المزامنة بلا اتصال | `sync_scheduler.dart`، `sync_engine.dart` | 3 |
| 6 | المؤقت المرئي والجلب بالمؤشر وتوسيع المجموعة والتثبيت والدعم وأسباب المنع | ملفات المجموعة (ج) يدوياً | 3 |
| 7 | الاختبارات والوثائق وجرد العقد | حزم v1.0.0 تُعاد كتابتها على مستودعات الحالي | كل ما سبق |

## ٧. عيوب وُجدت

### تطبيق Hub (الفرع الحالي)

| # | العيب | الموضع |
|---|---|---|
| 1 | `MainActivity` ترث `FlutterActivity`، وحزمة `local_auth` تشترط `FlutterFragmentActivity` على Android: قفل البصمة لا يعمل | `android/…/MainActivity.kt:5` |
| 2 | رابط يصل قبل الدخول أو قبل فتح القفل يُنفذ فوراً، ثم تبتلعه إعادة التوجيه | `lib/app/app.dart:83-87` |
| 3 | الخبيئة بلا اتصال لا تُملأ: `syncModule` بلا أي مستدعٍ، والقراءة منها وحدها موصولة. الوثيقة تقول `IMPLEMENTED` | `lib/core/sync/sync_engine.dart:49`، `lib/features/modules/module_list_screen.dart:123` |
| 4 | الدفع مثبت على مزود غير مهيأ، والتسجيل يُطلب من نجاح شاشة الدخول وحدها لا عند استعادة جلسة | `lib/app/di/app_scope.dart:92`، `lib/features/auth/login_screen.dart:83` |
| 5 | إعادة تحميل كاملة كل 12 ثانية بمؤقت لا يتوقف والتطبيق في الخلفية | `lib/features/messages/messages_screens.dart:209`، `lib/features/channels/channel_screens.dart:278` |
| 6 | **التتبع:** مفتاح التكرار يُولد من جديد في كل محاولة خلاف التعليق فوقه؛ فإعادة الإرسال بعد مهلة قد تكرر النقاط (في الفرعين) | `lib/features/tracking/tracking_screen.dart:106-120` |
| 7 | **التتبع:** إرسالان متزامنان (20 نقطة مع مؤقت) يرسلان الدفعة نفسها ثم يحذف كل منهما من أول القائمة | السابق، `:102` و`:113` |
| 8 | **التتبع:** إنهاء الجلسة يمسح النقاط المعلقة ولو فشل الإرسال الأخير بصمت | السابق، `_end()` عند `:122-145` |
| 9 | إصدار Android يُوقَّع بمفتاح التطوير بلا تنبيه، و`allowBackup` غير معطل | `android/app/build.gradle.kts:36`، `AndroidManifest.xml` |
| 10 | اختيار «فاتح» على جهاز فاتح يُعرض «حسب النظام»: الوضع يُستنتج من السطوع | `lib/features/profile/account_screen.dart:255` |
| 11 | موافقة الموقع تبقى مفعلة بعد التسجيل، والتعليق يقول لكل تسجيل | `lib/features/workday/workday_screen.dart:30` |
| 12 | أهلية العرض والشراء تُستنتج من نصوص حالة عربية في العميل؛ الخادم يعيد الفحص، لكن تغيير نص يخفي الزر | `lib/features/records/record_extras.dart:22-24` |
| 13 | أيقونة Flutter الافتراضية ما زالت في الحزمة | `android/app/src/main/res/mipmap-*` |

### ويب Hub

| # | العيب | الموضع |
|---|---|---|
| 14 | الرسم وجدوله وتلميحه يقصرون على خانتين: الخانة الثالثة للدينار تضيع | `public/js/lds.js:11`، `resources/views/lds/chart.blade.php:17` |
| 15 | 26 قالباً (63 نداء) تكتب أرقاماً بخانتين ثابتتين دون النظر للعملة | `number_format(…, 2)` في `resources/views` |
| 16 | جمع المال وتحويله يمران بـ`float` | `app/Support/helpers.php:2780-2920` و`hub_num` عند `:3636` |
| 17 | عمود الصفر أو الغياب يُرسم بارتفاع ظاهر | `design/kit/kit.js:103` |
| 18 | قسمة على مجموع قد يكون صفراً | `design/kit/kit.js:77` |
| 19 | عنوان الجدول البديل عربي ثابت في القالب، فلا يصلح للإنجليزية | `resources/views/lds/chart.blade.php:15` |

### Premier (لا تُنقل كما هي)

| # | العيب | الموضع |
|---|---|---|
| 20 | المختصر على الويب يقطع (1,999,999 تُكتب 1.9M) وعلى الجوال يقرّب (2.0M): رقمان لقيمة واحدة | `P:backend/resources/js/lib/money.js:180`، `P:mobile/lib/core/money.dart:193` |
| 21 | سماحية مطابقة الجسر مختلفة: `0.0000005` على الويب و`0.0001` على الجوال | `P:…/lib/waterfall.js:69`، `P:mobile/lib/core/waterfall.dart:94` |
| 22 | الجوال موثق بلا نسخة مبنية على جهاز | `P:mobile/README.md:79` |

## ٨. قرارات المالك

1. **رقم الإصدار الموحد للتطبيق.** المقترح `1.1.0+11`.
2. **رسم الأيقونة.** المقترح علامة الحالي (`lib/design/art.dart`) لا رسم v1.0.0 بلونه القديم.
3. **الحضور الآني و«يكتب الآن».** مستبعدان بوثيقة. المقترح إبقاؤهما خارجاً.
4. **مدخلات المتجر:** معرفات الحزمة، نطاق الروابط، مشروع Firebase، مفاتيح التوقيع. الكود يعمل بدونها ويقول «غير مهيأ».
5. **قاعدة الرقم المختصر.** المقترح التقريب مع إظهار القيمة الكاملة باللمس، ومنع الاختصار حيث تُطابق المبالغ.
6. **السؤال الصوتي من الجوال.** يحتاج مساراً في الخادم وسياسة حفظ للصوت.
7. **المكتب الافتراضي على الجوال والويب.** المقترح عدم نقله (three.js ورسام خاص).

## ٩. دفعات نقل من Premier

| دفعة | المحتوى | الملفات المصدر | الوجهة | التبعيات | ما يمنعها على PHP 8.2 / Laravel 12 |
|---|---|---|---|---|---|
| F1 | قلب التطبيق: خطوات §٦ من 0 إلى 3 | `V1:` | `A:` | قرار 1 | لا شيء |
| F2 | رقم واحد: منسق، حالات، partial، إصلاح 14 و15 و19 | `figureText.js`، `lib/metric.js`، `lib/money.js`، ‏`figure/*` | `H:` منسق PHP وpartial و`lds.js`، ثم `A:lib/design` | قاعدة المال من فريق المال | `bcmath` غير مضمونة على خادم Hub (`H:app/Models/QuoteLine.php:55`) وليست في `composer.json`؛ يُكتب المنسق على `brick/math` 0.14.8 الموجودة في `composer.lock` |
| F3 | نهر وسقوط وجسر على الويب | `current/{river,falls,streams,parts}.js`، `lib/waterfall.js` واختباراتها | `H:design/kit/` | F2 ومصدر بيانات مالي | لا شيء؛ CSP يمنع السكربت المضمن فيُحترم |
| F4 | الدفع والمزامنة وبقية §٦ من 4 إلى 7 | `V1:` | `A:` | F1 | لا شيء |
| F5 | نهر وسقوط وأعمدة على الجوال | `P:mobile/lib/ui/kit/draw/*`، `core/waterfall.dart` | `A:lib/design/viz_money.dart` | F2، ومسار `mobile/v1` للمال | مسارات جديدة وتحديث لقطة العقد عمداً |
| F6 | شاشات المال التنفيذية والتوقع والرؤى على الجوال | تُكتب من جديد بروح `finance_page`، `cash_flow_screen`، `outlook_screen`، `insights_screen` | `A:lib/features/finance*` | فرق المال والتوقع | تنتظر محرك الأعمال |
| F7 | «اسأل عن هذا»، الصوت، تقارير الأعطال، التنزيل المؤقت، الجواب القديم بعمره | `models/ask_about.dart`، `core/voice.dart`، `platform/fault_reporter.dart`، `data/{downloads,last_answers}.dart` | `A:` ومسارات `H:` | بوابة AI المركزية | مسارات جديدة |

اختبارات القبول المشتركة: العربية والإنجليزية، واتجاها الكتابة، والفاتح والداكن، وبيانات كثيفة وفارغة وناقصة وقديمة وبلا اتصال، وتقليل الحركة، والدينار بثلاث خانات، وقيمة مجهولة لا تُكتب صفراً.
