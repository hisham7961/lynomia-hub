# ٠١ — المصادر: أودو والموصِّلات والمزامنة والنسيج والجودة

> فريق الجرد 01 · لقطة Premier `bcbd06372` (قراءةً فقط) · Hub عند `VERSION` 2.635.0.
> مسارات Premier نسبةً إلى `backend/`، ومسارات Hub نسبةً إلى جذر المستودع. الصفوف التفصيلية في `matrix/01.tsv`.
> كلُّ ما هنا **قراءةٌ ساكنة للكود**: لم يُشغَّل اختبارٌ ولا أمرٌ في أيٍّ من المشروعين. «له اختبار» تعني أنّ ملفَّ
> الاختبار موجودٌ ويتناول القدرة، لا أنّه شُغِّل هنا.

## ٠. الخلاصة

1. **Hub نافذةٌ حيّة على أودو، وPremier مرآةٌ كاملة له.** لا جدولَ في Hub يحمل أمرَ بيعٍ أو فاتورةً أو سطراً مستورداً من أودو.
2. **لا يكتب Hub في أودو.** لكنّ الحاجز اختبارٌ يمسح نصَّ ملفٍّ واحد، لا فحصٌ وقتَ التشغيل (العيب H1).
3. **القرار المقترح:** يبقى اتصالُ Hub وشاشاتُه ويُوسَّع، ويُنقل إليه من Premier: طبقةُ العميل للقراءة فقط، ثم محرّكُ
   المزامنة، ثم المرآة بجداولَ **مسبوقةٍ بـ`odoo_`**، ثم الاكتمال والحداثة. وتأتي Connect وFabric بعدها.
4. **النقل ليس نسخاً.** في Premier ثلاثةُ افتراضاتٍ لا تصحّ في Hub: PostgreSQL، وعاملُ طوابير (Horizon)، وتخزينُ الوقت بـUTC.
5. الحدُّ الأدنى المغلق لاستيراد المبيعات نحو **٦١ ملفاً / ١١٬٦٠٠ سطر**، ينزل إلى نحو **٤٨ ملفاً / ٨٬٩٠٠ سطر** إذا
   استُعملت حراسةُ الشبكة والتنقيح القائمتان في Hub (§٤).

## ١. الخريطة

### ١-١ Hub

| الموضوع | الملفات |
|---|---|
| المسارات | `routes/web/odoo.php` (ربط الشريك، شاشة المشروع، القنوات)؛ `routes/web/admin.php:113-132` (الاتصالات، webhooks، hooks)؛ `routes/web/admin-platform.php:34` |
| عميل أودو | `app/Support/Ops/Odoo.php` — JSON-RPC وحده، قراءةٌ حيّة بكاش ١٠ دقائق، بلا تخزين |
| المتحكّمات | `app/Http/Controllers/Web/{OdooController,OdooConnectionController}.php` |
| الاتصال | `app/Models/OdooConnection.php`، `app/Casts/EncryptedOrPlain.php`، هجرة `2026_08_02_000003_create_odoo_connections.php`، والافتراضي في إعدادات `odoo.*` |
| العرض | `resources/views/odoo/project.blade.php`، `partials/odoo_card.blade.php`، `partials/odoo_channels_card.blade.php`، `integrations/odoo.blade.php` |
| مركز التكاملات | `app/Support/Ops/{Integrations,ConnectionProbe}.php`، `IntegrationController`، `N8nController` |
| الخطّافات | واردة: `InboundHookController` (`POST /hook/{token}`)؛ صادرة: `WebhookController` و`hub:outbox` |
| الجودة | `app/Support/Insights/DataQuality.php`، `QualityController`، `hub:quality-snapshot` |
| Mdm | `app/Support/Mdm/*` — إدارةُ **أجهزة** (Intune/Jamf)، مراقبةٌ فقط |
| الاختبارات | `tests/Feature/Odoo*Test.php` (٥)، `IntegrationCenterTest`، `InboundHookRound5Test`، `InboundHookReplayRejectedTest`، `DataQualityCenterTest`، `tests/Concerns/FakesOdoo.php` |

### ١-٢ Premier

