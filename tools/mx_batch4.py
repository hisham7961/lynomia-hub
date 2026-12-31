import json,re,os
P='app/Support/Metrics/Planning'; T='tests/Feature'; A='app/Support/Platform/Approvals'
U={}
def row(i,code,tests,entry,gap='—',status='done',**kw):
    U[i]={'hub_code':code,'hub_tests':tests,'entry_points':entry,'gap':gap,'status':status,**kw}
off=' مطفأة لكل شركة حتى يفتحها المالك'
row('B-038',f'{P}/{{Basis,BudgetPlan,BudgetReading}}.php; app/Http/Controllers/Web/CompanyOutlookController.php',f'{T}/Planning/{{BudgetPlanTest,BudgetReadingTest}}.php; {T}/Review4/PlanningSoundTest.php','/company-outlook/budget؛ /m/budgets','القدرة planning.budgets'+off)
row('E-046',f'{P}/{{BudgetPlan,Commitments,Booked}}.php',f'{T}/Planning/{{BudgetPlanTest,BudgetReadingTest,BookedTest}}.php','/company-outlook','القدرة planning.budgets'+off)
row('B-050',f'{P}/{{Track,History}}.php',f'{T}/Planning/TrackTest.php','/company-outlook')
row('B-045',f'{P}/{{Forecast,Methods,Ramadan,CashAhead,InTransit,Settling}}.php',f'{T}/Planning/{{TrackTest,CashAheadTest,OutlookScreenTest}}.php','/company-outlook؛ /api/mobile/v1/ops/outlook','القدرة planning.forecast'+off+'؛ أثر رمضان يُقال ولا يُعالَج')
row('B-046',f'{P}/{{Levers,Trials}}.php',f'{T}/Planning/OutlookScreenTest.php','/company-outlook','القدرة planning.forecast'+off)
row('E-050',f'{P}/{{Levers,Trials}}.php',f'{T}/Planning/OutlookScreenTest.php','/company-outlook','القدرة planning.forecast'+off)
row('C-031','app/Support/Ai/Ask/Tools/{OutlookTool,SalesForecastTool}.php; app/Support/Ai/Verify/AnswerFigures.php',f'{T}/Planning/OutlookAskTest.php; tests/Unit/Ai/AnswerFiguresTest.php','اسأل Hub','الحكم بالكلمات، فقد تفوته صيغة غريبة')
row('C-032','app/Support/Ai/Ask/Tools/{CashAheadTool,WhatIfTool}.php',f'{T}/Planning/OutlookAskTest.php','اسأل Hub')
row('F-009','app/Support/Insights/Planning/RangeChart.php; resources/views/companyoutlook/_chart.blade.php',f'{T}/Planning/OutlookScreenTest.php','/company-outlook')
row('F-003','resources/views/partials/change.blade.php',f'{T}/FigureTest.php','كل شاشة تعرض تغيراً')
row('F-008','public/js/lds.js; resources/views/lds/chart.blade.php',f'{T}/{{ChartStatesTest,ChartMoneyDigitsTest}}.php','كل رسم')
row('F-011','app/Support/Reports/Charts/DayGrid.php; resources/views/partials/charts/days.blade.php; app/Support/Metrics/SalesDays.php',f'{T}/Sales/SalesDaysTest.php','مبيعات الشركة')
row('F-014','app/Support/Reports/Charts/Gaps.php; resources/views/lds/chart.blade.php; design/CHARTS.md',f'{T}/ChartStatesTest.php','كل رسم')
row('B-026','resources/views/sales/dashboard.blade.php; app/Support/helpers.php',f'{T}/SalesDashboardTest.php','/sales/dashboard','الاسم صار «العروض والفرص»')
row('D-060','config/hub_features.php; app/Support/Platform/FeatureRegistry.php',f'{T}/FeatureKeysAreRegisteredTest.php','إعدادات القدرات')
row('D-069','app/Console/Commands/{HubBackup,HubImportJson}.php',f'{T}/Workforce/RestoredGovernanceTest.php','hub:backup؛ hub:import')
row('D-007','app/Support/Security/Sessions.php; app/Support/Mobile/PushService.php',f'{T}/EndedAccessReachesThePhoneTest.php','ملفي؛ إدارة المستخدمين؛ التطبيق')
row('D-006','app/Support/Platform/TwoPeople.php; app/Http/Controllers/Web/{UserController,PasswordResetController,ActivationController}.php; app/Models/User.php',f'{T}/Platform/WhoKnowsAPasswordTest.php','إدارة المستخدمين؛ ملفي؛ الدخول من التطبيق','من فتح الحساب يُعدّ شخصاً واحداً مع صاحبه بإعداد approval.makers_apart، مطفأ حتى قرار المالك')
row('D-005','app/Support/Security/StepUp.php; app/Support/Platform/ApprovalService.php; app/Support/Insights/Strategy/PlanDesk.php; app/Support/Metrics/Planning/BudgetPlan.php',f'{T}/Platform/FormalApprovalsAskWhoTest.php; {T}/Strategy/PlanApprovalAsksWhoTest.php','كل اعتماد رسمي','طلبات الموافقة والشراء والرواتب بإعداد approval.stepup، مطفأ حتى قرار المالك')
row('E-048','app/Support/Insights/KpiCentre.php; app/Models/KpiDef.php',f'{T}/Platform/KpiRuleTest.php','مركز المؤشرات؛ التطبيق')
row('B-030','app/Support/Insights/CeoBoard.php; app/Support/Metrics/SalesMetrics.php',f'{T}/Platform/CeoNumbersMatchReportsTest.php','/ceo')
row('E-053','app/Support/Insights/{OneCause,ActionCenter,AttentionQueue,CeoBoard}.php; app/Console/Commands/HubDigest.php',f'{T}/Platform/OneCauseOneLineTest.php','/control؛ /recommendations؛ /ceo؛ الموجز اليومي والأسبوعي','ثلاثة أصناف لا يعرف وحدتها إلا من يكتبها تبقى سطرين')
row('E-080',f'{A}/{{ApprovalContent,ApprovalChanges,ApprovalWords}}.php; app/Support/Platform/ApprovalService.php',f'{T}/Platform/{{ApprovalContentTest,ApprovalRaceTest}}.php; {T}/Mobile/MobileApprovalContentTest.php','/m/approvals؛ الصندوق؛ بوابتي؛ التطبيق')
row('D-036',f'{A}/ApprovalLife.php',f'{T}/Platform/{{ApprovalLifeTest,ApprovalRaceTest}}.php','/m/approvals؛ التطبيق','المهلة بإعداد approval.expire_days، صفر حتى قرار المالك')
row('D-037',f'{A}/{{ApprovalLife,ApprovalEvents}}.php; app/Models/ApprovalEvent.php',f'{T}/Platform/ApprovalLifeTest.php','/m/approvals؛ بوابتي؛ التطبيق')
row('D-013','app/Support/Access/{CompanyGrants,CompanyGrantDesk}.php',f'{T}/Platform/{{CompanyGrantsTest,CompanyGrantStartTest,CompanyGrantRollbackTest}}.php','صفحة الحساب')
row('D-046','app/Support/Collaboration/{QuietHours,NotificationUrgency,NotificationChannels,HeldMessage}.php',f'{T}/Platform/{{QuietHoursTest,NotificationChannelsTest}}.php','مركز المراسلة؛ التخصيص؛ التطبيق','ساعات الهدوء مطفأة حتى يكتبها المالك')
row('D-044','app/Support/Ops/{AlertEscalation,AlertEngine,AlertFindings}.php',f'{T}/Platform/{{AlertEscalationUpTest,EscalationTest}}.php','مركز التنبيهات؛ صفحة الإشعار؛ التطبيق','الصعود إلى المدير بإعداد notify.escalate_up_hours، صفر حتى قرار المالك')
row('D-038',f'{A}/ApprovalChain.php',f'{T}/Platform/ApprovalChainTest.php','/m/approvals؛ التطبيق','بإعداد approval.chain_ordered، مطفأ حتى قرار المالك (١١)')
row('D-032','app/Support/Access/RecordReads.php',f'{T}/Platform/RecordReadsTest.php','صفحة السجل؛ محلل تغطية التدقيق؛ التطبيق','أي الوحدات تسجّل قراءها: قرار المالك')
def ex(s):
    m=re.search(r'\{([^}]*)\}',s)
    if not m: return [s]
    return [y for x in m.group(1).split(',') for y in ex(s[:m.start()]+x+s[m.end():])]
miss=0
roots=['/tmp/w/t/platform8/','/tmp/w/t/approvals4/','/tmp/w/t/join4/']
for i,r in U.items():
    for c in ('hub_code','hub_tests'):
        for part in r[c].split('; '):
            for f in ex(part):
                if not any(os.path.exists(R+f) for R in roots): print('MISSING',i,f); miss+=1
json.dump(U,open('/tmp/w/mx_batch4.json','w'),ensure_ascii=False,indent=1); print(len(U),'rows, missing',miss)
