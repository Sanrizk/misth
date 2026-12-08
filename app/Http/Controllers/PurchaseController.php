<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

use Illuminate\Support\Facades\DB;
use App\Models\Purchase;
use App\Models\Material;
use App\Models\Supplier;
use App\Models\CashFlow;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;


class PurchaseController extends Controller
{
    public function index(Request $request)
    {
        $query = Purchase::with(['supplier', 'user', 'purchaseItems.material']);

        if ($request->filled('search')) {
            $query->where('invoice_number', 'like', '%' . $request->search . '%')
                  ->orWhereHas('supplier', function($q) use ($request) {
                      $q->where('name', 'like', '%' . $request->search . '%');
                  });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('purchase_date', [$request->start_date, $request->end_date]);
        }

        $purchases = $query->paginate(10);
        
        if ($request->wantsJson()) {
            return response()->json($purchases);
        }

        $suppliers = Supplier::all();
        $materials = Material::all();

        return view('purchases.index', compact('purchases', 'suppliers', 'materials'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'purchase_date' => 'required|date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.material_id' => 'required|exists:materials,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        DB::transaction(function () use ($validated) {
            $purchase = Purchase::create([
                'supplier_id' => $validated['supplier_id'],
                'user_id' => auth()->id() ?? 1, // fallback to 1 for tests/seeder if needed, or simply auth()->id()
                'purchase_date' => $validated['purchase_date'],
                'notes' => $validated['notes'],
                'status' => 'draft',
                'invoice_number' => 'INV-' . time(),
            ]);

            // Ambil data bahan baku dari database agar harga satuan akurat dan terverifikasi dari backend
            $materialIds = collect($validated['items'])->pluck('material_id')->unique();
            $materials = Material::whereIn('id', $materialIds)->get()->keyBy('id');

            $totalAmount = 0;
            foreach ($validated['items'] as $item) {
                $material = $materials->get($item['material_id']);
                // Gunakan harga satuan resmi dari database bahan baku
                $unitPrice = $material ? (float) $material->price_per_unit : 0;
                $subtotal = $item['quantity'] * $unitPrice;
                $totalAmount += $subtotal;

                $purchase->purchaseItems()->create([
                    'material_id' => $item['material_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                ]);
            }

            $purchase->update(['total_amount' => $totalAmount]);
        });

        return redirect()->route('purchases.index')->with('success', 'Pembelian berhasil ditambahkan.');
    }

    public function show(Purchase $purchase)
    {
        $purchase->load(['supplier', 'user', 'purchaseItems.material']);
        return response()->json($purchase);
    }

    public function update(Request $request, Purchase $purchase)
    {
        if ($purchase->status !== 'draft') {
            return redirect()->route('purchases.index')->with('error', 'Hanya pembelian draft yang bisa diedit.');
        }

        $validated = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'purchase_date' => 'required|date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.material_id' => 'required|exists:materials,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        DB::transaction(function () use ($validated, $purchase) {
            $purchase->update([
                'supplier_id' => $validated['supplier_id'],
                'purchase_date' => $validated['purchase_date'],
                'notes' => $validated['notes'],
            ]);

            $purchase->purchaseItems()->delete();

            // Ambil data bahan baku dari database agar harga satuan akurat dan terverifikasi dari backend
            $materialIds = collect($validated['items'])->pluck('material_id')->unique();
            $materials = Material::whereIn('id', $materialIds)->get()->keyBy('id');

            $totalAmount = 0;
            foreach ($validated['items'] as $item) {
                $material = $materials->get($item['material_id']);
                // Gunakan harga satuan resmi dari database bahan baku
                $unitPrice = $material ? (float) $material->price_per_unit : 0;
                $subtotal = $item['quantity'] * $unitPrice;
                $totalAmount += $subtotal;

                $purchase->purchaseItems()->create([
                    'material_id' => $item['material_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                ]);
            }

            $purchase->update(['total_amount' => $totalAmount]);
        });

        return redirect()->route('purchases.index')->with('success', 'Pembelian berhasil diperbarui.');
    }

    public function updateStatus(Request $request, Purchase $purchase)
    {
        $validated = $request->validate([
            'status' => 'required|in:draft,confirmed,received,cancelled',
        ]);

        $newStatus = $validated['status'];
        $oldStatus = $purchase->status;

        if ($newStatus === $oldStatus) {
            return redirect()->route('purchases.index');
        }

        if ($newStatus === 'cancelled' && in_array($oldStatus, ['confirmed', 'received'])) {
            return redirect()->route('purchases.index')->with('error', 'status tidak bisa diubah');
        }

        DB::transaction(function () use ($purchase, $newStatus, $oldStatus) {
            // When status changes to received
            if ($newStatus === 'received' && $oldStatus !== 'received') {
                foreach ($purchase->purchaseItems as $item) {
                    $material = $item->material;
                    $material->stock += $item->quantity;
                    if ($material->stock > 0 && $material->status === 'inactive') {
                        $material->status = 'active';
                    }
                    $material->save();
                }

                // Catat kas keluar otomatis jika belum ada
                CashFlow::firstOrCreate(
                    [
                        'reference_type' => 'purchase',
                        'reference_id' => $purchase->id,
                    ],
                    [
                        'cash_number' => 'KAS-BELI-' . ($purchase->invoice_number ?: ('PO-' . $purchase->id)),
                        'transaction_date' => $purchase->purchase_date ? Carbon::parse($purchase->purchase_date)->toDateString() : now()->toDateString(),
                        'type' => 'out',
                        'category' => 'Pembelian Bahan Baku',
                        'amount' => $purchase->total_amount,
                        'user_id' => Auth::id() ?? $purchase->user_id,
                        'description' => 'Pembelian Bahan ke Supplier: ' . (optional($purchase->supplier)->name ?? '-') . ($purchase->invoice_number ? ' (No: ' . $purchase->invoice_number . ')' : ''),
                    ]
                );
            }

            // When status changes to cancelled from received
            if ($newStatus === 'cancelled' && $oldStatus === 'received') {
                foreach ($purchase->purchaseItems as $item) {
                    $material = $item->material;
                    $material->stock -= $item->quantity;
                    $material->save();
                }

                // Hapus kas keluar otomatis jika dibatalkan
                CashFlow::where('reference_type', 'purchase')
                    ->where('reference_id', $purchase->id)
                    ->delete();
            }

            $purchase->update(['status' => $newStatus]);
        });

        return redirect()->route('purchases.index')->with('success', 'Status pembelian diperbarui.');
    }

    public function destroy(Purchase $purchase)
    {
        if ($purchase->status !== 'draft') {
            return redirect()->route('purchases.index')->with('error', 'Hanya pembelian draft yang bisa dihapus.');
        }

        $purchase->delete();
        return redirect()->route('purchases.index')->with('success', 'Pembelian berhasil dihapus.');
    }

    public function printOrder(Request $request, Purchase $purchase)
    {
        $purchase->load(['supplier', 'user.role', 'purchaseItems.material']);

        $pdf = Pdf::loadView('purchases.pdf.order', compact('purchase'))
            ->setPaper('a4', 'portrait');

        $filename = 'PO-' . ($purchase->invoice_number ?: $purchase->id) . '.pdf';

        if ($request->get('download')) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }
}
