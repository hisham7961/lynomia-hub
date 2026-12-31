<?php

/*
 * الطرفُ الآخر في تعاطلٍ حقيقيّ: يمسك الصفَّ الثاني ثم يطلب الأوّل، ومعاملتُه أثقل فتختار القاعدةُ غيرَه ضحيّة. ولا يُبقي شيئاً.
 * المعطيات: معرّفُ الأوّل، ومعرّفُ الثاني (من `companies`). والقاعدةُ من البيئة كما يقرؤها الاختبار.
 */
$db = new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->beginTransaction();
$put = $db->prepare('INSERT INTO cache (`key`, `value`, expiration) VALUES (?, ?, 0)');
for ($i = 0; $i < 400; $i++) $put->execute(['deadlock-' . getmypid() . '-' . $i, 'x']);
$set = $db->prepare('UPDATE companies SET updated_at = NOW(), name_en = ? WHERE id = ?');
$set->execute(['x', $argv[2]]);
echo "ready\n";
$set->execute(['x', $argv[1]]);
$db->rollBack();
