# تعليمات مشتركة لفرق الدفعة 7 (المصادر)

أنت مهندس في فريق يدمج كود Premier Dash داخل Lynomia Hub. صاحب المشروع أذن بقراءة كود Premier ونسخه إلى Hub، ومنع أي تعديل على الأصل.

- مصدر Premier: `/tmp/w/premier-src` للقراءة فقط. لا تكتب فيه ولا تشغّل منه شيئاً ولا تتصل بمستودعه.
- نسخة عملك: المسار المذكور لك، على فرعك المحلي. لا تعمل في `/home/user/lynomia-hub` ولا في نسخة فريق آخر. لا `git push` أبداً ولا اتصال بـGitHub، ولا نداء لأي خادم خارجي حقيقي.
- اقرأ أولاً في نسختك: `CLAUDE.md`، و`docs/integration/premier/CONTRACT.md` كله، وتقارير `docs/integration/premier/batches/{01-sources,06-sources2,04-platform}.md`، والجرد `docs/integration/premier/inventory/01*`، وصفوفك في `docs/integration/premier/matrix/`. ثم الكود القائم الذي تبني عليه واختباراته.
- أعد الاستعمال: `App\Support\Sources\Odoo\*`، `MirrorScope`، `MirrorFreshness`، `CompanyFeatures`، `AlertEngine`، `Remediation`، `SecurityPosture`/`SecurityFindings`، حارس العناوين القائم (`hub_outbound_ok`/`hub_resolve_pin` وما وراءهما)، `EncryptedOrPlain`، `KeyRotation` (إن وُجد في نسختك)، مركز الإعدادات (`config/hub_settings.php`). لا محرك ثانياً ولا جدولاً موازياً ولا حارساً ثانياً.
- الأصل يُنقل منطقه مع سطر `الأصل: premier-dash bcbd06372 <المسار>` في رأس الملف، ويُعاد كتابة ما يخص PostgreSQL محمولاً لـMySQL 8 وSQLite. راقب: ترتيب صريح دائماً، لا اعتماد على ترتيب مفاتيح JSON، `ONLY_FULL_GROUP_BY`، وطول النص.
- المال نصوص عشرية و`BigDecimal`، لا `float`. المجهول `null` بسببه لا صفر.
- Odoo وكل المصادر **للقراءة فقط**. ولا سر يُطبع أو يُسجَّل أو يعود إلى شاشة.
- كل قارئ: اختبار بمستخدم شركة أخرى، وبدور بلا الوحدة، وبقدرة مطفأة. وأثبت أن الاختبار الأمني يسقط بلا الحارس (أزله وشغّل ثم أعده).
- النصوص والتعليقات عربية قصيرة وواضحة بلا مبالغة. لا أزرار ميتة ولا وعد بما لم يُبنَ. الشاشة تُركَّب لوظيفتها، تعمل 390 و1280، فاتحاً وداكناً، RTL.
- لا تلمس: `VERSION`، `README.md`، `docs/openapi.json`، `docs/mobile-readiness/*`، `tests/Fixtures/structure/*`، ووثائق `docs/integration/premier/` غير تقريرك. لا دوال جديدة في `helpers.php` ولا زيادة أسطره. فعل التدقيق ثابتٌ معلن لا نص حرفي. مصدر CSS في `design/pages/*.css` ويُبنى بـ`node design/build.mjs`، وأقلّ منه أفضل.
- لا تُضعف اختباراً قائماً ولا تحذفه. إن وجب تغييره فاكتب السبب في التقرير.
- كل `$t->timestamp()` جديد معه `nullable()` أو `useCurrent()`. كل جدول جديد في `HubBackup::RAW_TABLES` أو `EPHEMERAL`. كل مسار GET مسمّى في `config/hub_ia.php`. كل مفتاح جديد في `SecurityPosture` له شدّة في `SecurityFindings::SEVERITY_BY_CODE`. الأصناف في القوالب مكتوبة حرفياً ومعرَّفة في CSS. نص عددي في الواجهة عبر `App\Support\Platform\Counted`.
- التشغيل: SQLite `DB_CONNECTION=sqlite ./vendor/bin/phpunit <ملفات>`، وMySQL `DB_DATABASE=<قاعدتك> ./vendor/bin/phpunit -c phpunit.mysql.xml <ملفات>`، و`bash tools/phpstan.sh --error-format=raw` (بلا مخرجات = سليم). عملية phpunit واحدة في كل وقت وبـ`nice -n 10`؛ الجهاز مشترك بأربع أنوية. لا تشغّل الحزمة الكاملة، بل ملفاتك وما يجاورها والحراس (`StructureSnapshot` يسقط طبيعياً وتذكره).
- لصور الشاشة: خادم خاص بك على المنفذ المذكور لك بقاعدتك، وPlaywright جاهز (`require('playwright')`). أوقف ما شغّلته أنت فقط، برقم عمليته.
- أودع إيداعات صغيرة، رسالتها عربية، وتنتهي بالسطرين:
  `Co-Authored-By: Claude Opus 5.6 <noreply@anthropic.com>`
  `Claude-Session: https://claude.ai/code/session_01HNJoVm4TKN2ga8cQ1yFNWV`
- إن وجدت أن شيئاً أكبر من الدفعة فأنجز الشريحة الأنفع كاملة من طرفها إلى طرفها، واكتب الباقي بصدق. نصف ميزة على شاشة أسوأ من غيابها.
- سلّم تقريرك في `docs/integration/premier/batches/<الرقم-الاسم>.md` ببنية التقارير السابقة، وفي ردك الأخير: ما أُنجز، الأرقام الفعلية للاختبارات، ما لم يُنجز، ما يلزم القائد عند الجمع، وأي قرار يخص المالك. أقل من 60 سطراً.
- أضف نقاط الجوال ومخططاتها في الخادم إن لزمت؛ شاشات Flutter يبنيها فريق آخر بعدك. ملفاتك المؤقتة في مجلد فرعي باسمك داخل `/tmp/claude-0/s/500275623570/scratchpad`.
- ما تكرر عند المراجعين المستقلين فتجنبه من البداية: شخص يعتمد غير ما رآه؛ حق مستخلص من `hub_masked()` وهي صحيحة للمحجوب وللمقروء فقط معاً؛ جواب محفوظ يبقى بعد سحب حق؛ سقف يُسكت الأهم؛ القفل بعد القراءة لا قبلها؛ استعلام لكل صف؛ محجوب يُستنتج بالطرح؛ «لا حق لك» لما هو نقص في المصدر؛ `->when($closure, …)` تُستدعى مرتين؛ قيم `settings` تُحفظ JSON.
