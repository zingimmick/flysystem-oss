<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use League\Flysystem\Config;
use OSS\Credentials\StaticCredentialsProvider;
use OSS\OssClient;
use Zing\Flysystem\Oss\OssAdapter;

$key = (string) getenv('OSS_KEY');
$secret = (string) getenv('OSS_SECRET');
$integrationBucket = (string) getenv('OSS_BUCKET');
$config = [
    'provider' => new StaticCredentialsProvider($key, $secret),
    'bucket' => $integrationBucket,
    'endpoint' => 'oss-cn-shanghai.aliyuncs.com',
    'cname' => false,
    'path_style' => '',
    'region' => '',
];

$client = new OssClient($config);
$probeBucket = 'dsh-acl-probe-' . strtolower(bin2hex(random_bytes(6)));
$object = 'source.txt';
$copy = 'copy.txt';
$created = false;
$result = [];

try {
    $result['integration_bucket_acl'] = $client->getBucketAcl($integrationBucket);

    $client->createBucket($probeBucket, OssClient::OSS_ACL_TYPE_PRIVATE);
    $created = true;
    $result['probe_bucket'] = $probeBucket;
    $result['probe_bucket_acl'] = $client->getBucketAcl($probeBucket);

    $probeConfig = $config;
    $probeConfig['bucket'] = $probeBucket;
    $probeClient = new OssClient($probeConfig);
    $probeAdapter = new OssAdapter($probeClient, $probeBucket);

    $probeClient->putObject($probeBucket, $object, 'probe', []);
    $result['object_acl_after_put_without_acl'] = $probeClient->getObjectAcl($probeBucket, $object);
    $result['adapter_visibility_after_put'] = $probeAdapter->visibility($object)
        ->visibility();

    $probeClient->putObjectAcl($probeBucket, $object, 'default');
    $result['object_acl_after_put_default'] = $probeClient->getObjectAcl($probeBucket, $object);
    $result['adapter_visibility_after_put_default'] = $probeAdapter->visibility($object)
        ->visibility();

    $probeAdapter->copy($object, $copy, new Config());
    $result['copy_target_acl'] = $probeClient->getObjectAcl($probeBucket, $copy);
    $result['copy_target_adapter_visibility'] = $probeAdapter->visibility($copy)
        ->visibility();
} catch (\Throwable $throwable) {
    $result['error_class'] = $throwable::class;
    $result['error_message'] = $throwable->getMessage();
    $result['error_chain'] = [];
    for ($exception = $throwable; $exception !== null; $exception = $exception->getPrevious()) {
        $entry = [
            'class' => $exception::class,
            'message' => $exception->getMessage(),
            'code' => $exception->getCode(),
        ];
        if (method_exists($exception, 'getErrorCode')) {
            $entry['error_code'] = $exception->getErrorCode();
        }

        if (method_exists($exception, 'getHTTPStatus')) {
            $entry['http_status'] = $exception->getHTTPStatus();
        }

        $result['error_chain'][] = $entry;
    }
} finally {
    if ($created) {
        foreach ([$object, $copy] as $path) {
            try {
                $client->deleteObject($probeBucket, $path);
            } catch (\Throwable) {
                // Ignore object cleanup failures; still attempt bucket cleanup.
            }
        }

        try {
            $client->deleteBucket($probeBucket);
            $result['probe_bucket_deleted'] = true;
        } catch (\Throwable $throwable) {
            $result['probe_bucket_deleted'] = false;
            $result['cleanup_error_class'] = $throwable::class;
            $result['cleanup_error_message'] = $throwable->getMessage();
        }
    }
}

echo 'OSS_ACL_PROBE_RESULT=' . json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
