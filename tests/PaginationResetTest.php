<?php

declare(strict_types=1);

namespace Zing\Flysystem\Oss\Tests;

use League\Flysystem\FileAttributes;
use OSS\Model\ObjectInfo;
use OSS\Model\ObjectListInfo;
use OSS\OssClient;
use Zing\Flysystem\Oss\OssAdapter;

/**
 * Reproduction for issue #1: listDirObjects() loses every page but the last.
 *
 * processObjects() reinitializes $result['objects'] = [] at the start of each
 * page, so the pages accumulated by the while-loop in listDirObjects() are
 * thrown away. Consequence: listContents() returns only objects from the last
 * page, and deleteDirectory() only deletes keys from the last page.
 *
 * This test adds NO source changes. It is expected to FAIL on the current code
 * and PASS once processObjects() appends instead of resetting.
 *
 * @internal
 */
final class PaginationResetTest extends TestCase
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

    public function testListContentsReturnsObjectsFromEveryPage(): void
    {
        // Page 1 carries a next marker, so listDirObjects() must issue a
        // second request with marker='marker-1'.
        $this->legacyMock->shouldReceive('listObjects')
            ->withArgs([
                'test', [
                    'prefix' => '',
                    'max-keys' => 1000,
                    'delimiter' => '',
                    'marker' => '',
                ],
            ])
            ->andReturn(new ObjectListInfo('test', '', '', 'marker-1', '1000', '', null, [
                new ObjectInfo('page1.txt', '2021-05-31T15:23:24.217Z', 'etag1', '', '5', 'STANDARD'),
            ], []));

        $this->legacyMock->shouldReceive('listObjects')
            ->withArgs([
                'test', [
                    'prefix' => '',
                    'max-keys' => 1000,
                    'delimiter' => '',
                    'marker' => 'marker-1',
                ],
            ])
            ->andReturn(new ObjectListInfo('test', '', '', '', '1000', '', null, [
                new ObjectInfo('page2.txt', '2021-05-31T15:23:24.217Z', 'etag2', '', '6', 'STANDARD'),
            ], []));

        $paths = [];
        foreach ($this->ossAdapter->listContents('', true) as $item) {
            if ($item instanceof FileAttributes) {
                $paths[] = $item->path();
            }
        }

        // Expected: ['page1.txt', 'page2.txt']
        // Current bug: processObjects() resets $result['objects'] on page 2,
        // so only ['page2.txt'] survives -> this assertion fails and reproduces #1.
        $this->assertSame(['page1.txt', 'page2.txt'], $paths);
    }
}
