<?php

namespace App\Http\Controllers;

use App\Exports\SaleByProductExport;
use App\Exports\SaleBySaleExport;
use App\Exports\SaleBySpecificProductExport;
use App\Exports\SaleBySpecificVariantExport;
use App\Helpers\DraftReservationHelper;
use App\Helpers\ModelChangeLogger;
use App\Helpers\SaleItemChangeLogger;
use App\Models\ActionLog;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Variant;
use App\Traits\DeductsStock;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class SaleController extends Controller
{
    use DeductsStock;
    public function index(Request $request)
    {
        $user = Auth::user();
        $from = $request->input('from');
        $to   = $request->input('to');

        $mapSale = fn ($sale) => array_merge($sale->toArray(), [
            'total'        => $sale->calculateTotal(),
            'cashier_name' => $sale->user?->name,
        ]);

        $baseQuery = fn () => Sale::with('items.variant.product', 'user')
            ->when($user->role === 'User', fn ($q) => $q->where('user_id', $user->id));

        $todaySales = $baseQuery()
            ->where('date', today()->toDateString())
            ->orderByDesc('time')
            ->get()
            ->map($mapSale);

        // Paginate by distinct dates (20 dates per page)
        $paginatedDates = Sale::select('date')
            ->when($user->role === 'User', fn ($q) => $q->where('user_id', $user->id))
            ->when($from, fn ($q) => $q->where('date', '>=', $from))
            ->when($to,   fn ($q) => $q->where('date', '<=', $to))
            ->groupBy('date')
            ->orderByDesc('date')
            ->paginate(20);

        // Load all sales for the current page's dates
        $dateValues = collect($paginatedDates->items())->pluck('date');

        $salesForPage = $baseQuery()
            ->whereIn('date', $dateValues)
            ->orderByDesc('time')
            ->get()
            ->map($mapSale)
            ->groupBy('date');

        $historySales = $paginatedDates->through(fn ($row) => [
            'date'  => $row->date,
            'sales' => ($salesForPage[$row->date] ?? collect())->values(),
        ]);

        return Inertia::render('Admin/Sale/Index', [
            'today_sales'   => $todaySales,
            'history_sales' => $historySales,
            'from'          => $from,
            'to'            => $to,
            'products'      => DraftReservationHelper::augmentProducts(
                                    Product::with(['variants', 'discounts'])->orderBy('name')->get()
                                ),
            'customers'     => Customer::orderBy('name')->get(['id', 'name', 'phone']),
        ]);
    }

    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'date'               => 'required|date',
            'time'               => 'required',
            'customer_name'      => 'nullable|string|max:255|exists:customers,name',
            'status'             => 'required|in:Draft,Fixed',
            'type'               => 'required|in:Offline,Online',
            'items'              => 'required|array',
            'items.*.variant_id' => 'required|integer|exists:variants,id',
            'items.*.price'      => 'required|numeric|min:0',
            'items.*.qty'        => 'required|integer|min:1',
            'items.*.discount'   => 'nullable|numeric|min:0',
            'items.*.type'       => 'required|in:Sell,Return',
            'discount'           => 'nullable|numeric|min:0',
        ], [
            'customer_name.exists' => 'Pelanggan harus dipilih dari daftar pelanggan terdaftar.',
        ]);

        // Guard: ensure requested Sell qty does not exceed stock minus reservations in other Draft sales
        $stockError = DraftReservationHelper::validateStockAvailability($validatedData['items'] ?? []);
        if ($stockError) {
            return back()->withErrors(['items' => 'Stok tidak mencukupi: ' . $stockError])->withInput();
        }

        $sale = Sale::create([
            'user_id'       => Auth::id(),
            'date'          => $validatedData['date'],
            'time'          => $validatedData['time'],
            'customer_name' => $validatedData['customer_name'] ?? null,
            'status'        => $validatedData['status'],
            'type'          => $validatedData['type'],
            'discount'      => $validatedData['discount'] ?? 0,
            'queue_number'  => Sale::nextQueueNumber($validatedData['date']),
        ]);

        $this->syncItems($sale, $request->items ?? []);

        if ($validatedData['status'] === 'Fixed') {
            $this->applyStockDelta($request->items ?? [], +1, $sale);
        }

        ActionLog::create([
            'user_id' => Auth::id(),
            'message' => 'Membuat penjualan ' . $sale->date . ' ' . $sale->time . ' antrian ' . $sale->queue_number
                . ($sale->customer_name ? ' a.n. ' . $sale->customer_name : '') . ' (status: ' . $sale->status . ')',
            'changes' => [
                ['field' => 'date',          'old' => null, 'new' => $sale->date],
                ['field' => 'time',          'old' => null, 'new' => $sale->time],
                ['field' => 'queue_number',  'old' => null, 'new' => $sale->queue_number],
                ['field' => 'status',        'old' => null, 'new' => $sale->status],
                ['field' => 'type',          'old' => null, 'new' => $sale->type],
                ['field' => 'discount',      'old' => null, 'new' => $sale->discount],
                ['field' => 'customer_name', 'old' => null, 'new' => $sale->customer_name],
            ],
        ]);

        return back()->with('success', 'Penjualan berhasil disimpan.');
    }

    public function update(Request $request, Sale $sale)
    {
        $validatedData = $request->validate([
            'date'               => 'required|date',
            'time'               => 'required',
            'customer_name'      => 'nullable|string|max:255|exists:customers,name',
            'status'             => 'required|in:Draft,Fixed',
            'type'               => 'required|in:Offline,Online',
            'items'              => 'array',
            'items.*.variant_id' => 'required|integer|exists:variants,id',
            'items.*.price'      => 'required|numeric|min:0',
            'items.*.qty'        => 'required|integer|min:1',
            'items.*.discount'   => 'nullable|numeric|min:0',
            'items.*.type'       => 'required|in:Sell,Return',
            'discount'           => 'nullable|numeric|min:0',
        ], [
            'customer_name.exists' => 'Pelanggan harus dipilih dari daftar pelanggan terdaftar.',
        ]);

        // return $validatedData;

        // Guard: ensure requested Sell qty does not exceed stock minus reservations in other Draft sales
        // Exclude this sale's own items from the reservation count.
        $sale->load('items');
        $stockError = DraftReservationHelper::validateStockAvailability(
            $validatedData['items'] ?? [],
            $sale->id,
            $sale->status === 'Fixed' ? $sale->items->toArray() : []
        );
        if ($stockError) {
            return back()->withErrors(['items' => 'Stok tidak mencukupi: ' . $stockError])->withInput();
        }

        // 1. Lock fields for cashiers: date/time always, status only when already Fixed
        if (Auth::user()->role !== 'Admin') {
            $validatedData['date'] = $sale->date;
            $validatedData['time'] = $sale->time;
            if ($sale->status === 'Fixed') {
                $validatedData['status'] = $sale->status;
            }
        }

        // 2. If the sale's date changed, assign the next queue number for the target date
        $dateChanged = Carbon::parse($sale->date)->toDateString() !== Carbon::parse($validatedData['date'])->toDateString();
        $newQueueNumber = $dateChanged
            ? Sale::nextQueueNumber(Carbon::parse($validatedData['date'])->toDateString(), $sale->id)
            : $sale->queue_number;

        if ($dateChanged) {
            $validatedData['queue_number'] = $newQueueNumber;
        }

        // 3. Track sale field changes
        $changes = ModelChangeLogger::getChanges($sale, $validatedData);

        // 4. Track item changes BEFORE DB mutation
        $itemChanges = SaleItemChangeLogger::diff(
            $sale->items,
            collect($validatedData['items'] ?? [])
        );

        // Merge
        $changes = array_merge($changes, $itemChanges);

        $oldStatus = $sale->status;
        $newStatus = $validatedData['status'];

        if ($oldStatus === 'Fixed') {
            $sale->load('items');
            $this->applyStockDelta($sale->items, -1, $sale);
        }

        $sale->update([
            'date'          => $validatedData['date'],
            'time'          => $validatedData['time'],
            'customer_name' => $validatedData['customer_name'] ?? null,
            'status'        => $newStatus,
            'type'          => $validatedData['type'],
            'discount'      => $validatedData['discount'] ?? 0,
            'queue_number'  => $newQueueNumber,
        ]);

        $sale->items()->delete();
        $this->syncItems($sale, $validatedData['items'] ?? []);

        if ($newStatus === 'Fixed') {
            $this->applyStockDelta($validatedData['items'] ?? [], +1, $sale);
        }

        // 4. Log
        if (!empty($changes)) {
            ActionLog::create([
                'user_id' => Auth::id(),
                'message' => 'Memperbaharui data penjualan '
                    . $sale->date . ' '
                    . $sale->time . ' antrian '
                    . $sale->queue_number,
                'changes' => $changes,
            ]);
        }

        return back()->with('success', 'Penjualan berhasil diperbarui.');
    }

    public function destroy(Request $request, Sale $sale)
    {
        $preserveStock = filter_var($request->input('preserve_stock', false), FILTER_VALIDATE_BOOLEAN);

        if ($sale->status === 'Fixed' && !$preserveStock) {
            $sale->load('items');
            $this->applyStockDelta($sale->items, -1, $sale);
        }

        ActionLog::create([
            'user_id' => Auth::id(),
            'message' => 'Menghapus penjualan ' . $sale->date . ' ' . $sale->time . ' antrian ' . $sale->queue_number
                . ($sale->customer_name ? ' a.n. ' . $sale->customer_name : ''),
            'changes' => [
                ['field' => 'date',          'old' => $sale->date,          'new' => null],
                ['field' => 'time',          'old' => $sale->time,          'new' => null],
                ['field' => 'queue_number',  'old' => $sale->queue_number,  'new' => null],
                ['field' => 'status',        'old' => $sale->status,        'new' => null],
                ['field' => 'type',          'old' => $sale->type,          'new' => null],
                ['field' => 'discount',      'old' => $sale->discount,      'new' => null],
                ['field' => 'customer_name', 'old' => $sale->customer_name, 'new' => null],
            ],
        ]);

        $sale->items()->delete();
        $sale->delete();

        return back()->with('success', 'Penjualan berhasil dihapus.');
    }

    public function destroyBatch(Request $request)
    {
        $validated = $request->validate([
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:sales,id'],
            'preserve_stock' => ['nullable', 'boolean'],
        ]);

        $preserveStock = filter_var($request->input('preserve_stock', false), FILTER_VALIDATE_BOOLEAN);

        $sales = Sale::with('items')->whereIn('id', $validated['ids'])->get();

        foreach ($sales as $sale) {
            if ($sale->status === 'Fixed' && !$preserveStock) {
                $this->applyStockDelta($sale->items, -1, $sale);
            }
            $sale->items()->delete();
            $sale->delete();
        }

        $ids = implode(', ', $validated['ids']);
        ActionLog::create([
            'user_id' => Auth::id(),
            'message' => 'Menghapus ' . count($validated['ids']) . ' penjualan sekaligus (IDs: ' . $ids . ')',
            'changes' => $sales->map(fn ($s) => [
                'field' => $s->date . ' ' . $s->time . ' antrian ' . $s->queue_number
                    . ($s->customer_name ? ' a.n. ' . $s->customer_name : ''),
                'old'   => $s->status,
                'new'   => null,
            ])->values()->toArray(),
        ]);

        return back()->with('success', 'Penjualan berhasil dihapus.');
    }

    public function set_fixed(Sale $sale)
    {
        $sale->load('items');
        $this->applyStockDelta($sale->items, +1, $sale);

        $sale->update(['status' => 'Fixed']);

        ActionLog::create([
            'user_id' => Auth::id(),
            'message' => 'Mengubah status penjualan ' . $sale->date . ' ' . $sale->time . ' antrian ' . $sale->queue_number . ' atas nama ' . $sale->customer_name . ' menjadi Fixed.',
        ]);

        return back()->with('success', 'Status penjualan diubah menjadi Fixed.');
    }

    public function set_draft(Sale $sale)
    {
        // Only HeadCashier can revert to Draft
        if (Auth::user()->role !== 'HeadCashier') {
            abort(403);
        }

        // Sale must currently be Fixed to revert
        if ($sale->status !== 'Fixed') {
            return back()->withErrors(['status' => 'Hanya penjualan Fixed yang dapat dikembalikan ke Draft.']);
        }

        $sale->load('items');
        // Return stock back to inventory
        $this->applyStockDelta($sale->items, -1, $sale);

        $sale->update(['status' => 'Draft']);

        ActionLog::create([
            'user_id' => Auth::id(),
            'message' => 'Mengembalikan status penjualan ' . $sale->date . ' ' . $sale->time . ' antrian ' . $sale->queue_number
                . ($sale->customer_name ? ' a.n. ' . $sale->customer_name : '') . ' dari Fixed ke Draft.',
            'changes' => [
                ['field' => 'status', 'old' => 'Fixed', 'new' => 'Draft'],
            ],
        ]);

        return back()->with('success', 'Status penjualan dikembalikan ke Draft.');
    }

    public function destroyByRange(Request $request)
    {
        $validated = $request->validate([
            'from'          => ['required', 'date'],
            'to'            => ['required', 'date', 'after_or_equal:from'],
            'customer_name' => ['nullable', 'string'],
            'preserve_stock' => ['nullable', 'boolean'],
        ]);

        $preserveStock = filter_var($request->input('preserve_stock', false), FILTER_VALIDATE_BOOLEAN);

        $sales = Sale::with('items')
            ->whereDate('date', '>=', $validated['from'])
            ->whereDate('date', '<=', $validated['to'])
            ->when($validated['customer_name'] ?? null, fn ($q, $name) => $q->where('customer_name', $name))
            ->get();

        $count = $sales->count();

        foreach ($sales as $sale) {
            if ($sale->status === 'Fixed' && !$preserveStock) {
                $this->applyStockDelta($sale->items, -1, $sale);
            }
            $sale->items()->delete();
            $sale->delete();
        }

        ActionLog::create([
            'user_id' => Auth::id(),
            'message' => 'Menghapus ' . $count . ' penjualan rentang ' . $validated['from'] . ' s/d ' . $validated['to']
                . ($validated['customer_name'] ? ' a.n. ' . $validated['customer_name'] : ''),
            'changes' => $sales->map(fn ($s) => [
                'field' => $s->date . ' ' . $s->time . ' antrian ' . $s->queue_number
                    . ($s->customer_name ? ' a.n. ' . $s->customer_name : ''),
                'old'   => $s->status,
                'new'   => null,
            ])->values()->toArray(),
        ]);

        return back()->with('success', "{$count} penjualan berhasil dihapus.");
    }

    public function exportByProduct(Request $request)
    {
        $percent  = (float) $request->input('qty_percent', 100);
        $percent  = max(1, min(100, $percent));
        $from     = $request->input('from');
        $to       = $request->input('to');
        $filename = 'penjualan_per_produk_' . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(new SaleByProductExport($percent, $from, $to), $filename);
    }

    public function exportBySpecificProduct(Request $request, Variant $variant)
    {
        $percent  = (float) $request->input('qty_percent', 100);
        $percent  = max(1, min(100, $percent));
        $from     = $request->input('from');
        $to       = $request->input('to');
        $filename = 'penjualan_' . str($variant->product->name)->slug('_') . '_' . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(new SaleBySpecificVariantExport($variant, $percent, $from, $to), $filename);
    }

    public function exportBySpecificProductGroup(Request $request, Product $product)
    {
        $percent  = (float) $request->input('qty_percent', 100);
        $percent  = max(1, min(100, $percent));
        $from     = $request->input('from');
        $to       = $request->input('to');
        $filename = 'penjualan_' . str($product->name)->slug('_') . '_semua_varian_' . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(new SaleBySpecificProductExport($product, $percent, $from, $to), $filename);
    }

    public function exportBySale(Request $request)
    {
        $percent  = (float) $request->input('qty_percent', 100);
        $percent  = max(1, min(100, $percent));
        $from     = $request->input('from');
        $to       = $request->input('to');
        $filename = 'penjualan_per_transaksi_' . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(new SaleBySaleExport($percent, $from, $to), $filename);
    }

    // ── Private helper ────────────────────────────────────────────────────────

    private function syncItems(Sale $sale, array $items): void
    {
        foreach ($items as $item) {
            $sale->items()->create([
                'variant_id' => $item['variant_id'],
                'price'      => $item['price'],
                'discount'   => $item['discount'] ?? 0,
                'qty'        => $item['qty'],
                'type'       => $item['type'],
            ]);
        }
    }

}

