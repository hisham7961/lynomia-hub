<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * نسخ احتياطي كامل على السيرفر — JSON بنفس صيغة hub:import
 * (الاستعادة: php artisan hub:import storage/app/backups/<الملف>)
 * يُدوّر النسخ تلقائياً: يبقي آخر ١٤.
 */
class HubBackup extends Command
{
    protected $signature = 'hub:backup {--keep=14 : عدد النسخ المحفوظة} {--verify : إعادةُ قراءة النسخة بعد كتابتها والتحقّق من عدّ سجلاتها}';
    protected $description = 'تصدير القاعدة كاملة إلى storage/app/backups مع تدوير النسخ';

    /**
     * جداول تشغيلية خارج سجل الوحدات — كانت النسخة «الكاملة» تُسقطها كلياً:
     * قيود اليومية المزدوجة، بنود الرواتب، بيانات المرفقات، سلسلة أدلة التواقيع
     * (الموقّعون والأحداث والمراحل)، النسخ التاريخية، التدقيق، الرسائل المباشرة،
     * روابط غرفة البيانات، اتصالات أودو — بياناتٌ لا تُعاد بنقر المستخدمين.
     * تُصدَّر خاماً (أعمدتها كما هي) فتحفظ تواريخها ومحتواها حرفياً.
     */
    protected const RAW_TABLES = [
        // قواعدُ وصولِ الوثائقِ على مستوى المورد (Permissions 360 · وثائق): حَوكمةٌ صريحةٌ
        // لا تُشتَقُّ من شيء — تُنسخ خاماً وإلا استُعيدت المنشأةُ بلا سماحاتِ/منعِ الوثائقِ الفردية.
        'document_access_rules',
        'stock_minimums',   // حدٌّ أدنى كتبه إنسان: لا يعود من أودو
        'journal_lines', 'payroll_lines', 'attachments',
        'contract_signers', 'contract_events', 'contract_approval_steps',
        // سيرةُ كلِّ طلب: من قدّمه وحسمه وما رُفض من المحاولات — تاريخٌ لا يُشتَقّ
        'approval_events',
        // شركاتٌ بموعد: بفقدها يصير صاحبُها بلا قيدٍ فيرى الكلّ
        'user_company_grants',
        // وأفعالٌ في شركةٍ بعينها فوق الدور: من مُنحها ولماذا ومتى تُسحب
        'user_company_permissions',
        // من قرأ السجلَّ الحساس ومتى: أثرٌ لا يُعاد بناؤه
        'record_reads',
        'sign_template_versions', 'record_versions', 'record_acks',
        'comments', 'audits', 'dm_messages', 'share_links', 'odoo_connections',
        // **طبقةُ الأتمتة والاعتماد وبنودُ العروض** (v2.399): كانت خارج النسخة فتُستعاد المنشأة
        // بلا مساراتٍ ولا ويبهوك ولا مفاتيح ولا بنودِ عرضٍ ولا رأسِ سلسلةِ التدقيق — «نجاحٌ» ناقص
        'flows', 'kpi_defs', 'webhooks', 'inbound_hooks', 'api_tokens', 'sign_templates', 'sign_requests',
        'quote_lines', 'quote_milestones', 'dashboards', 'dashboard_widgets', 'saved_views', 'work_hours',
        // مواعيدُ التقارير المحفوظة ومستلموها وما أُرسل: بلا الأخير يُعاد إرسالُ دورٍ أُنجز
        'report_schedules', 'report_schedule_people', 'report_deliveries',
        // قرارُ المالك لا يُستورد من جديد: ربطُ شركات أودو وتفعيلُ القدرات لكلِّ شركة، وإذنُ الوجهة الخاصة لاتصالٍ بعينه
        'odoo_companies', 'company_features', 'odoo_private_routes',
        // الموازنةُ المعتمدةُ بنسخها وشهورها، وحدُّ النقد، والتجاربُ المحفوظة: كتبها إنسانٌ ولا تُشتَقّ
        'budget_versions', 'budget_months', 'planning_cash_floors', 'planning_trials', 'cash_holds',
        // المصادرُ الخارجية: الحسابُ وسرُّه المختوم ولمن كلُّ مصدر، ومن وافق على مضيفٍ ومن أوقف وما أُكِّد من قراءة
        'connect_accounts', 'connect_sources', 'connect_secrets', 'connect_hosts', 'connect_storages', 'connect_changes', 'connect_evidence', 'connect_stops',
        // وما يُقرأ منها وإلى أين قُرئ كاملاً (بجانب الحقائق التي قُرئت)، وما رُدّ وينتظر شخصاً، وما اعتُمد لكلفتها وصُرف
        'connect_streams', 'connect_refused', 'connect_budgets', 'connect_spendings',
        // وعنوانُ رسائله وسرُّه المختوم: بلا أيِّهما تُردّ رسائلُ المزوّد بعد الاستعادة
        'connect_hooks',
        // قضيةُ القرار: خياراتُه وجولاتُه المجمَّدةُ عند الاعتماد ودليلُه وأوزانُ درجته — تاريخٌ لا يُشتَقّ
        'decision_rounds', 'decision_options', 'evidence_links', 'score_weights',
        // الموظفون الرقميون: نسخُ شروطهم المعتمدة وما نفّذوه وإيقافُهم — تاريخٌ وقرارٌ لا يُشتَقّان
        'ai_offices', 'ai_deployments', 'ai_deployment_versions', 'ai_runs', 'ai_run_steps', 'ai_holds', 'ai_plans', 'ai_plan_steps', 'ai_skill_stops', 'ai_knowledge', 'ai_reviews', 'ai_trials', 'ai_voices', 'ai_mandates',
        // قياسُ النماذج: نتائجُ نداءاتٍ مدفوعةٍ يُبنى عليها ترتيبُ السلسلة
        'ai_benchmark_runs', 'ai_benchmark_cases',
        // الخطةُ الاستراتيجية ومراجعاتُها، وأوراقُ جدوى الفرص
        'strategic_plans', 'strategic_plan_versions', 'strategic_points', 'strategic_goals', 'strategic_measures', 'strategic_initiatives',
        'strategic_initiative_projects', 'strategic_reviews', 'opportunity_papers', 'opportunity_links',
        // ما يعرضه المنافسون وأسعارُهم بأيامها: رآها إنسانٌ ولا تُعاد رؤيتُها
        'competitor_items', 'competitor_prices',
        // صفحاتٌ كتبها إنسانٌ لتُراقَب وما تغيّر فيها: التغيُّرُ لا يُعاد استخراجُه
        'watched_pages', 'watched_page_changes',
        // نصوصُ ما استُخرج منه وأسعارُه بسطورها وما حُسم فيها: صفحةٌ تغيّرت لا يُعاد نصُّها القديم
        'page_versions', 'page_facts',
        // إيقافُ القراءة من الإنترنت، والمواقعُ الممنوعةُ والمأذونُ بها، وحدودُ الشركات: قراراتُ المالك
        'outside_stops', 'outside_hosts', 'outside_company_limits',
        // أسواقٌ ندرس دخولها، وما نعرفه عنها بمصدره، وأوراقُ دخولها وما قُرّر فيها
        'markets', 'market_facts', 'market_papers',
        // إحصاءاتٌ رسميةٌ كما قُرئت: ما عدّله ناشرُه لا يُعاد نشرُ قديمه
        'official_series', 'official_numbers',
        // خطُّ أساس كلِّ تحسينٍ قبل تنفيذه، وما قيس بعده، ومن صدّقه: لا يُقاس ما فات مرةً ثانية
        'improvements', 'improvement_values',
        // كم اتُّفق أن يبقى العملُ في كلِّ مرحلة
        'process_limits',
        // متى توقّف كلُّ موقعٍ ومتى عاد: قراءاتُ المراقب تُقلَّم بعد حين وهذا يبقى
        'presence_checks',
        // تقويمُ العطل والنسخُ المعتمدة والتمارين: كتبها إنسان ولا تُشتَقّ
        'work_calendars', 'work_days_off', 'work_years', 'written_versions', 'continuity_exercises',
        // الكيانُ القانونيّ: ربطُه وحقائقُه بتاريخها ومن أُعطي الوصولَ إليه. كتبها إنسانٌ وتحقّق منها آخر
        'legal_entities', 'legal_entity_companies', 'legal_entity_facts', 'legal_entity_grants', 'legal_case_costs', 'legal_dividend_payments',
        // المجموعةُ وأعضاؤها بتواريخهم: حكمُ إنسانٍ بالسيطرة لا يُشتقّ
        'company_groups', 'company_group_members', 'company_group_setups', 'company_group_entries', 'company_group_runs', 'intercompany_contacts', 'intercompany_arrangements', 'strategic_capital_options', 'entity_taxes', 'entity_tax_records',
        // قواعدُ الدول ومصادرُها ومن وقّعها واعتمدها، والمؤهَّلون بتراخيصهم
        'outward_decisions', 'law_packs', 'law_sources', 'law_rules', 'law_rule_versions', 'law_qualified', 'law_source_watches', 'law_source_changes', 'law_source_moves', 'law_source_texts',
        // بنودُ العقود بمقاطعها ومن تحقّق منها، وما رُبط بها من فواتير
        'contract_terms', 'contract_invoices',
        // الحملاتُ وكلفتُها وروابطُها، والتجاربُ وما عُدّ فيها
        'marketing_campaigns', 'marketing_costs', 'marketing_links', 'marketing_experiments',
        // ما قُدّم لكلِّ جهةٍ عن كلِّ فترة، ومن اعتمده وإيصالُه
        'compliance_filings', 'compliance_filing_papers',
        'webauthn_credentials', 'sso_identities', 'user_devices', 'asset_custody', 'record_identifiers', 'identity_lookups',
        // (الطور F · WP-F.1) المحطاتُ وتاريخُ إسنادها — `stations` وحدةُ سجلٍّ فتُغطَّى
        // ضمناً، لكنها هنا صراحةً؛ و`station_assignments` سجلُّ حركاتٍ ليس وحدةً فيلزم
        // إدراجُه خاماً وإلا استُعيدت المحطاتُ بلا تاريخِ من جلس عليها ومتى أُخلي.
        'stations', 'station_assignments',
        // المصابُ منها محجوبٌ به، فلا يُفتح بعد استعادةٍ على خادمٍ بلا فاحص
        'file_scans',
        'inbox_documents', 'metric_points', 'audit_chain', 'signal_states', 'change_orders', 'screenshots',
        // (الطور ٤ · WP-4.1) نتائجُ الأمن: حالةُ حَوكمةٍ لا تليمتري — أعمارُ المشكلات
        // (first_seen/resolved) وإقراراتُها لا تُعاد تعبئتُها من الفحوص، فتُنسخ خاماً.
        'security_findings',
        // نتائجُ المدقّق: حالةُ حوكمةٍ كنتائجِ الأمن — أعمارُها (رُصدت/زالت) لا تُعاد من
        // جولةٍ لاحقة، وبصماتُها تمثّل نداءاتٍ مدفوعةً («لا يُدفع مرّتين»)، وusage_event_id
        // يصلها بـai_usage_events المنسوخ. فتُنسخ خاماً.
        'ai_findings',
        // ملخّصاتُ تقارير المشاريع: مخرَجُ نداءاتٍ مدفوعةٍ تراكميّ (كلُّ نسخةٍ بُنيت على سابقتها) —
        // إعادتُها من الصفر كلفةٌ ونافذةٌ أقصرُ ممّا طُوي فيها. فتُنسخ خاماً كنتائج المدقّق.
        'project_report_digests',
        // تقاريرُ أداء الموظّفين: تاريخٌ فترةً بفترة من نداءاتٍ مدفوعة — والفترةُ المكتملةُ لا تُعاد
        // (حقائقُها ثبتت يومَ وُلِّدت). فتُنسخ خاماً كملخّصات المشاريع.
        'employee_performance_reports',
        // تحليلُ الذكاء لأصناف العهد: ناتجُ نداءاتٍ مدفوعة وبصمةُ حقائقها («لا يُدفع مرّتين») —
        // استعادتُه بلا نسخةٍ توليدٌ مدفوعٌ لكلِّ صنف، فيُنسخ خاماً كنتائج المدقّق.
        'custody_type_insights',
        'ai_proposals',
        'ai_commitments',
        'attachment_texts',
        'site_snapshots',
        'project_understanding',
        'kpi_insights',
        'exec_briefs',
        // أسعارُ الصرف (v2.528.0): جدولٌ صريحٌ لا وحدةَ سجلٍّ له، وقيمتُه **تاريخيّة** —
        // السعرُ المؤرَّخُ هو ما حُوِّل به مبلغُ الأمس، ولا يُعاد اشتقاقُه من شيءٍ ولا
        // يُجلَب من مزوّد. وبفقدِه تُستعاد المنشأةُ فتقرأ كلَّ مبلغٍ بعملةٍ أجنبيةٍ
        // «غيرَ محوَّل» — أي مجاميعُ مختلطةٌ صامتة. فيُنسخ خاماً.
        'currency_rates',
        // ── Control Plane: Phase 5 (WP-5.5) ── تاريخُ فحوص نزاهة سلسلة التدقيق:
        // دليلُ نزاهةٍ لا تليمتري — فلا يُدفع إلى metric_points الذي يُقلَّم بعد ٣٦٥ يوماً
        'audit_verifications',
        // ── Control Plane: Phase 6 (WP-6.3) ── ذاكرةُ التنبيه (dedup/إقرار/تعافٍ):
        // وُجدت أصلاً لتنجو ممّا يُقلَّم (notifications_hub بعد ٩٠/٣٦٥ يوماً) —
        // فتُنسخ خاماً ولا تُعلَن عابرة، وإلا فقد التصعيدُ ذاكرتَه عند الاستعادة.
        'alert_instances',
        // صفٌّ لكل نتيجةٍ عولجت وآخرُ مهمّةٍ لها — ذاكرةُ منع التكرار، فتُنسخ مع المهام
        'remediation_links',
        'payment_watch_limits',   // حدُّ الدفعة الكبيرة لكلِّ شركة، كتبه المالك
        'books_closings',   // من أقفل الفترةَ ومن أعاد فتحَها
        'books_closing_versions', 'books_closing_balances',   // الأرصدةُ التي أُقفلت عليها: لا تُستخرج من أودو ثانيةً
        'books_account_kinds',   // نوعُ كلِّ حسابٍ كما قاله إنسان
        'books_confirmed_choices',   // تصنيفُ الضرائب وأدوارُ الحسابات كما قالها شخصٌ واعتمدها ثانٍ
        'books_findings',   // قرارُ إنسانٍ في ملاحظة دفاتر، وسببُه
        // ── Control Plane: Phase 6 (WP-6.2) ── وصلُ الأدلّة بالحادثة: قرارُ إنسانٍ
        // («هذا الخطأُ دليلٌ في تلك الحادثة») لا تليمتري يُعاد اشتقاقُه — ومصدرُه
        // (audits المختومة، والأحداثُ الأمنية المشتقّة) لا يُعيد بناءه، فيُنسخ خاماً.
        'incident_links',
        // ── Control Plane: Phase 9 (WP-9.2) ── تاريخُ تغيير الإعدادات: جوابُ
        // «من غيّر هذا المفتاح آخرَ مرة؟» — حَوكمةٌ لا تليمتري، ولا يُعاد بناؤه
        // من شيء (‏`settings` تحمل القيمةَ الحاليةَ وحدَها)، فيُنسخ خاماً.
        'setting_changes',
        // ── Work OS: الطور A (WP-A.2 · SF-2) ── العضويّةُ المطبَّعة للعميل:
        // مصدرُ الحقيقةِ لمن ينتمي لأيّ عميلٍ وبأيّ صفة (users.clients يُشتقّ منها).
        // خارجُ سجل الوحدات، فلولا إدراجُها لعادت المنشأةُ بلا عضوياتٍ فيفقد كلُّ
        // مستخدمِ عميلٍ وصولَه عند الاستعادة — «نجاحٌ» يُطفئ عزلَ العميل نفسَه.
        'client_memberships',
        // ── Work OS: الطور A (WP-A.4 · SF-3) ── حاويةُ المحادثة وعضويّاتها:
        // خارجَ سجل الوحدات (لا `table` في hub_modules)، ومَن يرى ومَن عضوٌ وآخرُ
        // قراءةٍ ودورٌ ومصدرٌ — حالةٌ لا تُعاد بنقر المستخدمين، فتُنسخ خاماً.
        'conversations', 'conversation_members',
        // ── مركز التواصل (§27) ── المحفوظات الشخصيّة: مؤشّرُ مستخدمٍ لرسالةٍ +
        // ملاحظةٌ وتذكيرٌ — حالةٌ شخصيّةٌ لا تُعاد بنقرٍ، فتُنسخ خاماً.
        'saved_messages',
        // ── Work OS: الطور B (WP-B.1 · §12) ── سجلُّ تفعيلِ حساب العميل: صفٌّ
        // لكلِّ رابطِ تفعيلٍ مُصدَرٍ (تجزيءُ الرمز/OTP + مهلته + عدّاد محاولاته +
        // لحظةُ استهلاكه). خارجَ سجل الوحدات؛ يُنسخ خاماً كي لا تُبطَل روابطُ
        // تفعيلٍ حيّةٌ عند الاستعادة فيتعذّر على عميلٍ جديدٍ إكمالُ تفعيله.
        'account_activations',
        // ── Work OS: الطور E (WP-E.1 · §18–20) ── دفترُ حركاتِ العهدة المالية:
        // خارجَ سجل الوحدات، ورصيدُ المحفظة مشتقٌّ منه وحدَه (لا عمودَ رصيد) —
        // فلولا إدراجُه لعادت المنشأةُ بمحافظِ عهدةٍ فارغةٍ (رصيدٌ صفريٌّ زائف) عند
        // الاستعادة. حركةٌ ثابتةٌ لا تُعاد بنقر المستخدمين، فتُنسخ خاماً.
        'employee_custody_moves',
        // ── Work OS: الطور F (WP-F.3 · §32) ── جلساتُ الجرد ولقطتُها ومسحاتُها:
        // خارجَ سجل الوحدات (لا `table` في hub_modules)، ولقطةٌ مجمَّدةٌ لا تُعاد بناؤها
        // من الأصولِ الحيّة (فالأصلُ تبدّل بعد التجميد)، ومسحاتٌ مختومةٌ بالماسِح لا تُعاد
        // اشتقاقاً — فلولا إدراجُها لعادت المنشأةُ بلا جلساتِ جردٍ ولا أثرِ من مسح ومتى.
        'inventory_sessions', 'inventory_items', 'inventory_scans',
        // ── Work OS: الطور G (WP-G.2 · §22/§23) ── سجلُّ مزوّدي الاتصالات:
        // `carriers` وحدةُ سجلٍّ فتُغطَّى ضمناً (لها `table` في hub_modules)، لكنها
        // هنا صراحةً كـ`stations` — اعتماداتُ البوّابة (portal_password المشفّر)
        // بنيةٌ لا تُعاد بنقر المستخدمين، فتُنسخ خاماً بشفرتها لا بقيمتها الصريحة.
        'carriers',
        // ── Work OS: الطور I (WP-I.1 · §41) ── مخزنُ قواعد IP (سماح/حظر):
        // خارجَ سجل الوحدات (يُدار من شاشات الأمن لا ModuleController) — قراراتُ
        // دفاعٍ (دائمة/مؤقّتة/آليّة بتصعيدها) وأثرُ إلغائها لا تُعاد بنقر أحد،
        // فلولا إدراجُه لعادت المنشأةُ **بلا سياجٍ واحد**: كلُّ حظرٍ دائمٍ وكلُّ
        // allowlist تعافٍ يسقط صامتاً عند الاستعادة.
        'ip_rules',
        // ── Work OS: الطور J (WP-J.1 · §43) ── سجلُّ النقاط الطرفية ورموزُ تسجيلها:
        // `endpoint_devices` وحدةُ سجلٍّ فتُغطَّى ضمناً (نمطُ stations)، لكنها هنا
        // صراحةً — المفاتيحُ العامّة وبصماتُها هويّاتُ أسطولٍ لا تُعاد بنقر أحد:
        // استعادةٌ بلا مفاتيحَ تُصمِت كلَّ وكيلٍ (توقيعُه لا يُطابَق) حتى يُعاد
        // تسجيلُ الأسطول جهازاً جهازاً. و`enrollment_tokens` خارجُ سجل الوحدات —
        // إسقاطُها يُبطل رموزاً حيّةً سُلِّمت لأجهزةٍ لم تسجَّل بعد. و`endpoint_nonces`
        // ذاكرةُ replay: إفراغُها بالاستعادة يفتح نافذةَ إعادةِ التقاطٍ (±300ث) بلا داع.
        'endpoint_devices', 'enrollment_tokens', 'endpoint_nonces',
        // ── Work OS: الطور J (WP-J.2 · §43) ── ميدانُ البروتوكول الموقَّع:
        // `endpoint_events` سجلُّ USB/الوضعيّة الذي تُبنى عليه تقارير الأمن —
        // فقدُه يمحو أثرَ الحوادث؛ و`endpoint_commands` طابورُ الأوامر بآثار
        // isolate/lock وأسبابها ونتائجها الموقَّعة (result_sig) — استعادةٌ
        // بلا صفوفه تُضيع من أمرَ بعزل أيّ جهازٍ ولماذا؛ و`endpoint_policies`
        // سياساتُ USB الرصديّة المسنَدة للأجهزة (policy_id يشير إليها).
        'endpoint_events', 'endpoint_commands', 'endpoint_policies',
        // ── Work OS: الطور L (WP-L.2 · §44/§62) ── سجلُّ إصدارات الوكيل:
        // خارجُ سجل الوحدات — النسخُ وتجزئاتُها sha256 وحالاتُ توقيعها الصادقة
        // هي ما يقرّر أيَّ ثنائيّةٍ يبتلع كلُّ وكيلٍ في الأسطول (update.Apply
        // يرفض ما انحرفت تجزئتُه): استعادةٌ بلا صفوفه تُصمِت التحديثَ الذاتيّ
        // كلَّه وتُضيع أثرَ من نشر أيَّ نسخةٍ ومتى. (الملفاتُ نفسُها على القرص
        // كنمط attachments — الصفُّ هو الحقيقةُ عن المسار والتجزئة.)
        'endpoint_releases',
        // ── مسارُ التصحيح (§9) ── وصلاتُ تكامل MDM: الإعدادُ (المزوّد/المستأجر/
        // مرجعُ السرّ في الخزنة/خريطةُ سياسات USB/أثرُ الصحّة والمزامنة) — استعادةٌ
        // بلا صفوفه تُضيّع تكاملَ الفرض المُهيَّأ. (السرُّ نفسُه في vault_secrets.)
        'endpoint_mdm_connections',
        // ── Mobile Readiness: الطور B (SF-1 · §109) ── سكّةُ جلسات الجوال:
        // خارجَ سجل الوحدات (تُدار من طبقةِ المصادقة لا ModuleController).
        // `mobile_installations` هويّاتُ تنصيبٍ يعلنها التطبيق، و`mobile_sessions`
        // أزواجُ الرمزَين (تجزئةُ sha256 حصراً — لا نصَّ صريحاً أبداً، نمطُ
        // api_tokens) بعائلاتها وسلسلةِ تدويرها، و`mobile_stepup_grants` مِنَحُ
        // التصعيد المربوطةُ بالجلسة. تُنسخ خاماً كي لا يُستعاد النظامُ بلا جلساتِ
        // جوالٍ ولا تنصيباتٍ فيُطرَد كلُّ مستخدمِ تطبيقٍ عند الاستعادة.
        'mobile_installations', 'mobile_sessions', 'mobile_stepup_grants',
        // ── Mobile Readiness: الطور E (SF-1 · §109) ── سكّةُ دفعِ الجوال:
        // `push_tokens` رموزُ توجيهِ الإشعارِ إلى الأجهزة (لا سرَّ خادمٍ فيها —
        // رمزُ جهازٍ لا مفتاحُ مزوّد) بحالةِ إبطالها؛ و`push_deliveries` سجلُّ
        // محاولاتِ التسليم (بلا نصِّ الإشعارِ ولا سرّ). تُنسخ خاماً كي لا يُطرَد
        // كلُّ جهازِ دفعٍ عند الاستعادة فيصمت الدفعُ للأسطول كلِّه.
        'push_tokens', 'push_deliveries',
        // ── المشروع 360 (§16/§93) ── سكّةُ تخصيصِ الأصلِ للمشروع (علاقةٌ زمنيّةٌ لا عهدة):
        // خارجَ سجل الوحدات (لا `table` في hub_modules — تُدار من المشروع 360 وتفصيلِ الأصل
        // لا ModuleController)، وتاريخُها المُغلَق (assigned_at/ended_at ومَن خصّص ومَن أنهى)
        // لا يُعاد اشتقاقُه من الأصولِ ولا المشاريعِ الحيّة — نمطُ `asset_custody`/`station_assignments`.
        // فلولا إدراجُه لعادت المنشأةُ بلا أثرِ أيِّ تخصيصِ أصلٍ لمشروعٍ ومتى بدأ وانتهى.
        'asset_project_assignments',
        // ── الذكاء (الطور ٢ · W2) ── سكّةُ المزوّدين والنماذج والملفّاتِ التوجيهيّة:
        // خارجَ سجل الوحدات (لا `table` في hub_modules — تُدار من مركزِ الذكاء لا
        // ModuleController)، وهي **قرارُ إنسانٍ لا تليمتري**: أيُّ مزوّدٍ مُعرَّفٌ
        // وباسمِ أيِّ اعتمادٍ في البوّابة (`credential_name` — مرجعٌ لا سرّ، فالسرُّ
        // في LiteLLM وحدَه)، وأيُّ نموذجٍ مُفعَّلٌ وبأيّ أولويّةٍ واسمٍ معروض، وأيُّ
        // ملفٍّ توجيهيٍّ يقود إلى أيِّ نموذجٍ وبأيّ رتبة. أمّا ما يُجلَب من البوّابة
        // (القدراتُ والحدودُ والتسعير) فيُعاد جلبُه — ولا يُعاد جلبُ القرار.
        // فلولا إدراجُها لعادت المنشأةُ وقد فُقد ربطُ كلِّ مزوّدٍ باعتماده القائمِ
        // في LiteLLM: اعتمادٌ حيٌّ هناك ولا شيءَ هنا يعرف اسمَه — «نجاحٌ» يُطفئ
        // الذكاءَ كلَّه بصمت، ولا يُصلَح إلا بإعادةِ إدخالِ كلِّ سرٍّ من جديد.
        'ai_providers', 'ai_models', 'ai_profiles', 'ai_profile_models',
        // ── الحوكمةُ والمحاسبة (المرحلة ٤ · P4-W11) ──
        //
        // `ai_policies` و`ai_budgets` **قرارُ إنسانٍ لا تليمتري**: أيُّ نموذجٍ
        // مسموحٌ لأيِّ غرض، وكم يُنفَق في الشهر. فلولا إدراجُهما لعادت المنشأةُ
        // **بلا حوكمةٍ وهي تظنّ نفسَها محكومة** — وذاك أسوأُ من غيابٍ مُعلَن:
        // كلُّ سقفٍ يُرفَع صامتاً وكلُّ منعٍ يُفَكّ.
        //
        // و`ai_budget_periods` و`ai_usage_events` **سجلٌّ محاسبيٌّ لا يُشتَقّ**:
        // لا تُعيد البوّابةُ بناءَ «كم أنفقت هذه الشركةُ على هذا الغرض» لأنّها
        // لا تعرف شركةً ولا غرضاً أصلاً (`AiUsage` تحقن بصماتٍ لا معرّفات).
        // وعدّادُ الفترةِ بلا سجلِّه رقمٌ بلا سند.
        'ai_policies', 'ai_budgets', 'ai_budget_periods', 'ai_usage_events',
        // ما قالته المصادر: حالاتُه السابقةُ لا يعيدها مصدر، ولا ما دخل بملفّ. ومفاتيحُ البصمات: بلاها يصير كلُّ عميلٍ شخصاً آخر
        'fabric_records', 'fabric_person_keys', 'fabric_keep_rules',
        'fabric_orders', 'fabric_returns', 'fabric_listings', 'fabric_promotions', 'fabric_charges', 'fabric_refunds', 'fabric_disputes',
        'fabric_payouts', 'fabric_balances', 'fabric_movements', 'fabric_ledger_balances', 'fabric_ledger_entries', 'fabric_parcels', 'fabric_stock',
        'fabric_supplies', 'fabric_freights', 'fabric_defects', 'fabric_campaigns', 'fabric_creatives', 'fabric_ad_days', 'fabric_web_days',
        'fabric_search_days', 'fabric_subscriptions', 'fabric_plans', 'fabric_bills', 'fabric_cost_lines', 'fabric_usage_days',
        'fabric_service_checks', 'fabric_incidents', 'fabric_resources', 'fabric_work_items', 'fabric_case_events',
        'fabric_order_lines', 'fabric_return_lines', 'fabric_payout_items', 'fabric_ledger_lines', 'fabric_parcel_events', 'fabric_supply_lines',
        'fabric_freight_lines', 'fabric_freight_costs', 'fabric_ad_claims',
        // ما قرّره الناسُ في أيِّ الأشياء واحد: لا تعيده قاعدة
        'fabric_entities', 'fabric_entity_links', 'fabric_entity_changes',
        // ومن يُعتمد قولُه، وما لم يتّفق ومن قبله ولماذا
        'fabric_authorities', 'fabric_authority_voices', 'reconciliation_cases', 'reconciliation_steps',
        // وما أُزيل بمدّة الحفظ فلا يُقال عن أيّامه إنها كاملة، وما ناقض فيه المصدرُ نفسَه
        'fabric_cleared', 'fabric_conflicts',
        // ملفّاتُ المصادر: معنى الأعمدة، وما أُحضر، وأيَّ صفوفٍ جاء بها — بدونها لا يُسترجع ملفٌّ بعد استعادة
        'connect_mappings', 'connect_imports', 'connect_import_rows',
    ];

