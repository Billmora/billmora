<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\TransactionResource;
use App\Models\Invoice;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TransactionsController extends Controller
{
    /**
     * Display a paginated listing of transactions.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $transactions = Transaction::with(['user', 'invoice'])
            ->when($request->user_id, fn ($q, $userId) => $q->where('user_id', $userId))
            ->when($request->invoice_id, fn ($q, $invoiceId) => $q->where('invoice_id', $invoiceId))
            ->when($request->currency, fn ($q, $currency) => $q->where('currency', $currency))
            ->when($request->search, fn ($q, $search) => $q->where(function ($sub) use ($search) {
                $sub->where('reference', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            }))
            ->latest()
            ->paginate($perPage);

        return TransactionResource::collection($transactions);
    }

    /**
     * Display the specified transaction.
     *
     * @param  \App\Models\Transaction  $transaction
     * @return \App\Http\Resources\TransactionResource
     */
    public function show(Transaction $transaction)
    {
        $transaction->load(['user', 'invoice']);

        return new TransactionResource($transaction);
    }

    /**
     * Store a newly created manual transaction.
     * Negative amounts are disallowed here and must be issued via the invoice refund endpoint.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'user_id' => ['required', Rule::exists('users', 'id')],
            'invoice_id' => [
                'required',
                Rule::exists('invoices', 'id')->where(fn ($query) => $query->where('user_id', $request->input('user_id'))),
            ],
            'plugin_id' => ['nullable', Rule::exists('plugins', 'id')->where(fn ($query) => $query->where('type', 'gateway'))],
            'reference' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'fee' => ['required', 'numeric', 'min:0'],
            'description' => ['required', 'string', 'max:1000'],
        ]);

        $invoice = Invoice::findOrFail($validated['invoice_id']);

        $transaction = Transaction::create([
            'user_id' => $validated['user_id'],
            'invoice_id' => $invoice->id,
            'plugin_id' => $validated['plugin_id'] ?? null,
            'reference' => $validated['reference'] ?? null,
            'currency' => $invoice->currency,
            'amount' => $validated['amount'],
            'fee' => $validated['fee'],
            'description' => $validated['description'],
        ]);

        return (new TransactionResource($transaction->load(['user', 'invoice'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Remove the specified transaction.
     *
     * @param  \App\Models\Transaction  $transaction
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy(Transaction $transaction)
    {
        $transaction->delete();

        return response()->json(['message' => 'Transaction deleted successfully.'], 200);
    }
}
