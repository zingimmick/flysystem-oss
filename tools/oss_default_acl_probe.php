<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use League\Flysystem\Config;
use OSS\Credentials\StaticCredentialsProvider;
use OSS\OssClient;
use Zing\Flysystem\Oss\OssAdapter;

$key = (string) getenv('OSS_KEY');
$secret = (string) getenv('OSS_SECRET');
$bucket = (string) getenv('OSS_BUCKET');
$config = [
    'provider' => new StaticCredentialsProvider($key, $secret),
    'bucket' => $bucket,
    'endpoint' => 'oss-cn-shanghai.aliyuncs.com',
    'cname' => false,
    'path_style' => '',
    'region' => '',
];

$client = new OssClient($config);
$adapter = new OssAdapter($client, $bucket);
$suffix = bin2hex(random_bytes(6));
$object = 'dsh-acl-probe/' . $suffix . '.txt';
$copy = 'dsh-acl-probe/' . $suffix . '-copy.txt';
$result = [
    'bucket_acl' => null,
    'object_acl_after_put_without_acl' => null,
    'adapter_visibility_after_put' => null,
    'object_acl_after_put_default' => null,
    'adapter_visibility_after_put_default' => null,
    'copy_target_acl' => null,
    'copy_target_adapter_visibility' => null,
];

try {
    $result['bucket_acl'] = $client->getBucketAcl($bucket);

    $client->putObject($bucket, $object, 'probe', []);
    $result['object_acl_after_put_without_acl'] = $client->getObjectAcl($bucket, $object);
    $result['adapter_visibility_after_put'] = $adapter->visibility($object)
        ->visibility();

    $client->putObjectAcl($bucket, $object, 'default');
    $result['object_acl_after_put_default'] = $client->getObjectAcl($bucket, $object);
    $result['adapter_visibility_after_put_default'] = $adapter->visibility($object)
        ->visibility();

    $adapter->copy($object, $copy, new Config());
    $result['copy_target_acl'] = $client->getObjectAcl($bucket, $copy);
    $result['copy_target_adapter_visibility'] = $adapter->visibility($copy)
        ->visibility();
} catch (\Throwable $throwable) {
    $result['error_class'] = $throwable::class;
    $result['error_message'] = $throwable->getMessage();
} finally {
    foreach ([$object, $copy] as $path) {
        try {
            $client->deleteObject($bucket, $path);
        } catch (\Throwable) {
            // Ignore cleanup failures; the probe result is already captured.
        }
    }
}

echo 'OSS_ACL_PROBE_RESULT=' . json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
