<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The domain is plain PHP: no framework, no other module, no outer layer.
 * Checks the whole file text, so fully-qualified names cannot sneak past.
 */
final class DomainPurityTest extends TestCase
{
    private const array FORBIDDEN = [
        'Illuminate\\',
        'Laravel\\',
        'Modules\\Notifications\\',
        'Modules\\Invoices\\Application\\',
        'Modules\\Invoices\\Infrastructure\\',
        'Modules\\Invoices\\Presentation\\',
    ];

    public function testDomainDependsOnNothingOutsideItself(): void
    {
        $dir = realpath(__DIR__.'/../../../../src/Modules/Invoices/Domain');
        self::assertNotFalse($dir);

        $checked = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());
            $checked++;

            foreach (self::FORBIDDEN as $namespace) {
                self::assertStringNotContainsString($namespace, $code, "{$file->getFilename()} references {$namespace}");
            }
        }

        self::assertGreaterThan(10, $checked, 'Domain files were not found.');
    }
}
