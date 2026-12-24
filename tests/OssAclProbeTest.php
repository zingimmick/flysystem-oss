<?php

declare(strict_types=1);

namespace Zing\Flysystem\Oss\Tests;

/**
 * @internal
 */
final class OssAclProbeTest extends TestCase
{
    public function testProbeDefaultObjectAcl(): void
    {
        if ((string) getenv('MOCK') !== 'false') {
            $this->markTestSkipped('Mock tests enabled');
        }

        ob_start();

        try {
            require __DIR__ . '/../tools/oss_default_acl_probe.php';
            $output = (string) ob_get_clean();
        } catch (\Throwable $throwable) {
            ob_end_clean();

            throw $throwable;
        }

        $this->fail(trim($output));
    }
}
