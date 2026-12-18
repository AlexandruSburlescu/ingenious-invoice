<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Controllers talk to use cases, never to Eloquent, adapters or other modules.
 */
final class PresentationBoundaryTest extends TestCase
{
    private const array FORBIDDEN = [
        'Modules\\Invoices\\Infrastructure\\',
        'Modules\\Notifications\\',
        'Illuminate\\Support\\Facades\\DB',
        'Illuminate\\Database\\',
    ];

    public function testPresentationOnlyUsesApplicationAndDomain(): void
    {
        $dir = realpath(__DIR__.'/../../../../src/Modules/Invoices/Presentation');
        self::assertNotFalse($dir);
        $checked = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $checked++;
            $code = (string) file_get_contents($file->getPathname());

            foreach (self::FORBIDDEN as $namespace) {
                self::assertStringNotContainsString($namespace, $code, "{$file->getFilename()} references {$namespace}");
            }
        }

        self::assertGreaterThanOrEqual(4, $checked);
    }
}
