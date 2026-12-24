<?php

declare(strict_types=1);

namespace Zing\Flysystem\Oss\Tests;

use League\Flysystem\Config;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\Visibility;
use OSS\Core\OssException;
use OSS\OssClient;
use Zing\Flysystem\Oss\OssAdapter;

/**
 * @internal
 */
final class InheritedAclTest extends TestCase
{
    /**
     * @var \Mockery\MockInterface&\OSS\OssClient
     */
    private $client;

    private OssAdapter $ossAdapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = \Mockery::mock(OssClient::class);
        $this->ossAdapter = new OssAdapter($this->client, 'test');
    }

    public function testVisibilityResolvesDefaultObjectAclFromPrivateBucket(): void
    {
        $this->mockObjectAcl('file.txt', 'default');
        $this->client->shouldReceive('getBucketAcl')
            ->once()
            ->withArgs(['test'])
            ->andReturn(OssClient::OSS_ACL_TYPE_PRIVATE);

        $this->assertSame(Visibility::PRIVATE, $this->ossAdapter->visibility('file.txt')->visibility());
    }

    public function testVisibilityResolvesDefaultObjectAclFromPublicBucket(): void
    {
        $this->mockObjectAcl('file.txt', 'default');
        $this->client->shouldReceive('getBucketAcl')
            ->once()
            ->withArgs(['test'])
            ->andReturn(OssClient::OSS_ACL_TYPE_PUBLIC_READ);

        $this->assertSame(Visibility::PUBLIC, $this->ossAdapter->visibility('file.txt')->visibility());
    }

    public function testVisibilityWrapsBucketAclFailure(): void
    {
        $exception = new OssException('bucket ACL request failed');
        $this->mockObjectAcl('file.txt', 'default');
        $this->client->shouldReceive('getBucketAcl')
            ->once()
            ->withArgs(['test'])
            ->andThrow($exception);

        try {
            $this->ossAdapter->visibility('file.txt');
            $this->fail('Expected UnableToRetrieveMetadata to be thrown.');
        } catch (UnableToRetrieveMetadata $unableToRetrieveMetadata) {
            $this->assertSame($exception, $unableToRetrieveMetadata->getPrevious());
        }
    }

    public function testCopyPreservesDefaultObjectAcl(): void
    {
        $this->mockObjectAcl('source.txt', 'default');
        $this->client->shouldNotReceive('getBucketAcl');
        $this->client->shouldReceive('copyObject')
            ->once()
            ->withArgs([
                'test',
                'source.txt',
                'test',
                'destination.txt',
                [
                    OssClient::OSS_HEADERS => [
                        OssClient::OSS_OBJECT_ACL => 'default',
                    ],
                ],
            ])
            ->andReturn(null);

        $this->ossAdapter->copy('source.txt', 'destination.txt', new Config());
        $this->addToAssertionCount(1);
    }

    private function mockObjectAcl(string $path, string $acl): void
    {
        $this->client->shouldReceive('getObjectAcl')
            ->once()
            ->withArgs(['test', $path])
            ->andReturn($acl);
    }
}