    /** قراءةُ ملف نسخةٍ (مشفَّرٍ أو صريح) وإعادتُه مصفوفةً — أو null إن تعذّر */
    public static function readFile(string $path): ?array
    {
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') return null;
        if (str_ends_with($path, '.enc')) {
            try {
                $raw = \Illuminate\Support\Facades\Crypt::decryptString($raw);
            } catch (\Throwable $e) {
                return null;
            }
        }
        $db = json_decode($raw, true);

        return is_array($db) ? $db : null;
    }

    /** التحقّق: الملفُ يُقرأ ويُفكّ وعددُ سجلاته يطابق ما كُتب — أو سببُ الفشل */
    public static function verifyFile(string $path, int $expected): ?string
    {
        $db = self::readFile($path);
        if ($db === null) return 'الملفُ لا يُقرأ أو لا يُفكّ (APP_KEY؟) أو JSON معطوب';
        $n = 0;
        // العدُّ كما يعدّه الكاتب: جداولُ الوحدات + الجداولُ الخام (لا الغلاف ولا الأدوار والمستخدمون والإعدادات)
        foreach ($db as $k => $v) {
            if (in_array($k, ['_meta', 'roles', 'users', 'settings'], true)) continue;
            if ($k === '_tables') { foreach ((array) $v as $rows) $n += count((array) $rows); continue; }
            $n += count((array) $v);
        }
        if ($n !== $expected) return "عدُّ السجلات {$n} لا يطابق المكتوب {$expected}";

        return null;
    }