| المجلد | الحجم | ما يفعله |
|---|---|---|
| `app/Domain/Odoo` | ٥٢ ملفاً / ١٣ ألف سطر | عميلٌ للقراءة فقط بثلاثة بروتوكولات، سجلُّ النماذج والحقول، قدراتُ الخادم، الموافقة على المضيف، الشبكة الخاصة، عمر المفتاح |
| `app/Domain/Sync` | ٥٦ / ٩ آلاف | `SyncRunner` و٣٣ مُحوِّلاً، نقاط التوقّف، الاكتمال، التصالح، الحداثة |
| `app/Domain/Connect` | ٢٤٣ / ٢٩ ألفاً | موصِّلاتٌ يصفها بيانٌ (`resources/connect/*.php`): حسابات، أسرار، قراءات، خطّافات، ملفات، بانٍ للموصِّلات |
| `app/Domain/Fabric` | ١٢٧ / ١٢ ألفاً | حقائقُ المصادر غير أودو بكلّ نسخها، الهوية، السلطة، التضارب، النسب، الثقة |
| `app/Domain/Quality` | ٥٩ / ١٠ آلاف | نحو أربعين فحصاً لسلامة **المرآة** والمصادر |

الأوامر: `odoo:*` (١١)، و`premier:connect-due` و`connect-rights` و`connect-files-clear` و`fabric-clear`.
المهام: `RunOdooSyncCycle`، `SyncOdooStep`، `RunPostSyncPasses`، `VerifySyncCompleteness`، `RefreshOdooCapabilities`، `ReconcileOdooFinancials`، `WorkOutQualityFindings`.
الاختبارات: `tests/Feature/Odoo` (٣٠)، `tests/Feature/Sync` (٣١)، `tests/Feature/Quality` (٩)، `tests/Unit/Odoo` (٥)، `tests/Feature/Enterprise/*`، وحُرّاس `tests/Architecture`.

**حدُّ الإثبات في Premier:** وثيقتُه `docs/ODOO_INTEGRATION.md` §١ تقول إنّ المستودع نفسه لم يتصل بخادم أودو حقيقي،
وإنّ الاختبارات على مزوّدٍ وهميّ وردودٍ بشكل أودو 19. و`resources/connect/proof/*.json` (٥١ ملفاً) تُثبت أنّ بيان الموصِّل
قُرئت به **إجاباتٌ مصنوعة**، لا حسابٌ حيّ. فلا تُعرض موصِّلات المتاجر في Hub «جاهزة» على هذا الأساس.

## ٢. الأجوبة المطلوبة

### ٢-١ كيف يُمثَّل كلُّ شيء

| السؤال | Hub | Premier |
|---|---|---|
| الاتصال | `odoo_connections` بـUUID: عنوان، قاعدة، مستخدم، مفتاح، فعّال، آخر نجاح، آخر إصدار | `odoo_connections` برقم: البروتوكول، المهلات، التوازي، الصفحة، القاطع، الصحة، القدرات، أول مزامنة، الإيقاع، نسخة الأرقام |
| حسابات متعددة | نعم. افتراضيٌّ من الإعدادات + صفوف. المحذوف أو المعطّل يُظهر خطأً ولا يسقط صامتاً إلى الافتراضي | نعم. `ProviderFactory::for($connection)` يبني لكل حسابٍ عميلَه وقاطعَه وحدودَه |
| شركات متعددة | **لا.** لا يُرسل `allowed_company_ids` ولا يفلتر `company_id` | نعم. جدول `companies` يُكتشف من `res.company`، و`allowed_company_ids` يُرسل دائماً، وبعض النماذج تُقرأ شركةً شركة |
| حفظ الاعتماد | تشفير عبر `EncryptedOrPlain`، ولا يعود إلى الشاشة، وله اختبار | تشفير + آخر أربعة أحرف + تاريخ انتهاء وتذكير، مخفيّ في النموذج، يُفكّ في العميل وحده |
| المزامنة التدريجية | لا توجد | نافذة `write_date` من آخر نقطةٍ ناقص ١٠ دقائق، بترتيب `write_date, id` |
| الاستئناف | لا يوجد | داخل التشغيل الواحد بالثانية ومعرّفاتها. **موضعُ الصفحة لا يُخزَّن**: قطعُ الاستيراد الأول يعيد الخطوة من بدايتها (بلا تكرارٍ للصفوف) |
| الإعادة | لا إعادة؛ قاطعٌ داخل الطلب الواحد | إعادةٌ بتراجعٍ في العميل، قاطعٌ لكل حساب، وتمييزُ العطل العابر من الثابت |
| القراءة فقط | اختبارُ مسحٍ نصّي (`OdooReadPathGuardTest`) | قائمةُ طرقٍ مسموحة وقتَ التشغيل + سجلُّ نماذج + فحصُ جسم الطلب + عقدٌ بلا دالة كتابة + سؤالُ أودو عن حقوق المفتاح (`ReadOnlyRights`) |
| هوية السجل | `meta.odoo_partner_id` بلا معرّف اتصال؛ وحقولُ `odoo_id` يدوية | فريدٌ على `(odoo_connection_id, odoo_id)` في كل جدول مرآة، ومفتاحٌ محليّ مع الأصلي بجانبه |
| الأصل والحداثة | `at` (ساعةُ الكاش) في البطاقة، و`approx` عند بلوغ الحدّ | `synced_at`، `odoo_write_date`، `removed_at`، `sync_checkpoints`، فحوص اكتمال، `Freshness` بأربع حالات؛ وفي Fabric سجلُّ كلّ نسخةٍ ومن قرأها |

