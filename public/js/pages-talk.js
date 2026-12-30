/* صفحاتُ التواصل والاستكشاف — لمساتُ عرضٍ فقط، والصفحةُ تعمل كاملةً بدونها. */
(function () {
    'use strict';
    // المستكشف: على الشاشة الواسعة تظهر اللوحةُ والشجرةُ معاً
    var viz = document.getElementById('gmode-viz');
    if (viz && window.matchMedia('(min-width:1100px)').matches) {
        window.addEventListener('load', function () { viz.click(); });
    }
})();
