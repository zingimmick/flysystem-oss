<?php

declare(strict_types=1);

namespace Zing\Flysystem\Oss\Tests;

use OSS\Model\ObjectInfo;
use OSS\Model\ObjectListInfo;
use OSS\Model\PrefixInfo;
use OSS\OssClient;
use Zing\Flysystem\Oss\OssAdapter;

/**
 * Reproduction tests for implicit directory misdetection.
 *
 * A directory can exist only through keys beneath it. In that case a delimiter
 * listing returns no Contents entry and exposes the directory in CommonPrefixes.
 * These tests also guard the explicit directory-marker and empty-directory cases.
 *
 * testImplicitDirectoryExists() is expected to fail until directoryExists() checks
 * both objects and common prefixes.
 *
 * @internal
 */
final class ImplicitDirectoryExistsTest extends TestCase
{
    /**
     * @var \Mockery\MockInterface&\OSS\OssClient
     */
    private $legacyMock;

    private OssAdapter $ossAdapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->legacyMock = \Mockery::mock(OssClient::class);
        $this->ossAdapter = new OssAdapter($this->legacyMock, 'test');
    }

    public function testImplicitDirectoryExists(): void
    {
        // Only a child prefix exists; there is no directory marker in the object list.
        $this->expectListPage($this->page([], [new PrefixInfo('dir/sub/')]));

        $this->assertTrue($this->ossAdapter->directoryExists('dir'));
    }

    public function testExplicitDirectoryMarkerExists(): void
    {
        $this->expectListPage($this->page([new ObjectInfo('dir/', '', '', '', '', '')], []));

        $this->assertTrue($this->ossAdapter->directoryExists('dir'));
    }

    public function testEmptyDirectoryDoesNotExist(): void
    {
        $this->expectListPage($this->page([], []));

        $this->assertFalse($this->ossAdapter->directoryExists('dir'));
    }

    /**
     * @param list<\OSS\Model\ObjectInfo> $objects
     * @param list<\OSS\Model\PrefixInfo> $prefixes
     */
    private function page(array $objects, array $prefixes): ObjectListInfo
    {
        return new ObjectListInfo(
            'test',
            'dir/',
            '',
            '',
            '1000',
            '/',
            null,
            $objects,
            $prefixes
        );
    }

    private function expectListPage(ObjectListInfo $page): void
    {
        $this->legacyMock->shouldReceive('listObjects')
            ->once()
            ->withArgs([
                'test',
                [
                    'prefix' => 'dir/',
                    'delimiter' => '/',
                    'max-keys' => 1,
                ],
            ])
            ->andReturn($page);
    }
}
