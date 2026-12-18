<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Domain;

use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Domain\ValueObjects\ProductLineId;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class ValueObjectsTest extends TestCase
{
    public function testInvoiceIdGeneratesUniqueValidUuids(): void
    {
        $a = InvoiceId::generate();
        $b = InvoiceId::generate();

        self::assertTrue(Uuid::isValid($a->value));
        self::assertFalse($a->equals($b));
    }

    public function testInvoiceIdIsNormalisedToLowercase(): void
    {
        $id = InvoiceId::fromString('9B2F6E1A-0C4D-4E5F-8A9B-0C1D2E3F4A5B');

        self::assertSame('9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b', $id->value);
        self::assertTrue($id->equals(InvoiceId::fromString('9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b')));
        self::assertSame($id->value, (string) $id);
        self::assertSame($id->value, $id->toUuid()->toString());
        self::assertTrue($id->equals(InvoiceId::fromUuid($id->toUuid())));
    }

    #[DataProvider('invalidIds')]
    public function testInvoiceIdRejectsInvalidValues(string $value): void
    {
        $this->expectException(InvalidInvoiceData::class);

        InvoiceId::fromString($value);
    }

    #[DataProvider('invalidIds')]
    public function testProductLineIdRejectsInvalidValues(string $value): void
    {
        $this->expectException(InvalidInvoiceData::class);

        ProductLineId::fromString($value);
    }

    public function testProductLineIdGeneratesUniqueValidUuids(): void
    {
        $a = ProductLineId::generate();
        $b = ProductLineId::generate();

        self::assertTrue(Uuid::isValid($a->value));
        self::assertNotSame($a->value, $b->value);
    }

    public function testProductLineIdIsNormalisedToLowercase(): void
    {
        self::assertSame(
            '9b2f6e1a-0c4d-4e5f-8a9b-0c1d2e3f4a5b',
            (string) ProductLineId::fromString('9B2F6E1A-0C4D-4E5F-8A9B-0C1D2E3F4A5B'),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function invalidIds(): iterable
    {
        yield 'empty' => [''];
        yield 'garbage' => ['not-a-uuid'];
        yield 'too short' => ['9b2f6e1a-0c4d-4e5f-8a9b'];
        yield 'injection attempt' => ["1' OR '1'='1"];
        yield 'nil uuid' => ['00000000-0000-0000-0000-000000000000'];
    }

    public function testCustomerNameIsTrimmed(): void
    {
        self::assertSame('Jane Doe', (new CustomerName('  Jane Doe  '))->value);
    }

    #[DataProvider('invalidCustomerNames')]
    public function testCustomerNameRejectsInvalidValues(string $value): void
    {
        $this->expectException(InvalidInvoiceData::class);

        new CustomerName($value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidCustomerNames(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => ["  \t\n "];
        yield 'too long' => [str_repeat('a', CustomerName::MAX_LENGTH + 1)];
        yield 'too long in multibyte characters' => [str_repeat('ș', CustomerName::MAX_LENGTH + 1)];
    }

    public function testCustomerNameAcceptsExactlyMaxLength(): void
    {
        $name = str_repeat('a', CustomerName::MAX_LENGTH);

        self::assertSame($name, (new CustomerName($name))->value);
    }

    public function testCustomerNameAcceptsMaxLengthCountedInCharactersNotBytes(): void
    {
        $name = str_repeat('ș', CustomerName::MAX_LENGTH);

        self::assertSame($name, (new CustomerName($name))->value);
    }

    public function testCustomerEmailAcceptsValidAddressAndTrimsIt(): void
    {
        self::assertSame('jane@example.com', (new CustomerEmail(' jane@example.com '))->value);
    }

    #[DataProvider('validEmails')]
    public function testCustomerEmailAcceptsRealWorldAddressesAsTyped(string $email): void
    {
        self::assertSame($email, (new CustomerEmail($email))->value);
    }

    /** @return iterable<string, array{string}> */
    public static function validEmails(): iterable
    {
        yield 'plain' => ['jane@example.com'];
        yield 'plus addressing' => ['jane+invoices@example.com'];
        yield 'dots and hyphens' => ['jane.doe@mail.my-company.co.uk'];
        yield 'uppercase kept as typed' => ['Jane.Doe@Example.COM'];
        yield 'unicode local part' => ['jöhn@example.com'];
        yield 'unicode domain' => ['jane@exämple.ro'];
        yield 'romanian diacritics' => ['ștefan@țară.ro'];
        yield 'punycode domain' => ['jane@xn--exmple-cua.ro'];
    }

    public function testCustomerEmailAcceptsTheRfcMaximumOf254Characters(): void
    {
        $email = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 57).'.com';
        self::assertSame(254, strlen($email));

        self::assertSame($email, (new CustomerEmail($email))->value);
    }

    public function testCustomerEmailRejects255Characters(): void
    {
        $email = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 58).'.com';
        self::assertSame(255, strlen($email));

        $this->expectException(InvalidInvoiceData::class);

        new CustomerEmail($email);
    }

    /**
     * The local part has 10 two-byte "ș": the address is 10 bytes longer than it is
     * characters long, and otherwise perfectly valid.
     */
    private static function unicodeEmailOfBytes(int $bytes): string
    {
        $domainLength = $bytes - 75; // local part: 64 characters, 74 bytes; plus "@"
        $domain = str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', $domainLength - 132).'.com';

        return str_repeat('ș', 10).str_repeat('a', 54).'@'.$domain;
    }

    public function testCustomerEmailAcceptsAUnicodeAddressOf254Octets(): void
    {
        $email = self::unicodeEmailOfBytes(254);
        self::assertSame(254, strlen($email));

        self::assertSame($email, (new CustomerEmail($email))->value);
    }

    public function testCustomerEmailLengthIsCountedInOctetsLikeTheRfc(): void
    {
        $email = self::unicodeEmailOfBytes(255);
        self::assertSame(255, strlen($email));
        self::assertSame(245, mb_strlen($email), 'Only 245 characters: a character count would let it through.');

        $this->expectException(InvalidInvoiceData::class);

        new CustomerEmail($email);
    }

    #[DataProvider('invalidEmails')]
    public function testCustomerEmailRejectsInvalidValues(string $value): void
    {
        $this->expectException(InvalidInvoiceData::class);

        new CustomerEmail($value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidEmails(): iterable
    {
        yield 'empty' => [''];
        yield 'no at' => ['jane.example.com'];
        yield 'no domain' => ['jane@'];
        yield 'spaces inside' => ['ja ne@example.com'];
        yield 'too long' => [str_repeat('a', 250).'@example.com'];
        yield 'two ats' => ['jane@doe@example.com'];
        yield 'leading at' => ['@example.com'];
        yield 'trailing dot in domain' => ['jane@example.'];
        yield 'invalid unicode domain' => ['jane@exa mple.ro'];
        yield 'unicode label too long for DNS' => ['jane@'.str_repeat('ä', 64).'.ro'];
    }

    #[DataProvider('validAmounts')]
    public function testQuantityAndUnitPriceAcceptPositiveIntegersUpToTheColumnLimit(int $value): void
    {
        self::assertSame($value, (new Quantity($value))->value);
        self::assertSame($value, (new UnitPrice($value))->value);
    }

    /** @return iterable<string, array{int}> */
    public static function validAmounts(): iterable
    {
        yield 'one' => [1];
        yield 'typical' => [1999];
        yield 'max' => [2_147_483_647];
    }

    #[DataProvider('invalidAmounts')]
    public function testQuantityRejectsOutOfRangeValues(int $value): void
    {
        $this->expectException(InvalidInvoiceData::class);

        new Quantity($value);
    }

    #[DataProvider('invalidAmounts')]
    public function testUnitPriceRejectsOutOfRangeValues(int $value): void
    {
        $this->expectException(InvalidInvoiceData::class);

        new UnitPrice($value);
    }

    /** @return iterable<string, array{int}> */
    public static function invalidAmounts(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'min int' => [PHP_INT_MIN];
        yield 'above column max' => [2_147_483_648];
    }
}
