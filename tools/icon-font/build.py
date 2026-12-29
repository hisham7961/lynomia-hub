#!/usr/bin/env python3
"""يبني خطَّ «Lynomia Icons»: كلُّ رمزٍ تعبيريٍّ تكتبه القوالبُ ⇒ أيقونةُ Lucide خطّيةٌ واحدةُ الطراز.

لماذا خطٌّ لا استبدالُ قوالب؟ الرموزُ مكتوبةٌ في ٤٠٠+ قالبٍ وفي سجلّ الوحدات وفي بيانات
المستخدمين؛ الخطُّ يوحّدها كلَّها (ويوحّد الويبَ والجوال) والنصُّ يبقى نصّاً: قارئُ الشاشة
والنسخُ والاختبارات لا تتغيّر.

الاستعمال:  python3 build.py <lucide-static dir> <خارج.woff2> [خارج.ttf]
المصدر:     npm i lucide-static  (رخصة ISC — تُنسخ مع الخطّ)
"""
import json, os, sys
from fontTools import subset
from fontTools.ttLib import TTFont, newTable
from fontTools.ttLib.tables._c_m_a_p import CmapSubtable
from fontTools.pens.ttGlyphPen import TTGlyphPen
from fontTools.pens.transformPen import TransformPen
from fontTools.colorLib.builder import buildCOLR, buildCPAL
from fontTools.feaLib.builder import addOpenTypeFeaturesFromString

here = os.path.dirname(os.path.abspath(__file__))
src, outs = sys.argv[1], sys.argv[2:]
MAP = json.load(open(os.path.join(here, 'map.json'), encoding='utf8'))
CP = json.load(open(os.path.join(src, 'font', 'codepoints.json')))
# مؤشّراتُ الحالة: لونُها هو معناها فلا تُجرَّد منه — دوائرُ مسطّحةٌ بألوان النظام الدلاليّة
DOTS = {'🔴': '#D2483A', '🟠': '#D9822B', '🟡': '#D9A514', '🟢': '#1F9D61', '🔵': '#2F74C0',
        '🟣': '#7C5CC4', '⚪': '#A9B4B8', '⚫': '#3B474B', '🟤': '#8A6A4F'}
# متتالياتُ ZWJ تُختزل إلى أيقونةٍ واحدة
SEQ = {'🧑‍💻': 'laptop', '🧑‍💼': 'briefcase', '🧑‍⚖': 'scale', '👨‍💼': 'briefcase', '👨‍💻': 'laptop',
       '👨‍🔧': 'wrench', '🧑‍🔧': 'wrench', '👨‍👩‍👧': 'users', '🧑‍🏫': 'graduation-cap'}

missing = sorted({n for n in list(MAP.values()) + list(SEQ.values()) if n not in CP})
if missing: sys.exit('أسماءٌ لا يعرفها Lucide: ' + ', '.join(missing))

base = TTFont(os.path.join(src, 'font', 'lucide.ttf'))
lcmap, lglyf, upm = base.getBestCmap(), base.getGlyphSet(), base['head'].unitsPerEm
UPM, ADV = 1000, 1120
S = UPM / upm * 1.06
glyphs, metrics, cmap = {}, {}, {}

def put(name, draw, adv):
    pen = TTGlyphPen(None); draw(pen); glyphs[name] = pen.glyph(); metrics[name] = (adv, 0)

put('.notdef', lambda p: None, ADV); put('zero', lambda p: None, 0)
bounds = base['hhea']
mid = (base['hhea'].ascent + base['hhea'].descent) / 2 * (UPM / upm)
def icon(n):
    g = 'i_' + n.replace('-', '_')
    if g not in glyphs:
        gn = lcmap[CP[n]]
        adv = base['hmtx'][gn][0] * S
        # المنتصفُ البصريّ على منتصف ارتفاع الحرف العربيّ/اللاتينيّ (≈0.36em)
        put(g, lambda p: lglyf[gn].draw(TransformPen(p, (S, 0, 0, S, (ADV - adv) / 2, 360 - mid * 1.06))), ADV)
    return g

for e, n in MAP.items(): cmap[ord(e[0])] = icon(n)
for n in SEQ.values(): icon(n)
def dot(p, r=300, cx=ADV / 2, cy=360):
    k = r * .5523
    p.moveTo((cx + r, cy))
    from fontTools.pens.cu2quPen import Cu2QuPen
    q = Cu2QuPen(p, 1.0)
    q.moveTo((cx + r, cy)); q.curveTo((cx + r, cy + k), (cx + k, cy + r), (cx, cy + r))
    q.curveTo((cx - k, cy + r), (cx - r, cy + k), (cx - r, cy)); q.curveTo((cx - r, cy - k), (cx - k, cy - r), (cx, cy - r))
    q.curveTo((cx + k, cy - r), (cx + r, cy - k), (cx + r, cy)); q.closePath()
def dotpen(p):
    from fontTools.pens.recordingPen import RecordingPen
    r = RecordingPen(); dot(r); r.value = r.value[1:]; r.replay(p)
colr, pal = {}, []
for i, (e, c) in enumerate(DOTS.items()):
    g, l = f'dot{i}', f'dot{i}_c'
    put(g, dotpen, ADV); put(l, dotpen, ADV); cmap[ord(e)] = g
    colr[g] = [(l, i)]; pal.append(tuple(int(c[k:k + 2], 16) / 255 for k in (1, 3, 5)) + (1.0,))
for cp in [0xFE0F, 0x200D, *range(0x1F3FB, 0x1F400)]: cmap[cp] = 'zero'

from fontTools.fontBuilder import FontBuilder
fb = FontBuilder(UPM, isTTF=True); order = list(glyphs)
fb.setupGlyphOrder(order); fb.setupCharacterMap({k: v for k, v in cmap.items()})
fb.setupGlyf(glyphs); fb.setupHorizontalMetrics(metrics)
fb.setupHorizontalHeader(ascent=930, descent=-210)
fb.setupNameTable({'familyName': 'Lynomia Icons', 'styleName': 'Regular',
                   'licenseDescription': 'Outlines from Lucide (ISC License)', 'licenseInfoURL': 'https://lucide.dev/license'})
fb.setupOS2(sTypoAscender=930, sTypoDescender=-210, usWinAscent=930, usWinDescent=210); fb.setupPost()
f = fb.font
f['COLR'] = buildCOLR(colr); f['CPAL'] = buildCPAL([pal])
# «الرمز + FE0F» يُعلَن صراحةً (cmap 14) كي لا يهرب المتصفّح إلى خطّ النظام الملوّن
vs = CmapSubtable.newSubtable(14); vs.platformID, vs.platEncID, vs.language = 0, 5, 0; vs.cmap = {}
vs.uvsDict = {0xFE0F: [(cp, None) for cp in sorted(cmap) if cmap[cp] != 'zero']}
f['cmap'].tables.append(vs)
def gid(cp): return cmap[cp]
rules = []
for s, n in SEQ.items():
    if all(ord(c) in cmap for c in s): rules.append(f"sub {' '.join(gid(ord(c)) for c in s)} by {icon(n)};")
addOpenTypeFeaturesFromString(f, 'feature ccmp { ' + ' '.join(sorted(rules, key=len, reverse=True)) + ' } ccmp;')
for o in outs:
    f.flavor = 'woff2' if o.endswith('.woff2') else None
    f.save(o); print(o, os.path.getsize(o), 'bytes')
rng = ', '.join('U+%X' % c for c in sorted(cmap) if c not in (0x200D,))
open(os.path.join(here, 'unicode-range.txt'), 'w').write(rng + '\n')
