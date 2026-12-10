<?php

namespace App\Http\Controllers;

use App\Exports\BankAccountBreakdownExport;
use App\Exports\CustomerOrderBillExport;
use App\Exports\DispatchHistoryExport;
use App\Exports\InvoiceBasedReportExport;
use App\Exports\ReceivablesByBankExport;
use App\Models\BankAccount;
use App\Models\Catalogue;
use App\Models\Customer;
use App\Models\Order;
use App\Models\CustomerLedger;
use App\Models\OutsourcedBatch;
use App\Models\PressReturnItem;
use App\Models\ProductionAssignmentNpDesign;
use App\Models\TarpaiSend;
use App\Models\Wage;
use App\Models\Design;
use App\Models\DispatchBatch;
use App\Models\OrderReduction;
use App\Models\Payment;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

class ReportController extends Controller
{
    public function index()
    {
        return view('reports.index');
    }

    public function catalogueSummary(Request $request)
    {
        $catalogues = Catalogue::withCount('designs')
            ->withCount(['orders as orders_count'])
            ->with(['orders' => fn($q) => $q->withSum(['items as total_pieces'], \DB::raw('qty_xs+qty_s+qty_m+qty_l+qty_xl'))])
            ->orderBy('created_at', 'desc')
            ->get();

        return view('reports.catalogue-summary', compact('catalogues'));
    }

    public function customerMasterList(Request $request)
    {
        $customers = Customer::withCount('orders')
            ->orderBy('name')
            ->get();

        return view('reports.customer-master-list', compact('customers'));
    }

    public function customerOrders(Request $request)
    {
        $customers = Customer::with(['orders.catalogue'])->orderBy('name')->get();
        return view('reports.customer-orders', compact('customers'));
    }

    public function customerLedger(Request $request)
    {
        $customers = Customer::orderBy('name')->get();
        $selectedCustomer = null;
        $entries = collect();
        $balance = 0;
        $paymentMap = [];

        if ($request->customer_id) {
            $selectedCustomer = Customer::find($request->customer_id);
            $entries = CustomerLedger::where('customer_id', $request->customer_id)
                ->orderBy('created_at', 'desc')
                ->get();
            $balance = $entries->sum('amount');

            $paymentIds = $entries
                ->where('transaction_type', 'payment_received')
                ->pluck('reference_id')
                ->filter()
                ->unique();

            if ($paymentIds->isNotEmpty()) {
                $paymentMap = Payment::whereIn('id', $paymentIds)
                    ->with('order:id,order_number')
                    ->get()
                    ->mapWithKeys(fn($p) => [$p->id => $p->order ? $p->order->order_number . 'p' . $p->sequence_number : null])
                    ->toArray();
            }
        }

        return view('reports.customer-ledger', compact('customers', 'selectedCustomer', 'entries', 'balance', 'paymentMap'));
    }

    public function productionStatus()
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;

        $orders = Order::with(['customer', 'catalogue'])
            ->whereIn('status', ['confirmed', 'stitching'])
            ->where('catalogue_id', $catalogueId)
            ->get();

