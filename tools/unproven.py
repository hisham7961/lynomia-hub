import re
p='tests/Feature/WritingRoutesAuthzRound7Test.php'
s=open(p,encoding='utf-8').read()
s=s.replace("array_slice($unproven, 0, 20)","array_slice($unproven, 0, 200)").replace("assertLessThan(60,","assertLessThan(1,").replace("class WritingRoutesAuthzRound7Test","class TmpUnprovenTest")
open('tests/Feature/TmpUnprovenTest.php','w',encoding='utf-8').write(s)