    /** ما له في الصفّ مفتاحٌ خاصّ (`id` و`_v` و`_arch` و`_ca` و`_ua` و`_cb` و`cf_*`)، و`deleted_at`: المنسوخُ حيٌّ دائماً */
    public const ROW_COLUMNS = ['id', 'version', 'archived', 'created_at', 'updated_at', 'created_by', 'deleted_at', 'custom'];

    /** ما له في صفّ المستخدم مفتاحٌ باسمه */
    public const USER_COLUMNS = [
        'id', 'name', 'email', 'phone', 'job_title', 'role_id', 'status', 'notify_prefs', 'password', 'password_changed_at',
        'must_change_password', 'totp_enabled', 'totp_secret_cipher', 'recovery_codes', 'locked_until', 'companies', 'company_id',
        'clients', 'account_type', 'allowed_ips', 'expires_at',
    ];

    /** ما لا يُنسخ من الحساب عمداً: أثرُ جلسةٍ وتشغيلٍ لا هويّةُ حساب، ومن حُذف بعد النسخة يبقى محذوفاً */
    public const USER_LEFT_OUT = ['remember_token', 'failed_attempts', 'last_login_at', 'last_login_ip', 'deleted_at', 'recovering_until'];

    /** جداولٌ عابرة لا تستحق نسخاً — لتوثيق قرار الاستثناء لا لنسيانه (يحرسها اختبارُ التغطية) */
    public const EPHEMERAL = [
        'migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens',
        'account_recoveries',   // استردادٌ مفتوحٌ لا تعيده نسخة، وأثرُه في التدقيق
        'personal_access_tokens', 'idempotency_keys', 'page_visits', 'access_denials', 'activity_pings', 'error_events',
        'notifications_hub', 'outbox', 'webhook_deliveries', 'inbound_hook_events', 'sessions_log', 'user_ips',
        'download_log', 'imports_log', 'automation_log', 'kb_reads', 'track_points', 'track_sessions', 'api_usage',
        'reactions', 'comment_reads', 'sideapp_stores', 'settings', 'roles', 'users',
        // مرآةُ أودو تُستورد من مصدرها من جديد
        'odoo_partners', 'odoo_products', 'odoo_uoms', 'odoo_sales_orders', 'odoo_sales_order_lines', 'odoo_invoices', 'odoo_invoice_lines',
        'odoo_accounts', 'odoo_ledger_lines', 'odoo_reconciles', 'odoo_journals', 'odoo_taxes', 'odoo_payments',
        'odoo_stock_levels', 'odoo_purchase_orders', 'odoo_purchase_order_lines',
        'odoo_sync_cursors', 'odoo_sync_runs', 'odoo_sync_rejects', 'odoo_checks',
        'books_checks',   // متى فُحصت كلُّ سنةٍ وبمَ أجابت: يُعاد كلَّ صباح
        'record_locks', 'share_views',   // أقفالُ تحريرٍ تنتهي بدقائق، وسجلُّ مشاهداتِ روابط المشاركة
        'report_exports',   // ملفُّ تقريرٍ يُحذف بعد يومٍ من طلبه، ومحتواه ليس في النسخة
        // (الطور ٢ · WP-2.2) دلاءُ قياس طلبات HTTP — تليمتريا لا سجلُّ أعمال:
        // تُعاد تعبئتُها من الطلبات الحيّة خلال دقائق ولا تُستعاد من نسخة.
        'http_metric_buckets',
        // (الطور ٣ · WP-3.2) عيّناتُ وقوع الأخطاء — عابرةٌ كأخيها error_events:
        // سقفٌ لكل حدثٍ ومقصُّ عمرٍ في hub:automation، ولا تُستعاد من نسخة.
        'error_occurrences',
        'mobile_crashes',   // ومثلُها أعطالٌ أغلقت التطبيق (AppCrash)
        // (المرحلة ٢ · AskMemory) ذاكرةُ «اسأل Hub»: نصوصٌ مشفَّرةٌ لأصحابها بمقصِّ عمر (ask.memory_days)
        // — نسخُها يُبقي أسئلةً حسّاسةً بعد أن يمحوها أصحابُها أو المقصّ، فلا تُنسخ عمداً.
        'ask_threads', 'ask_turns',
        'outside_counts',   // عدّادُ اليوم: يبدأ من جديدٍ بعد الاستعادة (DayLimits)
        'outside_visits',   // سجلُّ زياراتٍ خارجيّةٍ بمقصِّ عمر (Door)
        // (المرحلة ٤ · Brain) متّجهاتُ العقل الثاني: مشتقّةٌ من السجلّات تُعاد بـhub:brain — لا تُستعاد من نسخة
        'ai_embeddings',
        // (بندُ الدَّين #15 · AUTH-08) تجزيءاتُ كلماتِ المرور **السابقة**: نسخُها يُطيل عمرَ
        // تجزيءاتٍ قديمةٍ خارج القاعدة بلا فائدةٍ تشغيليّة — الاستعادةُ تبدأ سجلّاً فارغاً
        // والحاليّةُ نفسُها محميّةٌ من عمود users.password.
        'password_histories',
        // سجلُّ تشغيل المسارات: تليمتريا بمقصِّ عمر (retention.flow_runs_days) لا سجلُّ أعمال
        'flow_runs',
        'quote_numbers',   // قفلُ ترقيم العروض: يُعاد من العروض نفسِها
        'ai_breakers',   // حالُ بوّابة الذكاء في هذه الدقيقة
        // دورُ الكتابة لكلِّ مصدر: عدّادٌ يبدأ من جديد
        'fabric_turns',
        // قراءاتُ المصادر ومفاتيحُ ما جاء فيها: تشغيلٌ يُعاد، وما بلغته محفوظٌ في `connect_streams`
        'connect_runs', 'connect_run_keys',
        // رسائلُ المزوّدين وعددُ ما رُدّ عند الباب: بمقصِّ عمر، والقراءةُ في موعدها تجد ما فيها
        'connect_deliveries', 'connect_hook_refusals',
    ];