### ٢-٢ هل يكتب Hub في أودو؟

لا. النداءات في `app/Support/Ops/Odoo.php` هي `authenticate` و`version` و`search_read` و`search_count` و`read_group` فقط،
ولا نداءَ `jsonrpc` خارج هذا الملف. ما يكتبه Hub هو **في Hub**: `meta.odoo_partner_id` و`meta.odoo.conn` و`meta.odoo.channels`،
وراء `hub_can(…,'e')` و`hub_scope`، واختيارُ الخادم للمالك وحده.
البوّابة الوحيدة اختبارٌ: `call()` عامّةٌ تقبل أيَّ اسم طريقة (`Odoo.php:222`).

### ٢-٣ أين تُحفظ المبيعات المستوردة

| | أوامر البيع | السطور | الفواتير | سطورها | الدفتر والتحصيل |
|---|---|---|---|---|---|
| **Hub** | لا يوجد | لا يوجد | لا يوجد | لا يوجد | لا يوجد |
| **Premier (أودو)** | `sales_orders` | `sales_order_items` | `invoices` (العملاء والمورّدون بحسب `move_type`) | `invoice_items`، `invoice_taxes` | `accounting_entries`، `accounting_entry_lines`، `payments`، `accounting_reconciliations` |
| **Premier (غير أودو)** | `fabric_orders` | `fabric_order_lines` | — | — | `fabric_refunds`، `fabric_payouts`، `fabric_ledger_lines` |

جداولُ Hub القريبة ليست استيراداً: `quotes`/`quote_lines` عروضُه هو، و`fin_documents` مستنداتُه المالية.
وفي Premier **مخزنان للمبيعات** (المرآة والنسيج) يربطهما `Fabric/Reconcile/OneSale` عند ثبوت الرابط فقط.

## ٣. أسماء متشابهة ومعانٍ مختلفة

| الاسم | في Hub | في Premier |
|---|---|---|
| `companies` | الشركة القانونية المملوكة | صورةُ `res.company`؛ الكيان القانوني هناك هو `legal_entities` |
| `products` | كتالوج أجهزة وأصول (علامة، طراز) | أصنافُ البيع في أودو |
| `currency_rates` | سعرٌ يُدخله المالك من/إلى | أسعارُ أودو لكل حساب |
| `odoo_connections` | عنوانٌ ومفتاح | حسابٌ بحالته وقدراته وإيقاعه |
| MDM | إدارة الأجهزة | لا يوجد بهذا الاسم؛ البيانات المرجعية في `Fabric/Identity` |
| جودة البيانات | نقصُ حقولٍ في سجلات Hub | سلامةُ المستورَد ومطابقتُه للمصدر |
| القناة | عدسةُ أودو: فريق، يومية، وسم، موقع | مصدرٌ له حساب في `connect_sources` |
| الموصِّل | بطاقةٌ في مركز التكاملات | بيانٌ بإصدارٍ ودليل |
| الخطّاف الوارد | رابطٌ عام يخزّن الحدث | رسالةٌ مربوطة بحساب، تُتحقَّق ثم تُعالَج |
| الفاتورة | `fin_documents` يملكها Hub | صورةٌ لا تُحرَّر |
| الاستيراد | جدولٌ إلى وحدة (`ImportController`) | كشفُ بنكٍ أو ملفُّ مصدر (`Connect/Files`) |

