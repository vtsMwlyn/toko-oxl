<?php

namespace App\Http\Controllers;

use App\Helpers\DraftReservationHelper;
use App\Models\ActionLog;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Traits\DeductsStock;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class CashierController extends Controller
{
    use DeductsStock;
    public function index()
    {
        return Inertia::render('Cashier/Index', [
            'products'  => DraftReservationHelper::augmentProducts(
                               Product::with(['variants', 'discounts'])->orderBy('name')->get()
                           ),
            'customers' => Customer::orderBy('name')->get(['id', 'name', 'phone']),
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

        foreach ($validatedData['items'] as $item) {
            $sale->items()->create([
                'variant_id' => $item['variant_id'],
                'price'      => $item['price'],
                'discount'   => $item['discount'] ?? 0,
                'qty'        => $item['qty'],
                'type'       => $item['type'],
            ]);
        }

        if ($validatedData['status'] === 'Fixed') {
            $this->applyStockDelta($validatedData['items'] ?? [], +1, $sale);
        }

        ActionLog::create([
            'user_id' => Auth::id(),
            'message' => 'Membuat penjualan kasir ' . $sale->date . ' ' . $sale->time . ' antrian ' . $sale->queue_number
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

        return back()->with('queue_number', $sale->queue_number);
    }
}