    /** الجداولُ التي تنسخها النسخة: وحداتُ السجل + الخام + (users/roles/settings بصيغتها) */
    public static function coveredTables(): array
    {
        $t = ['users', 'roles', 'settings'];
        foreach (hub_modules() as $k => $def) if (! empty($def['table'])) $t[] = $def['table'];

        return array_values(array_unique(array_merge($t, self::RAW_TABLES)));
    }

    /** فشلٌ لا يحرّك موعدَ النبضة (الموعدُ للنجاح وحده) لكنه يُكتب نتيجةً فيقرؤه مركزُ التشغيل */
    protected function recordFailure(string $why): void
    {
        try {
            \App\Models\Setting::updateOrCreate(['key' => 'heartbeat.backup.meta'],
                ['value' => ['ms' => null, 'result' => 'fail', 'note' => $why, 'at' => now()->toIso8601String()]]);
            \Illuminate\Support\Facades\Cache::forget('settings:all');
        } catch (\Throwable $e) {
        }
    }

    /** أعلامُ الترميز — واحدةٌ لكلِّ جزء، فالناتجُ ما كان يُنتجه ترميزُ المصفوفة كلِّها */
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function handle(): int
    {
        $t0 = microtime(true);   // (WP-2.3) مدّةُ النسخة الحقيقية تُنبَض — لا نبضةَ بلا مدّة

        // الكتابة + التدوير — بصلاحياتٍ خاصة: الملف قاعدةُ الأعمال كلها
        // (هواتف، قيود IP، شفرات الخزنة) فلا يقرؤه حسابٌ محليّ آخر على الخادم
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) mkdir($dir, 0700, true);
        // **تشفيرٌ اختياري** (v2.399): `backup.encrypt=1` يكتب .json.enc بمفتاح التطبيق — قرصٌ
        // مسرَّب أو حسابٌ محليّ آخر لا يقرأ المنشأة. الاستعادةُ تفكّه بالمفتاح نفسِه (احفظ APP_KEY خارج الخادم).
        $encrypt = (string) setting('backup.encrypt', '0') === '1';
        $file = $dir . '/hub-' . now()->format('Y-m-d-Hi') . ($encrypt ? '.json.enc' : '.json');