الجداول الأربعة الأولى **تصادمُ اسمٍ حقيقي** بين القاعدتين. لذلك تأخذ المرآة السابقة `odoo_` ولا تُدمج في جداول Hub.

## ٤. أصغر مجموعة مغلقة لاستيراد المبيعات

الإغلاقُ المتعدّي الخام لـ`SyncRunner` هو ١٤٩٣ ملفاً، لأنّ النماذج تجرّ القانون والذكاء والقوى العاملة. الحلّ أن **تُكتب
النماذج في Hub** ولا تُنقل. عندها تبقى:

- **العميل:** `Odoo/{OdooClient,MethodAllowlist,ModelRegistry,OdooProtocol,ProviderFactory,CapabilityDiscovery,CircuitBreaker,ReadOnlyRights,ReleaseNames,ServerIdentity}.php`، `Contracts/OdooProvider`، `DTO/OdooPage`، `Exceptions/*`، `Providers/LiveOdooProvider`، `Wire/{OdooWire,Json2Wire,JsonRpcWire,VersionQuestion}`، `Support/{OdooErrorDiagnostics,RedirectDestination}`، و`Support/Breaker` (تحت `app/Domain/Support`).
- **المحرّك:** `Sync/{SyncRunner,MirrorWrite,CompletenessVerifier}.php`، `Sync/Support/{OdooValue,ReferenceResolver,CountryCodes}.php`.
- **المُحوِّلات:** `Mapper`، `BaseMapper`، `CompanyMapper`، `CurrencyMapper`، `PartnerMapper`، `ProductMapper`، `SalesOrderMapper`، `SalesOrderLineMapper`، `InvoiceMapper`، `InvoiceLineMapper`.
- **تُكتب جديدةً في Hub:** نماذجُ المرآة، و`MapperRegistry` مختصر، و`sync_checkpoints` و`sync_jobs` و`sync_runs` و`sync_errors` و`odoo_capabilities` و`sync_completeness_checks` وجدولُ ربط الشركات.
- **لا تُنقل** لأنّ في Hub مقابلَها: `HostGuard` و`AuthorizedHosts` و`PublicAddress` و`WayOut` (← `hub_outbound_ok` و`hub_resolve_pin`)، و`Redactor`.
- **تُؤجَّل:** `XmlRpcWire`، `PrivateNetwork/*`، `HostApprovals`، `FirstReading`، `AccountVersion`، `AccountHealth`.
- **لا حاجة إليها:** `MockOdooProvider` و`FixtureStore` و`DemoDatasetGenerator`؛ في Hub `FakesOdoo`.

المُحوِّلات تستدعي أيضاً وحدات القياس والخطط والمواقف الضريبية؛ تُحفظ أرقامُها الأصلية ويبقى الربطُ فارغاً حتى الدفعة ٥.

## ٥. ما يمنع النقل المباشر

