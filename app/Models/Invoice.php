<?php

namespace App\Models;

use App\Contracts\BrowseInterface;
use App\Observers\InvoiceObserver;
use App\Support\DocumentNumberGenerator;
use App\Traits\BrowseTrait;
use Billmora;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

#[ObservedBy([InvoiceObserver::class])]
class Invoice extends Model implements BrowseInterface
{
    use BrowseTrait;

    public bool $sendEmailNotification = true;
    
    /**
     * The attributes that aren't mass assignable.
     *
     * @var list<string>
     */
    protected $guarded = [
        'id',
        'updated_at'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'due_date' => 'datetime',
        'paid_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'discount' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    /**
     * Boot method to auto-generate invoice_number.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($invoice) {
            if (empty($invoice->invoice_number)) {
                $invoice->invoice_number = static::generateInvoiceNumber();
            }
        });
    }

    /**
     * Generate invoice number based on settings.
     *
     * @return string
     */
    public static function generateInvoiceNumber(): string
    {
        return DocumentNumberGenerator::generate(
            modelClass: static::class,
            type: 'invoice',
            column: 'invoice_number',
            format: (string) Billmora::getGeneral('invoice_number_format', 'INV-{number}'),
            padding: (int) Billmora::getGeneral('invoice_number_padding', 4),
            increment: (int) Billmora::getGeneral('invoice_number_increment', 1),
        );
    }

    /**
     * Get the user that owns this invoice.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the order associated with this invoice.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Get the order associated with this invoice.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function plugin()
    {
        return $this->belongsTo(Plugin::class, 'plugin_id');
    }

    /**
     * Get the services associated with the invoice through invoice items.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function services()
    {
        return $this->belongsToMany(
            Service::class, 
            'invoice_items', 
            'invoice_id', 
            'service_id'
        )->withPivot([
            'description',
            'quantity',
            'unit_price',
            'amount',
        ]);
    }

    /**
     * Get the registrants associated with the invoice through invoice items.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function registrants()
    {
        return $this->belongsToMany(
            Registrant::class, 
            'invoice_items', 
            'invoice_id', 
            'registrant_id'
        )->withPivot([
            'description',
            'quantity',
            'unit_price',
            'amount',
        ]);
    }

    /**
     * Get the first service associated with the invoice as an attribute accessor.
     *
     * @return \App\Models\Service|null
     */
    public function getServiceAttribute()
    {
        return $this->services->first();
    }

    /**
     * Get the items for this invoice.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }

    /**
     * Get the transactions for the invoice.
     * 
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Scope a query to only include unpaid invoices.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeUnpaid(Builder $query)
    {
        return $query->where('status', 'unpaid');
    }

    /**
     * Scope a query to only include paid invoices.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopePaid(Builder $query)
    {
        return $query->where('status', 'paid');
    }

    /**
     * Get the remaining amount due for this invoice dynamically based on recorded transactions.
     *
     * @return float
     */
    public function getAmountDueAttribute(): float
    {
        $totalPaid = $this->transactions()->sum('amount');
        
        return max(0, $this->total - $totalPaid);
    }

    /**
     * Return a collection of invoice records formatted as browse items for quick search indexing.
     *
     * @return \Illuminate\Support\Collection
     */ 
    public static function searchBrowseItems(string $query): Collection
    {
        return static::select('id', 'invoice_number')
            ->where('invoice_number', 'like', "%{$query}%")
            ->limit(15)
            ->get()
            ->map(fn($item) => [
                'title'    => "{$item->invoice_number}",
                'category' => 'invoice',
                'url'      => route('admin.invoices.edit', ['invoice' => $item->id]),
            ]);
    }
}