        // **الترميز أولاً، والتدوير آخراً** (v2.312): بايتةٌ واحدة فاسدة في أي صفّ
        // تجعل json_encode تعيد `false`، فكانت تُكتب نسخةٌ بصفر بايت ثم يحذف
        // التدويرُ آخرَ النسخ السليمة ثم يُبلَّغ نجاحاً — فتُعطَّل قدرةُ التعافي
        // كلها بصمت، والمشغّل يقرأ «✓» ويطمئن. الآن: يُرمَّز كلُّ جزءٍ ويُفحَص عائدُه،
        // ويُكتب إلى ملفٍ مؤقّت يُفحص طولُ كلِّ كتابةٍ فيه، ثم يُنقل، ثم يُدوَّر.
        //
        // **وتدفّقاً لا دفعةً** (F-13): الجداولُ تُكتب جدولاً جدولاً والصفوفُ قطعاً
        // (`chunkById` بترتيب المعرّف) — فذروةُ الذاكرة بحجم القطعة لا بحجم المنشأة،
        // والملفُّ هو هو بايتاً ببايت (المفاتيحُ بترتيبها، والفارغُ يُسقط كما كان).
        $tmp = $file . '.tmp';
        $stream = \App\Support\Ops\BackupStream::open($tmp, $encrypt);
        if ($stream === null) {
            $this->error('✗ كتابةٌ ناقصة (تعذّر فتح الملف المؤقّت) — لم تُبدَّل النسخة ولم يُحذف شيء.');

            return self::FAILURE;
        }

