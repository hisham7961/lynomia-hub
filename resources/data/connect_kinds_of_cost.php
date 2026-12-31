<?php

/** كلماتٌ في أسماء خدمات السحابات، ونوعُ كلفتها. تقوم أوّلُ ما يوافق، فالكلماتُ الأضيقُ أوّلاً. لـ`Connect\Adapters\Shapes\ByName` */
return [
    'support' => ['support'],
    'ai' => ['bedrock', 'sagemaker', 'vertex', 'openai', 'cognitive', 'foundry', 'machine learning', 'gemini', 'workers ai', 'textract', 'rekognition', 'genai'],
    'database' => ['database', 'dynamodb', 'elasticache', 'redshift', 'documentdb', 'neptune', 'memorydb', 'sql', 'spanner', 'bigtable', 'firestore', 'memorystore', 'redis', 'cosmos', 'mongodb', 'postgres', 'mysql', 'valkey', 'kafka'],
    'storage' => ['storage', 'block store', 'file system', 'glacier', 'backup', 'spaces', 'volume', 'snapshot', 'r2', 'files'],
    'network' => ['cloudfront', 'cdn', 'route 53', 'dns', 'load balanc', 'virtual private cloud', 'virtual network', 'data transfer', 'bandwidth', 'api gateway', 'vpn', 'networking', 'floating ip', 'primary ip', 'argo', 'zone'],
    'compute' => ['compute', 'ec2', 'lambda', 'container', 'kubernetes', 'lightsail', 'fargate', 'virtual machine', 'app service', 'functions', 'cloud run', 'droplet', 'gpu', 'app platform', 'workers', 'server'],
    'tool' => ['cloudwatch', 'monitor', 'logging', 'log analytics', 'key management', 'key vault', 'secrets', 'codebuild', 'actions', 'registry', 'config'],
];
