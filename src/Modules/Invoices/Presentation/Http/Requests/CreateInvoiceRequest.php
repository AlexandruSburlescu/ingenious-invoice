<?php

declare(strict_types=1);

namespace Modules\Invoices\Presentation\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Invoices\Application\Commands\CreateInvoiceCommand;
use Modules\Invoices\Application\Commands\ProductLineInput;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\ValueObjects\CustomerEmail;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;

/**
 * Shape validation at the edge, giving clients field-level 422 errors.
 * The same rules are enforced again by the domain value objects.
 *
 * Only whitelisted keys reach the command, so a client-supplied "id" or "status" is ignored.
 */
final class CreateInvoiceRequest extends FormRequest
{
    public const int MAX_PRODUCT_LINES = 100;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_name' => ['required', 'string', 'max:'.CustomerName::MAX_LENGTH],
            'customer_email' => ['required', 'string', 'max:'.CustomerEmail::MAX_LENGTH, $this->validCustomerEmail()],
            'product_lines' => ['sometimes', 'array', 'list', 'max:'.self::MAX_PRODUCT_LINES],
            'product_lines.*' => ['required', 'array'],
            'product_lines.*.name' => ['required', 'string', 'max:'.ProductLine::MAX_NAME_LENGTH],
            'product_lines.*.quantity' => ['required', 'integer', $this->strictInteger(), 'min:1', 'max:'.Quantity::MAX],
            'product_lines.*.unit_price' => ['required', 'integer', $this->strictInteger(), 'min:1', 'max:'.UnitPrice::MAX],
        ];
    }

    public function toCommand(): CreateInvoiceCommand
    {
        /** @var array{customer_name: string, customer_email: string, product_lines?: list<array{name: string, quantity: int, unit_price: int}>} $data */
        $data = $this->validated();

        return new CreateInvoiceCommand(
            customerName: $data['customer_name'],
            customerEmail: $data['customer_email'],
            productLines: array_map(
                static fn (array $line): ProductLineInput => new ProductLineInput(
                    name: $line['name'],
                    quantity: $line['quantity'],
                    unitPrice: $line['unit_price'],
                ),
                $data['product_lines'] ?? [],
            ),
        );
    }

    /**
     * Uses the domain's own definition of a valid address (international
     * addresses included), so the HTTP edge and the domain can never disagree.
     */
    private function validCustomerEmail(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return; // reported by the "string" rule
            }

            try {
                new CustomerEmail($value);
            } catch (InvalidInvoiceData) {
                $fail('The :attribute field must be a valid email address.');
            }
        };
    }

    /**
     * Laravel's "integer" rule (kept so min/max compare values, not string length)
     * also accepts "5", 5.0 and true. Money and quantities must be real JSON integers.
     */
    private function strictInteger(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value)) {
                $fail('The :attribute field must be an integer.');
            }
        };
    }
}