        try {
            $total = $this->dump($stream);
        } catch (\UnexpectedValueException $e) {
            $stream->abort();
            $this->recordFailure('تعذّر ترميز النسخة');
            $this->error('✗ تعذّر ترميز النسخة: ' . $e->getMessage()
                       . ' — لم تُكتب نسخةٌ ولم يُحذف شيء. راجع صفوفاً بترميزٍ فاسد.');

            return self::FAILURE;
        } catch (\Throwable $e) {
            // لا نصفَ نسخةٍ يبقى على القرص أيّاً كان السبب؛ والكتابةُ الناقصة (قرصٌ امتلأ)
            // فشلٌ مُعلَن، وما سواها (استعلامٌ سقط) يُرمى كما كان يُرمى قبل التدفّق
            $written = $stream->bytes();
            $stream->abort();
            if ($e->getCode() !== \App\Support\Ops\BackupStream::WRITE_FAILED) throw $e;
            $this->error('✗ كتابةٌ ناقصة (' . $written . ' بايت قبل التعثّر) — لم تُبدَّل النسخة ولم يُحذف شيء.');

            return self::FAILURE;
        }

        if (! $stream->close()) {
            $written = $stream->bytes();
            @unlink($tmp);
            $this->error('✗ كتابةٌ ناقصة (' . $written . ' بايت) — لم تُبدَّل النسخة ولم يُحذف شيء.');

            return self::FAILURE;
        }
        @chmod($tmp, 0600);
        if (! @rename($tmp, $file)) {
            @unlink($tmp);
            $this->error('✗ تعذّر إتمام النسخة (rename) — لم يُحذف شيء.');

            return self::FAILURE;
        }
        @chmod($file, 0600);
        @chmod($dir, 0700);

