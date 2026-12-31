import re
R='/tmp/w/t/final4/docs/integration/premier/batches/'
runs='''الحزمةُ كاملةً على نتيجة الضمّ (الدفعةُ ٤ كلُّها)، لا على هذه الملفّات وحدَها:

| المحرّك | الاختبارات | النتيجة |
|---|---|---|
| SQLite | 7785 | سقط اثنان، أُصلحا وأُعيد ملفّاهما فنجحا: ربحيةُ الارتباط كانت تكتب الدولارَ بثلاث منازل، واختبارٌ يقارن JSON بترتيب مفاتيحه فيسقط على MySQL 8 |
| MariaDB 10.11 | 7785 | نجحت، وتُخطّي 2 |

و`phpstan` بلا بندٍ جديد. MySQL 8 وPHP 8.2 يشغّلهما CI عند الدفع.'''
for f in ('18-figures.md','19-platform-small.md'):
    p=R+f; s=open(p,encoding='utf-8').read(); assert s.count('@@RUNS@@')==1
    open(p,'w',encoding='utf-8').write(s.replace('@@RUNS@@',runs))
p='/tmp/w/progress_644.py'; s=open(p,encoding='utf-8').read()
def rep(a,b):
    global s
    assert s.count(a)==1,(s.count(a),a[:60]); s=s.replace(a,b)
i=s.index('راجعها ثلاثة مراجعين مستقلين (18'); print(s[i:i+140])
j=s.index('فجوات عقد الخادم للتطبيق (`merge8/mobile-gaps`)'); print(s[j:j+140])
k=s.index('إصلاحات Hub القائم v2.635.4 (`fix/v2.635.4`)'); print(s[k:k+260])