| المانع | الدليل | المعالجة |
|---|---|---|
| **PostgreSQL فقط** | `MirrorWrite` (`ON CONFLICT … IS DISTINCT FROM`)، `AccountVersion::raise`، `AccountHealth::write`، `PostSyncPasses::relinkReferences` (`UPDATE … FROM`)، وفهارسُ جزئية وقيودُ `~` ومُطلِقات في هجرات Connect وFabric | إعادةُ كتابةٍ بـ`upsert` ومقارنةٍ في PHP؛ وكلُّ دفعةٍ خضراء على SQLite وMySQL |
| **Horizon وسلاسل المهام** | `SyncOdooStep` مهلتُها ١٨٠٠ ثانية، و`RunOdooSyncCycle` يبني `Bus::chain` | أمر `hub:odoo-sync` محدودُ الزمن تحت المجدول، يستأنف من **مؤشّرٍ مخزَّن** |
| **`UniqueJobSkipped` غير موجود في Laravel 12 المثبَّت** | `RunOdooSyncCycle.php:23,139`، `SyncController.php:39` | لا يُنقل هذان الملفان |
| **المنطقة الزمنية** | Premier `config/app.php:68` = `UTC`؛ Hub `config/app.php:8` = `Asia/Kuwait` | نافذةُ `write_date` تُبنى وتُخزَّن بـUTC صراحةً، وإلا انزاحت ثلاث ساعات وضاعت تعديلات. له اختبارٌ إلزامي |
| **`DROP TABLE` داخل المعاملة** | `SyncRunner.php:382,512` | في MySQL يُنهي المعاملة ضمناً؛ يلزم `DROP TEMPORARY TABLE` أو جدولٌ دائم للمرئيّ |
| **المعرّفات** | bigint مقابل UUID | المرآة بمفتاحٍ يتبع اصطلاح Hub، ورقمُ أودو عمودٌ مستقل |
| **ثوابتٌ مُنمَّطة (PHP 8.3)** | ٥ ملفات في Fabric؛ لا شيء في Odoo وSync وConnect وQuality | حذفُ النوع عند النقل |
| `array_any/all/find` (PHP 8.4) | ملفان في Odoo، واحد في Sync، ٤٥ في Connect، ١٧ في Fabric | تعمل عبر `symfony/polyfill-php84` الموجود في `composer.lock` عند Hub |
| **التنطيق** | Premier يعزل بـ`CompanyContext` | كلُّ قارئٍ يمرّ بـ`hub_scope` و`hub_can` و`hub_field_mode` عبر شركة Hub المربوطة |

ويُغيَّر `User-Agent` القديم (`PremierDashboard/1.0`) في ملفات `Wire` الثلاثة.

## ٦. عيوبٌ وُجدت

كلُّها من قراءة الكود، ولم تُشغَّل لإثباتها؛ يُكتب لكلٍّ منها اختبارٌ يفشل أولاً.

### Hub

| # | الموضع | العيب | الأثر |
|---|---|---|---|
| H1 | `app/Support/Ops/Odoo.php:222` | `call()` عامّة بلا قائمة طرق. `OdooReadPathGuardTest` يفحص النداءات الحرفية في هذا الملف وحده | سطرٌ واحد في متحكّم يكتب في أودو والحزمةُ خضراء |
| H2 | `app/Support/Ops/Odoo.php:275` | أيُّ خطأٍ في قراءة `sale.order` يصير مبيعاتٍ = ٠، ويُكاش عشر دقائق | رفضُ الصلاحية وانقطاعُ الشبكة يُعرضان «لا مبيعات» |
| H3 | `app/Support/Ops/Odoo.php:249-263، 353-360` | يُجمع `amount_total` عبر العملات والشركات بلا تفريق | رقمٌ لا معنى له عند أكثر من عملة |
| H4 | `app/Support/Ops/Odoo.php:249، 345` | `out_invoice` وحده؛ إشعاراتُ الدائن `out_refund` لا تُطرح | «المفوتَر» أعلى من الحقيقة |
| H5 | `app/Http/Controllers/Web/OdooController.php:22، 94-110` | رقمُ الشريك يُحفظ بلا اتصاله، وتغييرُ خادم المشروع يُبقي الشريكَ ومراجعَ القنوات | أرقامُ شريكٍ آخر على الخادم الجديد |
| H6 | `app/Casts/EncryptedOrPlain.php:22` | عند فشل فكّ التشفير يُعاد النصُّ المشفّر كأنّه المفتاح | بعد تغيير `APP_KEY` يُرسل النصُّ المشفّر إلى أودو بدل خطأٍ واضح |
| H7 | `app/Support/Ops/Odoo.php:174-189` | نبضةُ الصحة `odoo` واحدةٌ لكلّ الاتصالات | خادمٌ سليم يستر خادماً ميتاً |
| H8 | `app/Models/{JournalEntry,LedgerAccount}.php:27، 26` | `odoo_id` عشريّ بثلاث منازل لمعرّف، بلا اتصال | لا يصلح هويةً |
| H9 | `app/Support/helpers.php:5094` | `monitor.allow_private` يرفع حراسة SSRF عن **كلّ** الوجهات | فتحُ أودو داخليّ يفتح كلَّ شيء |

