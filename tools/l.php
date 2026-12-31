<?php $__env->startSection('title', 'خيط التتبع'); ?>
<?php $__env->startSection('content'); ?>
<div class="hero">
    <div>
        <h2>🧵 خيط التتبع الكامل</h2>
        <div class="sub">
            من الفكرة إلى النشر: <b>طلب → متطلب → مهمة → تغيير → إصدار → نشر → نتيجة</b>.
            الخيط يمر بالسجل الذي بدأت منه: أسلافه صعوداً ونسله نزولاً — لا فروع إخوته.
        </div>
    </div>
</div>

<?php
    // الخيط لا يقفز مرحلة — فالفراغ الوحيد الممكن هو انقطاعه عند طرفيه
    $spineKeys = ['requests', 'feats', 'tasks', 'changes', 'deploys'];
    $has = array_map(fn ($k) => $cols[$k] && $cols[$k]['rows']->count(), array_combine($spineKeys, $spineKeys));
    $upBreak   = ! $has['requests'] && ($has['feats'] || $has['tasks'] || $has['changes'] || $has['deploys']);
    $downBreak = ! $has['deploys'] && ($has['requests'] || $has['feats'] || $has['tasks'] || $has['changes']);
?>
<?php if($upBreak || $downBreak): ?>
    <div class="flash wn" style="margin-bottom:12px">
        <?php if($upBreak): ?>⚠️ الخيط <b>لا يصل لطلب أصلي</b> — لا نعرف لماذا وُلد هذا العمل. اربط المتطلب بطلبه من حقل «خيط التتبع».<br><?php endif; ?>
        <?php if($downBreak): ?>⏳ الخيط <b>لم يبلغ النشر بعد</b> — إما العمل جارٍ فعلاً أو الرابط لم يُسجَّل.<?php endif; ?>
    </div>
<?php endif; ?>

<div class="tracecols" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px">
    <?php $__currentLoopData = $order; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $st): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
        <?php $c = $cols[$st]; ?>
        <div class="card pad0" style="overflow:hidden">
            <div style="padding:10px 12px;border-bottom:1px solid var(--brd);background:var(--pss)">
                <b><?php echo e($titles[$st]); ?></b>
                <?php if($c): ?><span class="bdg g"><?php echo e($c['rows']->count()); ?></span><?php endif; ?>
                <div class="sub"><?php echo e($c ? $c['def']['label'] : 'محجوبة عن دورك'); ?></div>
            </div>
            <div style="padding:8px 12px">
                <?php if(! $c): ?>
                    <div class="sub">🔒 لا تملك رؤية هذه الوحدة</div>
                <?php else: ?>
                    <?php $__empty_1 = true; $__currentLoopData = $c['rows']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $r): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
                        <?php $sc = $c['def']['status'] ?? null; ?>
                        <div style="padding:6px 0;border-bottom:1px dashed var(--brd)" <?php if($r->id === $id): ?> class="on" <?php endif; ?>>
                            <a href="<?php echo e(route('m.show', [$st, $r->id])); ?>">
                                <?php echo e($r->id === $id ? '📍 ' : ''); ?><b><?php echo e(\Illuminate\Support\Str::limit((string) ($r->{$c['display']} ?? $r->id), 40)); ?></b>
                            </a>
                            <div class="sub">
                                <?php if($sc && $r->{$sc}): ?><span class="bdg"><?php echo e($r->{$sc}); ?></span><?php endif; ?>
                                <?php if($st === 'feats' && isset($r->test) && $r->test): ?><span class="bdg <?php echo e($r->test === 'نجح' ? 'ok' : ($r->test === 'فشل' ? 'bad' : '')); ?>">اختبار: <?php echo e($r->test); ?></span><?php endif; ?>
                                <span class="mono"><?php echo e(optional($r->created_at)->format('m-d')); ?></span>
                            </div>
                        </div>
                    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
                        <div class="sub" style="padding:6px 0">لا سجلات في هذه المرحلة</div>
                    <?php endif; ?>
                    <div style="margin:8px 0 4px">
                        <a class="btn ghost xs" href="<?php echo e(route('m.index', $st)); ?>">فتح الوحدة ←</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
</div>

<div class="card" style="margin-top:12px">
    <h3>كيف يُبنى الخيط؟</h3>
    <div class="sub" style="line-height:2">
        الروابط صريحة لا تخمينية: المتطلب يشير لطلبه بحقل «الطلب الأصلي»، والمهمة لمتطلبها،
        والتغيير لمهمته، والنشر لتغييره وإصداره وحادثه إن وقع.<br>
        📍 السجل الذي بدأت منه مُعلَّم — والمرحلة الفارغة بين مرحلتين موصولتين تعني رابطاً لم يُسجَّل، لا عملاً لم يحدث.
    </div>
</div>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('layouts.app', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>