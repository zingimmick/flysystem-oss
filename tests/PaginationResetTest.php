<?php

declare(strict_types=1);

namespace Zing\Flysystem\Oss\Tests;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use OSS\Model\ObjectInfo;
use OSS\Model\ObjectListInfo;
use OSS\Model\PrefixInfo;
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
 * These tests add NO source changes. They are expected to FAIL on the current
 * code and PASS once listDirObjects() accumulates objects and prefixes across
 * all pages instead of resetting them.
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
        $this->expectListPage('', '', true, $this->page('marker-1', [$this->file('page1.txt')]));
        $this->expectListPage('marker-1', '', true, $this->page('', [$this->file('page2.txt')]));

        $paths = $this->paths($this->ossAdapter->listContents('', true));

        // Expected: ['page1.txt', 'page2.txt']
        // Current bug: processObjects() resets $result['objects'] on page 2,
        // so only ['page2.txt'] survives -> this assertion fails and reproduces #1.
        $this->assertSame(['page1.txt', 'page2.txt'], $paths['files']);
        $this->assertSame([], $paths['directories']);
    }

    public function testListContentsKeepsObjectsAndPrefixesAcrossShallowPages(): void
    {
        $this->expectListPage(
            '',
            'orders/',
            false,
            $this->page(
                'marker-1',
                [$this->file('orders/page1.txt')],
                [new PrefixInfo('orders/2026-01/')]
            )
        );
        $this->expectListPage(
            'marker-1',
            'orders/',
            false,
            $this->page(
                'marker-2',
                [$this->file('orders/page2.txt')],
                [new PrefixInfo('orders/2026-02/')]
            )
        );
        // The last page has no common prefixes. It must not clear the
        // prefixes collected from the preceding pages.
        $this->expectListPage(
            'marker-2',
            'orders/',
            false,
            $this->page('', [$this->file('orders/page3.txt')])
        );

        $paths = $this->paths($this->ossAdapter->listContents('orders', false));

        $this->assertSame(
            ['orders/page1.txt', 'orders/page2.txt', 'orders/page3.txt'],
            $paths['files']
        );
        $this->assertSame(
            ['orders/2026-01', 'orders/2026-02'],
            $paths['directories']
        );
    }

    public function testListContentsReturnsNothingForEmptyDirectory(): void
    {
        $this->expectListPage('', '', true, $this->page(''));

        $this->assertSame(
            [
                'files' => [],
                'directories' => [],
            ],
            $this->paths($this->ossAdapter->listContents('', true))
        );
    }

    public function testListContentsKeepsEarlierObjectsWhenFinalPageIsEmpty(): void
    {
        $this->expectListPage('', '', true, $this->page('marker-1', [$this->file('page1.txt')]));
        $this->expectListPage('marker-1', '', true, $this->page(''));

        $paths = $this->paths($this->ossAdapter->listContents('', true));

        $this->assertSame(['page1.txt'], $paths['files']);
        $this->assertSame([], $paths['directories']);
    }

    public function testDeleteDirectoryDeletesObjectsFromEveryPage(): void
    {
        $this->expectListPage(
            '',
            'dir/',
            true,
            $this->page('marker-1', [$this->file('dir/page1.txt'), $this->file('dir/page2.txt')])
        );
        $this->expectListPage('marker-1', 'dir/', true, $this->page('', [$this->file('dir/page3.txt')]));

        $deletedKeys = [];
        $this->legacyMock->shouldReceive('deleteObjects')
            ->once()
            ->withArgs(static function (...$arguments) use (&$deletedKeys): bool {
                $bucket = $arguments[0] ?? null;
                $keys = $arguments[1] ?? null;
                if ($bucket !== 'test' || ! \is_array($keys)) {
                    return false;
                }

                $deletedKeys = $keys;

                return true;
            })
            ->andReturn(null);

        $this->ossAdapter->deleteDirectory('dir');

        $this->assertSame(
            ['dir/page1.txt', 'dir/page2.txt', 'dir/page3.txt'],
            $deletedKeys
        );
    }

    private function file(string $key): ObjectInfo
    {
        return new ObjectInfo(
            $key,
            '2021-05-31T15:23:24.217Z',
            md5($key),
            '',
            '5',
            'STANDARD'
        );
    }

    /**
     * @param list<\OSS\Model\ObjectInfo> $objects
     * @param list<\OSS\Model\PrefixInfo> $prefixes
     */
    private function page(string $nextMarker, array $objects = [], array $prefixes = []): ObjectListInfo
    {
        return new ObjectListInfo(
            'test',
            '',
            '',
            $nextMarker,
            '1000',
            '',
            $nextMarker === '' ? 'false' : 'true',
            $objects,
            $prefixes
        );
    }

    private function expectListPage(string $marker, string $prefix, bool $recursive, ObjectListInfo $page): void
    {
        $this->legacyMock->shouldReceive('listObjects')
            ->once()
            ->withArgs([
                'test',
                [
                    'prefix' => $prefix,
                    'max-keys' => 1000,
                    'delimiter' => $recursive ? '' : '/',
                    'marker' => $marker,
                ],
            ])
            ->andReturn($page);
    }

    /**
     * @param iterable<\League\Flysystem\StorageAttributes> $items
     *
     * @return array{files: list<string>, directories: list<string>}
     */
    private function paths(iterable $items): array
    {
        $paths = [
            'files' => [],
            'directories' => [],
        ];
        foreach ($items as $item) {
            if ($item instanceof FileAttributes) {
                $paths['files'][] = $item->path();
            } elseif ($item instanceof DirectoryAttributes) {
                $paths['directories'][] = $item->path();
            }
        }

        return $paths;
    }
}