### Premier (تُصحَّح عند النقل، ولا يُمسّ الأصل)

| # | الموضع | العيب |
|---|---|---|
| P1 | عمود `sync_checkpoints.backfill_oldest_date` | يقرؤه خمسةُ مواضع (`HistoricalCoverage.php:154`، `EntityBooks.php:461`، `MissingHistoricalPeriods.php:100`، `BooksMovedSince.php:38`، `SourcesStand.php:75`) **ولا يكتبه أيُّ كودٍ في التطبيق**؛ الاختبارات وحدها تكتبه |
| P2 | `config/odoo.php:152` و`SyncRunner.php:1029` | `backfill_years` يكتب تاريخاً مستهدفاً ولا يحدّ ما يُقرأ |
| P3 | `Sync/Mappers/SalesOrderLineMapper.php:62-67` | سطرٌ لم يصل أمرُه بعدُ يُتخطّى ولا يُمسك المؤشّر. يَعِد التعليقُ بالتقاطه في الدورة التالية، ولا يصحّ إن مضى أكثرُ من ١٠ دقائق بين كتابته وبدء خطوة السطور؛ فيغيب حتى تصالح الليل. والنمطُ نفسه في سطور الفواتير |
| P4 | `SyncRunner::after()/cursorOf()` | المؤشّرُ داخل التشغيل في الذاكرة وحدها، فالاستئناف بعد القتل يبدأ الخطوة من جديد |
| P5 | التصالح الليلي | يعيد قراءة كلّ نموذجٍ كاملاً لكلّ حساب؛ كلفتُه عالية على استضافةٍ مشتركة |

## ٧. قرارات المالك

| # | القرار | التوصية |
|---|---|---|
| ق١ | **التشغيل:** عاملُ طوابير دائم أم cron وحده؟ | البدء بـcron محدود الزمن؛ العاملُ شرطٌ قبل Connect |
| ق٢ | **ربطُ شركة أودو بشركة Hub:** من يقرّه؟ وما مصيرُ غير المربوط؟ | المالك يقرّه؛ غيرُ المربوط يُستورد ولا يراه إلا المالك |
| ق٣ | **بياناتُ العملاء الشخصية** (هاتف، بريد، عنوان) في المرآة | الاسمُ والبلد فقط في البداية |
| ق٤ | **هل تدخل فواتيرُ أودو أرقامَ Hub المالية؟** | لا؛ تبقى منفصلةً عن `fin_documents` وتُعرض بمصدرها، وإلا حُسب الإيراد مرتين |
| ق٥ | **قاعدة البيانات:** البقاء على MySQL أم PostgreSQL؟ | البقاء على MySQL، وإعادةُ تصميم مخزن Fabric عند دفعته |
| ق٦ | **صرامةُ الوجهات:** HTTPS وحده وإذنٌ خاص لكلّ اتصال؟ | نعم للاتصالات الجديدة؛ والقائمة تُنبَّه ولا تُقطع |
| ق٧ | **البيعُ نفسه في المتجر وفي أودو:** أيُّهما يُعدّ؟ | يُؤجَّل إلى دفعة Fabric، ولا يُجمع المصدران قبلها |

## ٨. ترتيب النقل

### الدفعة ١ — قراءةٌ محروسة (لا جداول جديدة، ولا انتظار لقرار)
- **الملفات:** `MethodAllowlist` و`Exceptions/*` و`OdooErrorDiagnostics` من Premier؛ تعديلُ `app/Support/Ops/Odoo.php` و`OdooController` و`EncryptedOrPlain` و`Integrations`.
- **العمل:** إصلاح H1–H7، كلٌّ باختبارٍ يفشل أولاً: قائمةُ طرقٍ وقتَ التشغيل، فصلُ العطل عن الصفر، مجاميعُ لكلّ عملة، طرحُ المرتجعات، ربطُ الشريك باتصاله، نبضةٌ لكلّ اتصال.
- **الموانع:** لا شيء جوهري. تغيّرُ أرقام البطاقات مقصودٌ ويُذكر في سجل الإصدارات.

