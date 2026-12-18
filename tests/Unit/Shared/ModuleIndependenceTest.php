<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Shared building blocks must not know the modules that use them.
 */
final class ModuleIndependenceTest extends TestCase
{
    public function testSharedReferencesNoOtherModule(): void
    {
        $root = realpath(__DIR__.'/../../../src/Modules/Shared');
        self::assertNotFalse($root);
        $checked = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $checked++;
            $code = (string) file_get_contents($file->getPathname());
            self::assertStringNotContainsString('Modules\\Invoices', $code, $file->getFilename());
            self::assertStringNotContainsString('Modules\\Notifications', $code, $file->getFilename());
        }

        self::assertGreaterThan(5, $checked);
    }
}
