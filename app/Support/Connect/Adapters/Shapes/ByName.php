<?php

namespace App\Support\Connect\Adapters\Shapes;

/**
 * إلى أيِّ نوعِ كلفةٍ تنتمي خدمةُ سحابة، بكلماتٍ في اسمها. السحاباتُ تسمّي مئاتِ الخدمات ولا تسمّي أنواعاً. وما لا
 * توافقه كلمةٌ «غير ذلك» لا أقربُها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/ByName.php
 */
final class ByName
{
    /** تقوم أوّلُ ما يوافق، فالكلماتُ الأضيقُ أوّلاً. */
    private const KINDS = [
        'support' => ['support'],
        'ai' => ['bedrock', 'sagemaker', 'vertex', 'openai', 'cognitive', 'foundry', 'machine learning', 'gemini', 'workers ai', 'textract', 'rekognition', 'genai'],
        'database' => ['database', 'dynamodb', 'elasticache', 'redshift', 'documentdb', 'neptune', 'memorydb', 'sql', 'spanner', 'bigtable', 'firestore', 'memorystore', 'redis', 'cosmos', 'mongodb', 'postgres', 'mysql', 'valkey', 'kafka'],
        'storage' => ['storage', 'block store', 'file system', 'glacier', 'backup', 'spaces', 'volume', 'snapshot', 'r2', 'files'],
        'network' => ['cloudfront', 'cdn', 'route 53', 'dns', 'load balanc', 'virtual private cloud', 'virtual network', 'data transfer', 'bandwidth', 'api gateway', 'vpn', 'networking', 'floating ip', 'primary ip', 'argo', 'zone'],
        'compute' => ['compute', 'ec2', 'lambda', 'container', 'kubernetes', 'lightsail', 'fargate', 'virtual machine', 'app service', 'functions', 'cloud run', 'droplet', 'gpu', 'app platform', 'workers', 'server'],
        'tool' => ['cloudwatch', 'monitor', 'logging', 'log analytics', 'key management', 'key vault', 'secrets', 'codebuild', 'actions', 'registry', 'config'],
    ];

    public static function of(string $name): string
    {
        $name = mb_strtolower($name);

        foreach (self::KINDS as $kind => $words) {
            foreach ($words as $word) {
                if (preg_match('/(?<![a-z0-9])'.preg_quote($word, '/').'/', $name) === 1) {
                    return $kind;
                }
            }
        }

        return 'other';
    }
}