        // **تحقّقٌ بإعادة القراءة** (--verify): النسخةُ تُقرأ من القرص وتُفكّ ويُعدّ ما فيها — تمرينُ استعادةٍ
        // مصغّر يقوله رمزُ الخروج لا الأمل. (v2.399)
        if ($this->option('verify')) {
            $why = self::verifyFile($file, $total);
            if ($why !== null) {
                $this->recordFailure('فشل التحقق من النسخة: ' . $why);
                $this->error('✗ النسخةُ كُتبت لكنها لا تجتاز التحقق: ' . $why);

                return self::FAILURE;
            }
            $this->info('✓ تحقّقٌ بإعادة القراءة: ' . number_format($total) . ' سجل — سليمة');
        }

        // التدوير بعد كتابةٍ متحقَّقٍ منها فقط
        $keep = max(1, (int) $this->option('keep'));
        $old = array_merge(glob($dir . '/hub-*.json') ?: [], glob($dir . '/hub-*.json.enc') ?: []);
        sort($old);
        foreach (array_slice($old, 0, max(0, count($old) - $keep)) as $f) @unlink($f);

        $this->info('✓ ' . basename($file) . ' — ' . number_format($total) . ' سجل، ' .
                    number_format(filesize($file) / 1024, 1) . ' KB (محفوظ آخر ' . $keep . ' نسخة)');

