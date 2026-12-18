<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Invoices may talk to Notifications only through its public Api namespace,
 * and only from the adapter, the listener and the provider. Everything else
 * in Notifications is that module's private business.
 */
final class ModuleBoundariesTest extends TestCase
{
    private const array ALLOWED_USERS = [
        'Infrastructure/Listeners/MarkInvoiceDeliveredOnWebhook.php',
        'Infrastructure/Notifications/NotificationFacadeInvoiceNotifier.php',
        'Infrastructure/Providers/InvoiceServiceProvider.php',
    ];

    public function testOnlyTheNotificationsPublicApiIsReferenced(): void
    {
        foreach ($this->notificationsReferences() as $file => $references) {
            foreach ($references as $reference) {
                self::assertStringStartsWith('Modules\\Notifications\\Api\\', $reference, "{$file} references {$reference}");
            }
        }
    }

    public function testOnlyTheAdapterListenerAndProviderKnowTheNotificationsModule(): void
    {
        self::assertEqualsCanonicalizing(self::ALLOWED_USERS, array_keys($this->notificationsReferences()));
    }

    public function testTheNotificationsModuleKnowsNothingAboutInvoices(): void
    {
        $root = realpath(__DIR__.'/../../../../src/Modules/Notifications');
        self::assertNotFalse($root);
        $checked = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $checked++;
            self::assertStringNotContainsString('Modules\\Invoices', (string) file_get_contents($file->getPathname()), "{$file->getFilename()} depends on Invoices");
        }

        self::assertGreaterThan(5, $checked);
    }

    /**
     * @return array<string, list<string>> file (relative to the module) => Notifications class names it mentions
     */
    private function notificationsReferences(): array
    {
        $root = realpath(__DIR__.'/../../../../src/Modules/Invoices');
        self::assertNotFalse($root);

        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all('/Modules\\\\Notifications\\\\[A-Za-z0-9_\\\\]+/', (string) file_get_contents($file->getPathname()), $matches);

            if ($matches[0] !== []) {
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
                $found[$relative] = array_values(array_unique($matches[0]));
            }
        }

        return $found;
    }
}
