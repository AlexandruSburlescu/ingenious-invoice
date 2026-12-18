<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Application;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Use cases talk to the outside world only through their own ports:
 * no framework, no other module, no outer layer. PSR interfaces are allowed.
 */
final class ApplicationPurityTest extends TestCase
{
    private const array FORBIDDEN = [
        'Illuminate\\',
        'Laravel\\',
        'Modules\\Notifications\\',
        'Modules\\Invoices\\Infrastructure\\',
        'Modules\\Invoices\\Presentation\\',
    ];

    public function testApplicationDependsOnlyOnDomainPortsAndPsr(): void
    {
        $dir = realpath(__DIR__.'/../../../../src/Modules/Invoices/Application');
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

        self::assertGreaterThan(10, $checked, 'Application files were not found.');
    }
}