        \App\Support\Ops\Health::beat('backup', (int) round((microtime(true) - $t0) * 1000), 'ok', basename($file) . ' · ' . number_format($total) . ' سجل');
        return self::SUCCESS;
    }

    /**
     * كتابةُ النسخة إلى المجرى — بترتيب المفاتيح الذي كان: `_meta` ثم `roles` ثم `users`
     * ثم الوحداتُ بترتيب السجلّ ثم `_tables` ثم `settings`. يعيد عددَ السجلّات المكتوبة.
     *
     * @throws \UnexpectedValueException جزءٌ لا يُرمَّز
     * @throws \RuntimeException كتابةٌ ناقصة
     */
    protected function dump(\App\Support\Ops\BackupStream $s): int
    {
        $put = static function (string $part) use ($s): void {
            if (! $s->write($part)) throw new \RuntimeException('تعذّرت الكتابة', \App\Support\Ops\BackupStream::WRITE_FAILED);
        };
        $enc = static function ($v): string {
            $j = json_encode($v, self::JSON_FLAGS);
            if ($j === false) throw new \UnexpectedValueException(json_last_error_msg());

            return $j;
        };

        // أعمدةُ كلِّ جدولٍ يومَ النسخة: بها يعرف الاستيرادُ أن الغائبَ عن الصفّ كان فارغاً، لا أن النسخةَ أسقطته
        // ووحدةٌ لم يُنشأ جدولُها بعد (النسخُ يسبق الترحيل) لا تُذكر
        $columns = array_filter(array_map(fn ($def) => Schema::getColumnListing($def['table']), hub_modules()));
        $columns['users'] = array_values(array_diff($columns['users'], self::USER_LEFT_OUT));
        // والجداولُ الخامُ التي عرفها: فارغٌ منها لا يُكتب، والاستيرادُ يميّزه عن جدولٍ لم يكن
        $put('{"_meta":' . $enc(['app' => (string) setting('app.name', config('app.name')), 'version' => config('hub.version'), 'at' => now()->toIso8601String(),
                                 'columns' => $columns, 'tables' => array_values(array_filter(self::RAW_TABLES, fn ($t) => Schema::hasTable($t)))]));

        // الأدوار — بصيغة الاستيراد: all/scope/m + الأعلام في المستوى الأعلى
        $roles = DB::table('roles')->orderBy('id')->get()->map(function ($r) {
            $flags = json_decode($r->flags ?? '[]', true) ?: [];
            return array_merge([
                'id' => $r->id, 'name' => $r->name, 'all' => (bool) $r->is_owner,
                'scope' => $r->scope ?? 'proj', 'm' => json_decode($r->matrix ?? '[]', true) ?: [],
                // **قيود مستوى الحقل تُنسَخ**: كانت تسقط من النسخة، فالاستعادة
                // تُعيد النظام **بلا قيدٍ واحد** — وهي أخطر من غياب النسخة
                // أصلاً لأنها تُظنّ استعادةً كاملة فلا يراجعها أحد.
                'fieldRules' => json_decode($r->field_rules ?? '[]', true) ?: [],
                '_ca' => $r->created_at,
            ], $flags);
        })->all();

        $put(',"roles":' . $enc($roles));
        unset($roles);

        // المستخدمون — بلا كلمات مرور (كما يتوقع الاستيراد)
        /*
         * **النسخةُ التي لا تُعيد حساباً ليست نسخة** (المراجعةُ الشاملة · F-14).
         *
         * كانت هذه المصفوفةُ قائمةَ سماحٍ بأحدَ عشرَ مفتاحاً بلا `password` — فاستعادةٌ
         * حقيقيّةٌ تُنتج نظاماً كاملَ البياناتِ **لا يدخله أحد**. ومعها كان يسقط
         * `account_type` فتنقلب حساباتُ العملاءِ داخليّةً، و`clients` فيسقط عزلُ
         * العملاء، و`company_id` فيسقط عزلُ الشركات — أي أنّ **الكارثةَ تُصلَح
         * بفتحِ النظام**، وهو أسوأُ ما يمكن أن يفعله تعافٍ.
         *
         * والتعليقُ الذي كان واقفاً هنا يشهد على الدرس: «عزل الشركات وحارسا الحساب
         * — كلها تسقط عند الاستعادة إن لم تُنسخ». طُبِّق على ثلاثةِ حقولٍ ولم يُسأل
         * عن الرابعِ وهو أهمُّها. فالقاعدةُ الآن: **ما يلزم الحسابَ ليعمل يُنسَخ،
         * وما لا يُنسَخ يُذكَر سببُه** — لا صمتَ بعد اليوم.
         *
         * **وحساسيّةُ الملفّ ترتفع بذلك**: صار يحمل تجزيءَ كلماتِ المرور وسرَّ TOTP
         * المُعمّى. وهو ما يحمله أيُّ تفريغِ قاعدةٍ أصلاً — لكنّه يوجب أن تبقى
         * `storage/app/backups` خارجَ الجذرِ العامّ وأن تُنقَل النسخُ مُعمّاة.
         *
         * **وما لا يُنسَخ عمداً**: `remember_token` — أثرُ جلسةٍ لا هويّةُ حساب،
         * وإحياؤه بعد كارثةٍ يُعيد جلساتٍ كان يجب أن تموت. و`failed_attempts`
         * و`last_login_*` تاريخُ تشغيلٍ لا يمنع التعافي.
         */
        $rest = array_diff($columns['users'], self::USER_COLUMNS);
        $users = DB::table('users')->whereNull('deleted_at')->orderBy('id')->get()->map(fn ($u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone,
            'title' => $u->job_title, 'roleId' => $u->role_id, 'status' => $u->status,
            'nprefs' => json_decode($u->notify_prefs ?? '[]', true) ?: [],
            // الاعتماد: بلا هذا لا يدخل أحدٌ بعد الاستعادة
            'pwd'        => $u->password,
            'pwdAt'      => $u->password_changed_at,
            'mustChange' => (int) ($u->must_change_password ?? 0),
            // التحقّقُ الثنائيّ: حسابٌ محميٌّ يجب أن يعود محميّاً
            'totpOn'     => (int) ($u->totp_enabled ?? 0),
            'totpCipher' => $u->totp_secret_cipher,
            'recovery'   => $u->recovery_codes,
            'lockedUntil' => $u->locked_until,
            // عزل الشركات والعملاء وحارسا الحساب — كلها تسقط عند الاستعادة إن لم تُنسخ،
            // فيعود الحساب المعزول يرى المنشأة كلها والمنتهي يعمل بلا انتهاء
            'companies'  => json_decode($u->companies ?? '[]', true) ?: [],
            'companyId'  => $u->company_id,
            'clients'    => json_decode($u->clients ?? '[]', true) ?: [],
            'accountType' => $u->account_type,
            'allowedIps' => $u->allowed_ips,
            'expiresAt'  => $u->expires_at,
            '_x'         => self::rest($u, $rest),
        ])->all();

        $put(',"users":' . $enc($users));
        unset($users);

        // كل وحدات السجل — الأعمدة تعود مفاتيحَ (عكس خريطة الاستيراد)
        $total = 0;
        foreach (hub_modules() as $key => $def) {
            if ($key === 'users' || ! isset($columns[$key])) continue;
            $map = collect($def['fields'])->pluck('key', 'col')->all();   // col → key
            $lists = collect($def['fields'])->whereIn('type', ['tags', 'ref'])->pluck('key', 'col')->all();
            $rest = array_diff($columns[$key], array_keys($map), self::ROW_COLUMNS);
            $must = array_column(array_filter(Schema::getColumns($def['table']), fn ($c) => ! $c['nullable']), 'name', 'name');

            $n = 0;
            // chunkById لا chunk على created_at: ترقيم OFFSET فوق ترتيبٍ تتساوى
            // قيمُه يُسقط صفوفاً أو يكررها عند حدود الصفحات — قرعةُ المحرّكين نفسها.
            // وكلُّ قطعةٍ تُرمَّز وتُكتب ثم تُنسى: لا يتراكم الجدولُ في الذاكرة.
            DB::table($def['table'])->whereNull('deleted_at')
                ->chunkById(500, function ($part) use (&$n, $map, $lists, $rest, $must, $key, $put, $enc) {
                    $parts = [];
                    foreach ($part as $row) {
                        $rec = ['id' => $row->id, '_v' => $row->version ?? 1];
                        if (! empty($row->archived)) $rec['_arch'] = true;
                        // التواريخ والنسبة تُنسَخ: كانت الاستعادة تدوس تاريخ إنشاء
                        // كل سجل بـnow() وتفقد منشئه — فينكسر كل فرزٍ زمني بعدها
                        if (! empty($row->created_at)) $rec['_ca'] = (string) $row->created_at;
                        if (! empty($row->updated_at)) $rec['_ua'] = (string) $row->updated_at;
                        if (! empty($row->created_by)) $rec['_cb'] = $row->created_by;
                        foreach ($map as $col => $fk) {
                            $v = $row->{$col} ?? null;
                            if ($v === null || ($v === '' && ! isset($must[$col]))) continue;
                            // القوائمُ المخزنة JSON تعود مصفوفات (الاستيراد يعيد ترميزها)،
                            // ولا يُمسّ نصٌّ كتبه إنسان: ملاحظةٌ شكلُها JSON كانت تعود بلا أسطرها
                            if (isset($lists[$col]) && is_string($v) && strlen($v) > 1 && ($v[0] === '[' || $v[0] === '{')) {
                                $d = json_decode($v, true);
                                if (is_array($d)) $v = $d;
                            }
                            $rec[$fk] = $v;
                        }
                        if (! empty($row->custom)) {
                            foreach ((array) (json_decode($row->custom, true) ?: []) as $ck => $cv) $rec[$ck] = $cv;
                        }
                        if ($x = self::rest($row, $rest)) $rec['_x'] = $x;
                        $parts[] = $enc($rec);
                    }
                    if (! $parts) return;
                    // الوحدةُ الفارغة لا مفتاحَ لها (كما كانت) — فالمفتاحُ يُفتح مع أوّل صفّ
                    $put(($n === 0 ? ',' . $enc((string) $key) . ':[' : ',') . implode(',', $parts));
                    $n += count($parts);
                });

            if ($n) { $put(']'); $total += $n; }
        }

        // الجداول التشغيلية الخام — أعمدتها كما هي، بمحذوفاتها الناعمة (أمانة النسخة)
        $opened = false;   // `_tables` لا يُفتح إلا مع أوّل صفٍّ خام (كما كان غيابُه حين لا صفّ)
        foreach (self::RAW_TABLES as $t) {
            if (! Schema::hasTable($t)) continue;
            $n = 0;
            DB::table($t)->chunkById(500, function ($part) use (&$n, &$opened, $t, $put, $enc) {
                $parts = [];
                foreach ($part as $row) $parts[] = $enc((array) $row);
                if (! $parts) return;
                if ($n === 0) {
                    $head = ($opened ? ',' : ',"_tables":{') . $enc($t) . ':[';
                    $opened = true;
                } else {
                    $head = ',';
                }
                $put($head . implode(',', $parts));
                $n += count($parts);
            });
            if ($n) { $put(']'); $total += $n; }
        }
        if ($opened) $put('}');

        // الإعدادات
        $put(',"settings":' . $enc(DB::table('settings')->pluck('value', 'key')
            ->map(fn ($v) => json_decode($v, true) ?? $v)->all()) . '}');

        return $total;
    }

    /**
     * أعمدةٌ ليست حقولاً في النموذج، بقيمها كما هي محفوظة: ما ينفّذه طلبُ الموافقة ومن حسمه، ومفتاحُ منع تكرار القيد،
     * وأوقاتُ الحضور. كانت تسقط من النسخة بصمت، فيعود السجلُّ بعنوانه بلا أثره.
     *
     * @param array<int, string> $cols
     * @return array<string, mixed>
     */
    private static function rest(object $row, array $cols): array
    {
        return array_filter(array_intersect_key((array) $row, array_flip($cols)), fn ($v) => $v !== null);
    }
}
