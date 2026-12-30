<?php

namespace App\Http\Controllers\Client;

use Billmora;
use App\Contracts\GatewayInterface;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Plugin;
use App\Services\PluginManager;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class InvoicesController extends Controller
{
    /**
     * Display a paginated list of user's invoices with search and filters.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\View\View
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $search = $request->input('search');

        $filters = [
            'status' => $request->input('filter_status'),
            'source' => $request->input('filter_source'),
            'date_from' => $request->input('filter_date_from'),
            'date_to' => $request->input('filter_date_to'),
            'due_date_from' => $request->input('filter_due_date_from'),
            'due_date_to' => $request->input('filter_due_date_to'),
        ];

        $query = Invoice::where('user_id', $user->id)
            ->with(['order.items', 'items.service', 'items.registrant']);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhere('status', 'like', "%{$search}%")
                  ->orWhereHas('items', function ($itemQuery) use ($search) {
                      $itemQuery->where('description', 'like', "%{$search}%")
                                ->orWhereHas('service', function ($serviceQuery) use ($search) {
                                    $serviceQuery->where('service_number', 'like', "%{$search}%")
                                                 ->orWhere('name', 'like', "%{$search}%");
                                })
                                ->orWhereHas('registrant', function ($registrantQuery) use ($search) {
                                    $registrantQuery->where('domain', 'like', "%{$search}%")
                                                    ->orWhere('registrant_number', 'like', "%{$search}%");
                                });
                  });
            });
        }

        $query->when($filters['status'], fn ($q, $status) => $q->where('status', $status))
              ->when($filters['source'], fn ($q, $source) => $q->where('source', $source))
              ->when($filters['date_from'], fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
              ->when($filters['date_to'], fn ($q, $date) => $q->whereDate('created_at', '<=', $date))
              ->when($filters['due_date_from'], fn ($q, $date) => $q->whereDate('due_date', '>=', $date))
              ->when($filters['due_date_to'], fn ($q, $date) => $q->whereDate('due_date', '<=', $date));

        $invoices = $query->orderBy('id', 'desc')
            ->paginate(Billmora::getGeneral('misc_client_pagination'))
            ->withQueryString();

        return view('client::invoices.index', compact('invoices', 'search', 'filters'));
    }

    /**
     * Display the specified invoice with related data.
     *
     * @param \App\Models\Invoice $invoice
     * @return \Illuminate\View\View
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException
     */
    public function show(Invoice $invoice, PluginManager $pluginManager)
    {
        $user = Auth::user();

        $invoice->loadMissing(['order.items', 'order.user', 'items.service', 'items.registrant', 'transactions']);

        if ($user->id !== $invoice->user_id) {
            abort(403);
        }

        $creditBalance = $user->getCreditWallet($invoice->currency)->balance;

        $activeGateways = Plugin::where('type', 'gateway')->where('is_active', true)->get();
        $gateways = collect();

        foreach ($activeGateways as $gatewayRecord) {
            $instance = $pluginManager->bootInstance($gatewayRecord);
            
            if ($instance instanceof GatewayInterface) {
                if ($instance->isApplicable((float) $invoice->amount_due, $invoice->currency)) {
                    $gateways->push($gatewayRecord);
                }
            }
        }

        return view('client::invoices.show', compact('invoice', 'gateways', 'creditBalance'));
    }

    /**
     * Download the invoice as a PDF file.
     *
     * @param \App\Models\Invoice $invoice
     * @return \Illuminate\Http\Response
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException
     */
    public function download(Invoice $invoice)
    {
        $user = Auth::user();

        if (!Billmora::getGeneral('invoice_pdf')) {
            abort(404);
        }

        if ($user->id !== $invoice->user_id) {
            abort(403);
        }

        $paperSize = Billmora::getGeneral('invoice_pdf_size');

        $pdf = Pdf::loadView('invoice::index', [
            'invoice' => $invoice->load([
                'user',
                'order',
                'items',
                'items.service',
            ]),
        ])
        ->setPaper($paperSize, 'portrait')
        ->setOption('enable-local-file-access', true)
        ->setOption('isHtml5ParserEnabled', true)
        ->setOption('isRemoteEnabled', true);

        $filename = "Invoice-{$invoice->invoice_number}.pdf";
        
        return $pdf->download($filename);
    }
}
