<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Persistence\Eloquent;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Persistence detail only: never leaves the Infrastructure layer.
 * The business object is Domain\Entities\Invoice.
 *
 * @property string $id
 * @property string $customer_name
 * @property string $customer_email
 * @property string $status
 * @property int $send_attempts
 * @property CarbonImmutable|null $last_send_attempt_at
 */
final class InvoiceModel extends Model
{
    protected $table = 'invoices';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'send_attempts' => 'integer',
            'last_send_attempt_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<ProductLineModel, $this>
     */
    public function productLines(): HasMany
    {
        return $this->hasMany(ProductLineModel::class, 'invoice_id')
            ->orderBy('position')
            ->orderBy('id');
    }
}
