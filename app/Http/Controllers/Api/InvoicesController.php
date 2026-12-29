<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Gateway\RefundableGateway;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\TransactionResource;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Services\PluginManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InvoicesController extends Controller
{
    /**
     * Display a paginated listing of invoices.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $invoices = Invoice::with('user')
            ->when($request->status, fn($q, $status) => $q->where('status', $status))
            ->when($request->user_id, fn($q, $userId) => $q->where('user_id', $userId))
            ->when($request->search, fn($q, $search) => $q->where('invoice_number', 'like', "%{$search}%"))
            ->latest()
            ->paginate($perPage);

        return InvoiceResource::collection($invoices);
    }

    /**
     * Display the specified invoice.
     *
     * @param  \App\Models\Invoice  $invoice
     * @return \App\Http\Resources\InvoiceResource
     */
    public function show(Invoice $invoice)
    {
        $invoice->load(['user', 'items']);

        return new InvoiceResource($invoice);
    }

    /**
     * Store a newly created invoice.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \App\Http\Resources\InvoiceResource
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'due_date' => ['required', 'date'],
            'status' => ['nullable', 'string', 'in:unpaid,paid,cancelled,refunded'],
            'currency' => ['nullable', 'string', Rule::exists('currencies', 'code')],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.description' => ['required', 'string', 'max:1000'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric'],
            'send_email' => ['nullable', 'boolean'],
        ]);

        $subtotal = 0;
        $discount = 0;

        foreach ($validated['items'] as $item) {
            $lineTotal = $item['quantity'] * $item['unit_price'];
            if ($item['unit_price'] < 0) {
                $discount += abs($lineTotal);
            } else {
                $subtotal += $lineTotal;
            }
        }

        $total = $subtotal - $discount;

        $invoice = null;

        \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $subtotal, $discount, $total, $request, &$invoice) {
            $invoice = new Invoice([
                'user_id' => $validated['user_id'],
                'source' => 'manual',
                'status' => $validated['status'] ?? 'unpaid',
                'invoice_number' => Invoice::generateInvoiceNumber(),
                'currency' => $validated['currency'] ?? \Billmora::getGeneral('currency_default', 'USD'),
                'subtotal' => $subtotal,
                'discount' => $discount,
                'total' => $total,
                'due_date' => $validated['due_date'],
                'paid_at' => ($validated['status'] ?? 'unpaid') === 'paid' ? now() : null,
                'notes' => $validated['notes'] ?? null,
            ]);

            if ($request->has('send_email')) {
                $invoice->sendEmailNotification = $request->boolean('send_email');
            }
            $invoice->save();

            foreach ($validated['items'] as $item) {
                $invoice->items()->create([
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'amount' => $item['quantity'] * $item['unit_price'],
                ]);
            }
        });

        return (new InvoiceResource($invoice->load(['user', 'items'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update the specified invoice.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Invoice  $invoice
     * @return \App\Http\Resources\InvoiceResource
     */
    public function update(Request $request, Invoice $invoice)
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string', 'in:unpaid,paid,cancelled,refunded'],
            'due_date' => ['sometimes', 'date'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        if (($validated['status'] ?? null) === 'paid' && !$invoice->paid_at) {
            $validated['paid_at'] = now();
        }

        $invoice->update($validated);

        return new InvoiceResource($invoice->fresh()->load(['user', 'items']));
    }

    /**
     * Issue a gateway or manual refund for the specified invoice.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Invoice  $invoice
     * @param  \App\Services\PluginManager  $pluginManager
     * @return \Illuminate\Http\JsonResponse
     */
    public function refund(Request $request, Invoice $invoice, PluginManager $pluginManager)
    {
        $totalRefunded = abs((float) $invoice->transactions()->where('amount', '<', 0)->sum('amount'));
        $maxRefundable = max(0, (float) $invoice->total - $totalRefunded);

        if ($maxRefundable <= 0) {
            return response()->json(['message' => 'Invoice has already been fully refunded.'], 422);
        }

        $validated = $request->validate([
            'refund_type' => ['required', Rule::in(['gateway', 'manual'])],
            'refund_amount' => ['required', 'numeric', 'min:0.01', 'max:' . $maxRefundable],
            'refund_reference' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validated['refund_type'] === 'gateway') {
            if (!$invoice->plugin) {
                return response()->json(['message' => 'No payment gateway is associated with this invoice.'], 422);
            }

            $gateway = $pluginManager->bootInstance($invoice->plugin);
            if (!$gateway instanceof RefundableGateway) {
                return response()->json(['message' => 'Associated gateway does not support refunds.'], 422);
            }

            if (!$gateway->refund($invoice->invoice_number, $validated['refund_amount'], $invoice->currency)) {
                return response()->json(['message' => 'Refund was rejected by the payment gateway.'], 422);
            }
        }

        $result = DB::transaction(function () use ($invoice, $validated) {
            $lockedInvoice = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
            $currentRefunded = abs((float) $lockedInvoice->transactions()->where('amount', '<', 0)->sum('amount'));
            $remaining = max(0, (float) $lockedInvoice->total - $currentRefunded);

            if ((float) $validated['refund_amount'] > round($remaining, 2)) {
                return null;
            }

            $transaction = Transaction::create([
                'user_id' => $lockedInvoice->user_id,
                'invoice_id' => $lockedInvoice->id,
                'plugin_id' => $validated['refund_type'] === 'gateway' ? $lockedInvoice->plugin_id : null,
                'reference' => $validated['refund_reference'] ?? null,
                'description' => __('admin/invoices.refund.transaction_description', [
                    'type' => ucfirst($validated['refund_type']),
                ]),
                'currency' => $lockedInvoice->currency,
                'amount' => -$validated['refund_amount'],
                'fee' => 0,
            ]);

            if (round($currentRefunded + $validated['refund_amount'], 2) >= round((float) $lockedInvoice->total, 2)) {
                $lockedInvoice->update(['status' => 'refunded']);
            }

            return $transaction;
        });

        if ($result === null) {
            return response()->json(['message' => 'Refund amount exceeds the remaining refundable balance.'], 422);
        }

        return (new TransactionResource($result))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Remove the specified invoice.
     *
     * @param  \App\Models\Invoice  $invoice
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy(Invoice $invoice)
    {
        $invoice->delete();

        return response()->json(['message' => 'Invoice deleted successfully.'], 200);
    }
}