        return view('reports.production-status', compact('orders', 'selectedCatalogue'));
    }

    public function stitchingReconciliation()
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;

        $npDesignRows = ProductionAssignmentNpDesign::with(['assignment.catalogue', 'design', 'returnItems'])
            ->whereHas('assignment', fn($q) => $q->where('catalogue_id', $catalogueId))
            ->latest('id')
            ->get();

        $tarpaiSends = TarpaiSend::with(['catalogue', 'items.design', 'returns.items'])
            ->where('catalogue_id', $catalogueId)
            ->latest()
            ->get();

        return view('reports.stitching-reconciliation', compact('npDesignRows', 'tarpaiSends', 'selectedCatalogue'));
    }

    public function packedInventory()
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;

        $returnItems = PressReturnItem::with(['pressReturn.send.catalogue', 'design'])
            ->whereHas('pressReturn.send', fn($q) => $q->where('catalogue_id', $catalogueId))
            ->get();

        $grouped = $returnItems->groupBy(fn($item) => $item->pressReturn->send->catalogue_id);

        return view('reports.packed-inventory', compact('grouped', 'selectedCatalogue'));
    }

    public function payrollHistory()
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;

        $wages = Wage::with(['catalogue', 'stitchingUnit', 'confirmedBy'])
            ->where('catalogue_id', $catalogueId)
            ->latest()
            ->get();

        return view('reports.payroll-history', compact('wages', 'selectedCatalogue'));
    }

    public function outsourcedDesigns()
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;

        $batches = OutsourcedBatch::with(['catalogue', 'items.design', 'loggedBy'])
            ->where('catalogue_id', $catalogueId)
            ->latest()
            ->get();

        return view('reports.outsourced-designs', compact('batches', 'selectedCatalogue'));
    }

    public function dispatchHistory()
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $orders            = $this->loadDispatchHistoryData($catalogueId);

        return view('reports.dispatch-history', compact('orders', 'selectedCatalogue'));
    }

    public function dispatchHistoryPdf(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $orders            = $this->loadDispatchHistoryData($catalogueId);
        $logoDataUri       = pdf_logo_data_uri();

        return Pdf::loadView('reports.dispatch-history-pdf', compact('selectedCatalogue', 'orders', 'logoDataUri'))
            ->setPaper('a4', 'landscape')
            ->download('dispatch-history-' . str($selectedCatalogue->name)->slug() . '.pdf');
    }

    public function dispatchHistoryExcel(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $orders            = $this->loadDispatchHistoryData($catalogueId);

        return (new DispatchHistoryExport($orders, $selectedCatalogue))
            ->download('dispatch-history-' . str($selectedCatalogue->name)->slug() . '.xlsx');
    }

    private function loadDispatchHistoryData(int $catalogueId): \Illuminate\Support\Collection
    {
        return Order::with(['customer', 'items', 'dispatchBatches.items'])
            ->where('catalogue_id', $catalogueId)
            ->whereNotIn('status', ['cancelled', 'received'])
            ->get()
            ->map(function (Order $order) {
                $order->total_ordered    = $order->items->sum('total_qty');
                $order->total_dispatched = $order->dispatchBatches->flatMap->items->sum('quantity');
                $order->total_remaining  = max(0, $order->total_ordered - $order->total_dispatched);
                $order->first_dispatch   = $order->dispatchBatches->sortBy('dispatch_date')->first()?->dispatch_date;
                return $order;
            })
            ->sortBy(fn($o) => $o->first_dispatch?->timestamp ?? PHP_INT_MAX)
            ->values();
    }

    public function activityLog(Request $request)
    {
        $modelMap = [
            'orders'              => 'App\Models\Order',
            'payments'            => 'App\Models\Payment',
            'catalogues'          => 'App\Models\Catalogue',
            'designs'             => 'App\Models\Design',
            'customers'           => 'App\Models\Customer',
            'users'               => 'App\Models\User',
            'bank_accounts'       => 'App\Models\BankAccount',
            'stitching_units'     => 'App\Models\StitchingUnit',
            'fabric_batches'      => 'App\Models\FabricBatch',
            'outsourced_batches'  => 'App\Models\OutsourcedBatch',
            'press_sends'         => 'App\Models\PressSend',
            'press_returns'       => 'App\Models\PressReturn',
            'tarpai_sends'        => 'App\Models\TarpaiSend',
            'tarpai_returns'      => 'App\Models\TarpaiReturn',
            'dispatch_batches'    => 'App\Models\DispatchBatch',
            'assignments'         => 'App\Models\ProductionAssignment',
            'stitching_returns'   => 'App\Models\StitchingReturn',
            'naeem_pakki_returns' => 'App\Models\NaeemPakkiReturn',
            'order_reductions'    => 'App\Models\OrderReduction',
            'wages'               => 'App\Models\Wage',
            'tarpai_payments'     => 'App\Models\TarpaiPayment',
        ];

        $query = Activity::with('causer')->latest();

        if ($search = trim($request->input('search', ''))) {
            $query->where('description', 'like', "%{$search}%");
        }
        if ($event = $request->input('event')) {
            $query->where('event', $event);
        }
        if ($model = $request->input('model')) {
            $query->where('subject_type', $modelMap[$model] ?? $model);
        }
        if ($causerId = $request->input('causer_id')) {
            $query->where('causer_id', $causerId);
        }
        if ($startDate = $request->input('start_date')) {
            $query->whereDate('created_at', '>=', $startDate);
        }
        if ($endDate = $request->input('end_date')) {
            $query->whereDate('created_at', '<=', $endDate);
        }

        $logs = $query->paginate(50)->withQueryString();

        $logs->getCollection()->loadMorph('subject', [
            'App\Models\Order'               => ['catalogue', 'customer'],
            'App\Models\Payment'             => ['order.catalogue', 'bankAccount'],
            'App\Models\Catalogue'           => [],
            'App\Models\Design'              => ['catalogue'],
            'App\Models\Customer'            => [],
            'App\Models\User'                => [],
            'App\Models\BankAccount'         => [],
            'App\Models\StitchingUnit'       => [],
            'App\Models\OutsourcedBatch'     => ['catalogue'],
            'App\Models\FabricBatch'         => ['catalogue'],
            'App\Models\PressSend'           => ['catalogue'],
            'App\Models\PressReturn'         => ['send.catalogue'],
            'App\Models\TarpaiSend'          => ['catalogue'],
            'App\Models\TarpaiReturn'        => ['send.catalogue'],
            'App\Models\DispatchBatch'       => ['order.customer', 'order.catalogue'],
            'App\Models\ProductionAssignment'=> ['catalogue', 'design'],
            'App\Models\StitchingReturn'     => ['catalogue', 'design'],
            'App\Models\NaeemPakkiReturn'    => ['assignment.catalogue'],
            'App\Models\OrderReduction'      => ['order.customer'],
            'App\Models\Wage'                => ['catalogue', 'stitchingUnit'],
            'App\Models\TarpaiPayment'       => ['catalogue'],
        ]);

        $users = \App\Models\User::orderBy('name')->get(['id', 'name']);

        return view('reports.activity-log', compact('logs', 'users', 'modelMap'));
    }

    public function damageReductions(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;

        // Excludes 'transfer' rows (OrderPieceMoveController) — this report tracks
        // damage/short-supply/price-correction losses, not inter-customer moves,
        // which already have their own visibility on the order and ledger pages.
        $reductions = OrderReduction::with(['order.customer', 'items.design', 'reducedBy'])
            ->whereHas('order', fn($q) => $q->where('catalogue_id', $catalogueId))
            ->where('adjustment_type', '!=', 'transfer')
            ->latest()
            ->get();

        return view('reports.damage-reductions', compact('reductions', 'selectedCatalogue'));
    }

    // ── Customer Order Bill ───────────────────────────────────────────────────

    public function customerOrderBill(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $orders            = $this->loadOrderBillData($catalogueId);

        return view('reports.customer-order-bill', compact('selectedCatalogue', 'orders'));
    }

    public function customerOrderBillPdf(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $orders            = $this->loadOrderBillData($catalogueId);

        $logoDataUri = pdf_logo_data_uri();

        return Pdf::loadView('reports.customer-order-bill-pdf', compact('selectedCatalogue', 'orders', 'logoDataUri'))
            ->setPaper('a4', 'landscape')
            ->download('customer-order-bill-' . str($selectedCatalogue->name)->slug() . '.pdf');
    }

    public function customerOrderBillExcel(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $orders            = $this->loadOrderBillData($catalogueId);

        return (new CustomerOrderBillExport($orders, $selectedCatalogue))
            ->download('customer-order-bill-' . str($selectedCatalogue->name)->slug() . '.xlsx');
    }

    // ── Invoice Based Report ─────────────────────────────────────────────────
    // All catalogues (ignores the sidebar's active catalogue), one row per order,
    // filterable by order-number range and sortable asc/desc. Cancelled orders are
    // listed in sequence (shown as 0 qty / 0 bill) but excluded from the totals.

    public function invoiceBased(Request $request)
    {
        $filters = $this->invoiceBasedFilters($request);

        $rows = $this->invoiceBasedQuery($filters)
            ->paginate(100)
            ->withQueryString()
            ->through(fn ($row) => $this->mapInvoiceBasedRow($row));

        $totals = $this->invoiceBasedTotals($filters);

        return view('reports.invoice-based', compact('rows', 'totals', 'filters'));
    }

    public function invoiceBasedPdf(Request $request)
    {
        // dompdf holds the whole table in memory: ~50MB fixed + ~0.25MB per order
        // (measured 2026-12-10, 418 orders = 157MB). The 256MB site-wide limit would
        // fail at ~800 orders, so this one download gets a higher ceiling.
        ini_set('memory_limit', '1024M');
        set_time_limit(120);

        $filters     = $this->invoiceBasedFilters($request);
        $rows        = $this->invoiceBasedQuery($filters)->get()->map(fn ($row) => $this->mapInvoiceBasedRow($row));
        $totals      = $this->invoiceBasedTotals($filters);
        $logoDataUri = pdf_logo_data_uri();

        return Pdf::loadView('reports.invoice-based-pdf', compact('rows', 'totals', 'filters', 'logoDataUri'))
            ->setPaper('a4', 'portrait')
            ->download('invoice-based-report.pdf');
    }

    public function invoiceBasedExcel(Request $request)
    {
        $filters = $this->invoiceBasedFilters($request);
        $rows    = $this->invoiceBasedQuery($filters)->get()->map(fn ($row) => $this->mapInvoiceBasedRow($row));
        $totals  = $this->invoiceBasedTotals($filters);

        return (new InvoiceBasedReportExport($rows, $totals))->download('invoice-based-report.xlsx');
    }

    private function invoiceBasedFilters(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'integer', 'min:0'],
            'to'   => ['nullable', 'integer', 'min:0'],
            'sort' => ['nullable', 'in:asc,desc'],
        ]);

        $from = isset($validated['from']) ? (int) $validated['from'] : null;
        $to   = isset($validated['to']) ? (int) $validated['to'] : null;

        // Forgive a reversed range rather than returning nothing.
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return ['from' => $from, 'to' => $to, 'sort' => $validated['sort'] ?? 'asc'];
    }

    /**
     * Base query, filtered by range but not yet sorted/selected. order_number is a
     * varchar holding both legacy 6-digit and sequential 7-digit numbers, so it is
     * cast to a number for both range comparison and sorting (a string sort would
     * put 106371 after 1005335).
     */
    private function invoiceBasedBaseQuery(array $filters): \Illuminate\Database\Query\Builder
    {
        $itemQty = DB::table('order_items')
            ->select('order_id', DB::raw('SUM(total_qty) as total_qty'))
            ->groupBy('order_id');

        return DB::table('orders')
            ->leftJoin('catalogues', 'orders.catalogue_id', '=', 'catalogues.id')
            ->leftJoin('customers', 'orders.customer_id', '=', 'customers.id')
            ->leftJoinSub($itemQty, 'oi', 'oi.order_id', '=', 'orders.id')
            ->when($filters['from'] !== null, fn ($q) => $q->whereRaw('CAST(orders.order_number AS UNSIGNED) >= ?', [$filters['from']]))
            ->when($filters['to'] !== null, fn ($q) => $q->whereRaw('CAST(orders.order_number AS UNSIGNED) <= ?', [$filters['to']]));
    }

    private function invoiceBasedQuery(array $filters): \Illuminate\Database\Query\Builder
    {
        return $this->invoiceBasedBaseQuery($filters)
            ->select(
                'orders.id',
                'orders.order_number',
                'orders.submitted_at',
                'orders.status',
                'orders.total_amount',
                DB::raw('catalogues.name as catalogue_name'),
                DB::raw('COALESCE(customers.name, orders.submitted_name) as customer_name'),
                DB::raw('COALESCE(customers.city, orders.submitted_city) as city'),
                DB::raw('COALESCE(oi.total_qty, 0) as total_qty')
            )
            ->orderByRaw('CAST(orders.order_number AS UNSIGNED) ' . ($filters['sort'] === 'desc' ? 'DESC' : 'ASC'));
    }

    private function invoiceBasedTotals(array $filters): object
    {
        $t = $this->invoiceBasedBaseQuery($filters)
            ->selectRaw("SUM(CASE WHEN orders.status <> 'cancelled' THEN 1 ELSE 0 END) as orders_count")
            ->selectRaw("SUM(CASE WHEN orders.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_count")
            ->selectRaw("SUM(CASE WHEN orders.status <> 'cancelled' THEN COALESCE(oi.total_qty, 0) ELSE 0 END) as total_qty")
            ->selectRaw("SUM(CASE WHEN orders.status <> 'cancelled' THEN orders.total_amount ELSE 0 END) as total_bill")
            ->first();

        return (object) [
            'orders'    => (int) ($t->orders_count ?? 0),
            'cancelled' => (int) ($t->cancelled_count ?? 0),
            'qty'       => (int) ($t->total_qty ?? 0),
            'bill'      => (float) ($t->total_bill ?? 0),
        ];
    }

    private function mapInvoiceBasedRow(object $row): object
    {
        $cancelled = $row->status === 'cancelled';
        $qty       = $cancelled ? 0 : (int) $row->total_qty;
        $bill      = $cancelled ? 0.0 : (float) $row->total_amount;

        return (object) [
            'id'             => $row->id,
            'order_number'   => $row->order_number,
            'order_date'     => \Illuminate\Support\Carbon::parse($row->submitted_at),
            'catalogue_name' => $row->catalogue_name ?? '—',
            'customer_name'  => $row->customer_name,
            'city'           => $row->city,
            'cancelled'      => $cancelled,
            'qty'            => $qty,
            'rate'           => $qty > 0 ? (int) round($bill / $qty) : null,
            'bill'           => $bill,
        ];
    }

    // ── Bank Account Breakdown ────────────────────────────────────────────────

    public function bankAccountBreakdown(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $bankAccounts      = BankAccount::orderBy('title')->get();
        $orders            = $this->loadBankBreakdownData($catalogueId, $bankAccounts);

        return view('reports.bank-account-breakdown', compact('bankAccounts', 'selectedCatalogue', 'orders'));
    }

    public function bankAccountBreakdownPdf(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $bankAccounts      = BankAccount::orderBy('title')->get();
        $orders            = $this->loadBankBreakdownData($catalogueId, $bankAccounts);

        $logoDataUri = pdf_logo_data_uri();

        return Pdf::loadView('reports.bank-account-breakdown-pdf', compact('selectedCatalogue', 'bankAccounts', 'orders', 'logoDataUri'))
            ->setPaper('a4', 'landscape')
            ->download('bank-account-breakdown-' . str($selectedCatalogue->name)->slug() . '.pdf');
    }

    public function bankAccountBreakdownExcel(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $bankAccounts      = BankAccount::orderBy('title')->get();
        $orders            = $this->loadBankBreakdownData($catalogueId, $bankAccounts);

        return (new BankAccountBreakdownExport($orders, $bankAccounts, $selectedCatalogue))
            ->download('bank-account-breakdown-' . str($selectedCatalogue->name)->slug() . '.xlsx');
    }

    // ── Receivables by Bank ───────────────────────────────────────────────────

    public function receivablesByBank(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $banks             = BankAccount::orderBy('id')->get();
        $data              = $this->loadReceivablesByBankData($catalogueId, $banks);

        return view('reports.receivables-by-bank', array_merge(
            ['selectedCatalogue' => $selectedCatalogue, 'banks' => $banks],
            $data
        ));
    }

    public function receivablesByBankPdf(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $banks             = BankAccount::orderBy('id')->get();
        $data              = $this->loadReceivablesByBankData($catalogueId, $banks);
        $logoDataUri       = pdf_logo_data_uri();

        return Pdf::loadView('reports.receivables-by-bank-pdf', array_merge(
            ['selectedCatalogue' => $selectedCatalogue, 'banks' => $banks, 'logoDataUri' => $logoDataUri],
            $data
        ))
            ->setPaper('a4', 'landscape')
            ->download('receivables-by-bank-' . str($selectedCatalogue->name)->slug() . '.pdf');
    }

    public function receivablesByBankExcel(Request $request)
    {
        $selectedCatalogue = $this->activeCatalogue();
        $catalogueId       = $selectedCatalogue->id;
        $banks             = BankAccount::orderBy('id')->get();
        $data              = $this->loadReceivablesByBankData($catalogueId, $banks);

        return (new ReceivablesByBankExport(
            banks:             $banks,
            rows:              $data['rows'],
            grandReceivable:   $data['grandReceivable'],
            bankReceivables:   $data['bankReceivables'],
            miscReceivable:    $data['miscReceivable'],
            selectedCatalogue: $selectedCatalogue,
        ))->download('receivables-by-bank-' . str($selectedCatalogue->name)->slug() . '.xlsx');
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function activeCatalogue(): Catalogue
    {
        $id = (int) session('active_catalogue_id', 0);
        if (!$id) {
            abort(redirect()->route('reports.index')->with('error', 'No active catalogue selected. Please select one from the sidebar.'));
        }
        return Catalogue::findOrFail($id);
    }

    private function loadOrderBillData(int $catalogueId): \Illuminate\Support\Collection
    {
        return Order::with(['customer', 'items', 'payments', 'assignedBankAccount'])
            ->where('catalogue_id', $catalogueId)
            ->whereNotIn('status', ['cancelled'])
            ->orderBy('submitted_at')
            ->get()
            ->map(function (Order $order) {
                $order->agg_xs    = $order->items->sum('qty_xs');
                $order->agg_s     = $order->items->sum('qty_s');
                $order->agg_m     = $order->items->sum('qty_m');
                $order->agg_l     = $order->items->sum('qty_l');
                $order->agg_xl    = $order->items->sum('qty_xl');
                $order->agg_total = $order->items->sum('total_qty');
                $order->agg_rate  = $order->agg_total > 0
                    ? (int) round($order->total_amount / $order->agg_total)
                    : 0;
                $paymentTitles = $order->payments
                    ->pluck('title_given')
                    ->filter()
                    ->unique()
                    ->implode(' / ');
                $order->title_given_label = $paymentTitles
                    ?: ($order->assignedBankAccount?->title ?? '—');
                return $order;
            });
    }

    private function loadReceivablesByBankData(int $catalogueId, $banks): array
    {
        $orders = DB::table('orders')
            ->where('catalogue_id', $catalogueId)
            ->whereNotIn('status', ['cancelled'])
            ->leftJoin('bank_accounts as ab', 'orders.assigned_bank_account_id', '=', 'ab.id')
            ->leftJoin('customers', 'orders.customer_id', '=', 'customers.id')
            ->select(
                'orders.submitted_name',
                'orders.submitted_city',
                'orders.outstanding_balance',
                'orders.assigned_bank_account_id',
                DB::raw('ab.title as assigned_bank_title'),
                'customers.country as customer_country'
            )
            ->orderBy('orders.id')
            ->get();

        $grandReceivable  = 0.0;
        $bankReceivables  = $banks->mapWithKeys(fn($b) => [$b->id => 0.0])->all();
        $miscReceivable   = 0.0;
        $rows             = [];

        foreach ($orders as $order) {
            $outstanding = (float) $order->outstanding_balance;
            $bankRcv     = $banks->mapWithKeys(fn($b) => [$b->id => 0.0])->all();
            $misc        = 0.0;

            if ($outstanding > 0) {
                if ($order->assigned_bank_account_id) {
                    $bankRcv[$order->assigned_bank_account_id] = $outstanding;
                    $bankReceivables[$order->assigned_bank_account_id] += $outstanding;
                } else {
                    $misc = $outstanding;
                    $miscReceivable += $outstanding;
                }
            }

            $grandReceivable += $outstanding;

            $rows[] = [
                'name'        => $order->submitted_name,
                'city'        => $order->submitted_city ?? '',
                'country'     => $order->customer_country ?? '',
                'receivable'  => $outstanding,
                'title_given' => $order->assigned_bank_title ?? '',
                'bank_rcv'    => $bankRcv,
                'misc'        => $misc,
            ];
        }

        return compact('rows', 'grandReceivable', 'bankReceivables', 'miscReceivable');
    }

    private function loadBankBreakdownData(int $catalogueId, \Illuminate\Support\Collection $bankAccounts, bool $receivableOnly = false): \Illuminate\Support\Collection
    {
        $query = Order::with(['customer', 'payments'])
            ->where('catalogue_id', $catalogueId)
            ->whereIn('status', ['confirmed', 'stitching', 'dispatched']);

        if ($receivableOnly) {
            $query->where('outstanding_balance', '>', 0);
        }

        return $query->orderBy('submitted_at')
            ->get()
            ->map(function (Order $order) use ($bankAccounts) {
                $order->bank_totals = $bankAccounts->mapWithKeys(fn($ba) => [
                    $ba->id => (float) $order->payments
                        ->where('bank_account_id', $ba->id)
                        ->sum('amount'),
                ]);
                $order->misc_total = (float) $order->payments
                    ->whereNull('bank_account_id')
                    ->sum('amount');
                $order->title_given_label = $order->payments
                    ->pluck('title_given')
                    ->filter()
                    ->unique()
                    ->implode(' / ') ?: '—';
                return $order;
            });
    }
}