### الدفعة ٢ — الاتصالُ والقدرات
- **الملفات:** `OdooClient`، `Wire/{OdooWire,Json2Wire,JsonRpcWire,VersionQuestion}`، `OdooProtocol`، `ProviderFactory`، `LiveOdooProvider`، `ModelRegistry`، `CapabilityDiscovery`، `ServerIdentity`، `ReleaseNames`، `ReadOnlyRights`، `CircuitBreaker` و`Breaker`.
- **الاعتماد:** الدفعة ١. **الجداول:** أعمدةٌ مضافة إلى `odoo_connections`، و`odoo_capabilities`.
- **الموانع:** استبدالُ حراسة الشبكة؛ ق٦.

### الدفعة ٣ — المرآةُ والمحرّك
- **الملفات:** `SyncRunner`، `MirrorWrite`، `Support/{OdooValue,ReferenceResolver,CountryCodes}`، المُحوِّلات العشرة.
- **الجداول:** `odoo_companies`، `odoo_partners`، `odoo_products`، `odoo_sales_orders`، `odoo_sales_order_lines`، `odoo_invoices`، `odoo_invoice_lines`، وجداولُ `sync_*`، وجدولُ ربط الشركات.
- **الجديد:** أمر `hub:odoo-sync`، مؤشّرٌ مخزَّن (P4)، وإمساكُ المؤشّر عند السطر اليتيم (P3).
- **الموانع:** SQL، والمنطقة الزمنية، و`DROP TABLE`؛ ق١ وق٢ وق٣.

### الدفعة ٤ — الاكتمالُ والحداثة والعرض
- **الملفات:** `CompletenessVerifier`، `SyncFailure`، وفحوصٌ مختارة من `Quality/Checks`: `StaleRecords` و`MapperFailures` و`SyncCompleteness` و`SkippedSyncRecords` و`DuplicateSourceIdentities`.
- **العمل:** شاشةُ صحة المزامنة، والفحوصُ مصدرٌ ثانٍ في مركز الجودة القائم، وبطاقاتُ القنوات تقرأ من المرآة. **الموانع:** ق٤.

### الدفعة ٥ — المحاسبةُ والتوريد والمخزون
- **الملفات:** بقيةُ `Sync/Mappers`، و`PostSyncPasses`، و`MirrorRepair`. **الاعتماد:** الدفعة ٣، ومخرجاتُ فرق المالية والمخزون.

### الدفعة ٦ — Connect
- **الملفات:** `Connect/{Manifest,Way,Reading,Runs,Registry,Contracts}` ثم `Hooks` ثم `Files` ثم `Build`، و`resources/connect`.
- **الموانع:** `legal_entity_id` ← شركة Hub؛ SQL؛ عاملُ طوابير (ق١). تُبدأ بموصِّلٍ واحد يُثبت على حسابٍ حقيقي.

### الدفعة ٧ — Fabric
- **الملفات:** `Fabric/{Datasets,Intake,History,Identity,Authority,Reconcile,Lineage,Trust}`.
- **الموانع:** أثقلُ اعتمادٍ على PostgreSQL (فهارسُ جزئية، مُطلِقات، jsonb)؛ ق٥ وق٧.

## ٩. ما لا يُنقل

`Horizon` ومسارات `sync-2..4`؛ `MockOdooProvider` ومولّد البيانات التجريبية؛ هجراتُ Premier كما هي؛ مفتاحُ `config('odoo.api_key')`
الاحتياطي (يخالف مبدأ Hub: لا سقوطَ صامت إلى اتصالٍ آخر)؛ وواجهاتُ Inertia. و`app/Support/Mdm` خارج هذا الدمج كلّه.

## ١٠. حدودُ هذا الجرد

- قُرئ محرّكُ المزامنة وعميلُ أودو والمُحوِّلات العشرة قراءةً مباشرة. أمّا Connect وFabric وQuality فقُرئت بنيتُها وهجراتُها
  وملفاتُها المحورية، لا كلُّ ملفٍّ فيها؛ وحالةُ موصِّلاتها في الجدول مبنيةٌ على ذلك.
- أعدادُ الملفات والأسطر من حسابٍ آليّ لجُمل `use`، وقد تزيد أو تنقص قليلاً عند النقل.
- «موثَّق بلا كود»: حدُّ سنوات الاستيراد (P2) ومدى التغطية التاريخية (P1).
