<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use App\Models\PlantType;
use App\Models\Planting;
use App\Models\Supplier;
use App\Models\Material;
use App\Models\Purchase;
use App\Models\CashFlow;
use App\Models\StockAdjustment;

class DataMutationTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);
        return User::factory()->create(['role_id' => $role->id]);
    }

    // ==========================================
    // 1. SUPPLIER (ADMIN & PERSEDIAAN)
    // ==========================================
    public function test_supplier_store_with_valid_and_invalid_phone()
    {
        $admin = $this->createUser('admin');
        $petani = $this->createUser('petani');

        // Petani dilarang tambah supplier (403)
        $this->actingAs($petani)->post('/suppliers', [
            'name' => 'PT Hidroponik Jaya',
            'phone' => '081234567890',
            'address' => 'Bandung',
        ])->assertStatus(403);

        // Admin input nomor telepon BUKAN angka (harus gagal validasi 422 / session error)
        $responseInvalid = $this->actingAs($admin)->from('/suppliers')->post('/suppliers', [
            'name' => 'PT Gagal Phone',
            'phone' => 'BukanNomor123',
            'address' => 'Jakarta',
        ]);
        $responseInvalid->assertSessionHasErrors('phone');
        $this->assertDatabaseMissing('suppliers', ['name' => 'PT Gagal Phone']);

        // Admin input nomor telepon valid angka (sukses tersimpan)
        $responseValid = $this->actingAs($admin)->from('/suppliers')->post('/suppliers', [
            'name' => 'PT Mitra Tani Makmur',
            'phone' => '081234567890',
            'address' => 'Jl. Kebun No. 10',
        ]);
        $responseValid->assertRedirect('/suppliers');
        $this->assertDatabaseHas('suppliers', [
            'name' => 'PT Mitra Tani Makmur',
            'phone' => '081234567890',
        ]);
    }

    // ==========================================
    // 2. USER (ADMIN ONLY)
    // ==========================================
    public function test_user_store_validation_numeric_phone()
    {
        $admin = $this->createUser('admin');
        $rolePetani = Role::firstOrCreate(['name' => 'petani']);

        // Input telepon bukan angka
        $resInvalid = $this->actingAs($admin)->from('/users/create')->post('/users', [
            'name' => 'User Baru',
            'email' => 'userbaru@misth.my.id',
            'phone' => 'nomor-hp-huruf',
            'role_id' => $rolePetani->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);
        $resInvalid->assertSessionHasErrors('phone');
        $this->assertDatabaseMissing('users', ['email' => 'userbaru@misth.my.id']);

        // Input data user valid
        $resValid = $this->actingAs($admin)->from('/users/create')->post('/users', [
            'name' => 'Petani Sukses',
            'email' => 'petani.sukses@misth.my.id',
            'phone' => '089876543210',
            'role_id' => $rolePetani->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);
        $resValid->assertRedirect('/users');
        $this->assertDatabaseHas('users', [
            'email' => 'petani.sukses@misth.my.id',
            'phone' => '089876543210',
        ]);
    }

    // ==========================================
    // 3. PEMBELIAN & VALIDASI HARGA DARI DATABASE
    // ==========================================
    public function test_purchase_store_uses_database_price_ignoring_form_manipulation()
    {
        $persediaan = $this->createUser('persediaan');
        $supplier = Supplier::create([
            'name' => 'CV Nutrisi Alam',
            'phone' => '081122334455',
            'address' => 'Bogor',
        ]);

        $material = Material::create([
            'code' => 'MAT-TEST01',
            'name' => 'Nutrisi AB Mix Spesial',
            'category' => 'nutrient',
            'unit' => 'liter',
            'stock' => 10,
            'min_stock' => 2,
            'price_per_unit' => 50000, // Harga resmi di DB: 50.000
            'status' => 'active',
        ]);

        // Coba manipulasi unit_price dari form menjadi 1.000 (diskon palsu dari inspect)
        $response = $this->actingAs($persediaan)->post('/purchases', [
            'supplier_id' => $supplier->id,
            'purchase_date' => '2026-11-10',
            'notes' => 'Pembelian batch uji coba',
            'items' => [
                [
                    'material_id' => $material->id,
                    'quantity' => 4,
                    'unit_price' => 1000, // Manipulasi harga di UI
                ]
            ],
        ]);

        $response->assertRedirect('/purchases');

        // Sistem backend HARUS memakai harga resmi DB (50.000 * 4 = 200.000), BUKAN 1.000 * 4 = 4.000
        $this->assertDatabaseHas('purchases', [
            'supplier_id' => $supplier->id,
            'total_amount' => 200000,
        ]);

        $this->assertDatabaseHas('purchase_items', [
            'material_id' => $material->id,
            'quantity' => 4,
            'unit_price' => 50000,
            'subtotal' => 200000,
        ]);
    }

    public function test_purchase_print_po_pdf_endpoint()
    {
        $persediaan = $this->createUser('persediaan');
        $supplier = Supplier::create([
            'name' => 'CV Vendor Print',
            'phone' => '081299887766',
        ]);
        $purchase = Purchase::create([
            'supplier_id' => $supplier->id,
            'user_id' => $persediaan->id,
            'purchase_date' => '2026-11-10',
            'invoice_number' => 'INV-TEST-PRINT-01',
            'total_amount' => 100000,
            'status' => 'draft',
        ]);

        $response = $this->actingAs($persediaan)->get('/purchases/' . $purchase->id . '/print');
        $response->assertStatus(200);
        $response->assertHeader('content-type', 'application/pdf');
    }

    // ==========================================
    // 4. PENANAMAN & AKTIVITAS KEBUN (ADMIN & PETANI)
    // ==========================================
    public function test_planting_store_by_petani()
    {
        $petani = $this->createUser('petani');
        $plantType = PlantType::create([
            'name' => 'Selada Hijau Test',
            'estimated_harvest_days' => 30,
            'description' => 'Selada hidroponik renyah dan segar',
        ]);

        $response = $this->actingAs($petani)->post('/plantings', [
            'plant_type_id' => $plantType->id,
            'user_id' => $petani->id,
            'quantity_seeds' => 150,
            'start_date' => '2026-11-01',
        ]);

        $response->assertRedirect('/plantings');
        $this->assertDatabaseHas('plantings', [
            'plant_type_id' => $plantType->id,
            'quantity_seeds' => 150,
            'status' => 'in_progress',
        ]);
    }

    public function test_maintenance_and_water_quality_logs_creation()
    {
        $petani = $this->createUser('petani');
        $plantType = PlantType::create(['name' => 'Pakcoy Mini', 'estimated_harvest_days' => 25, 'description' => 'Pakcoy hijau segar']);
        $planting = Planting::create([
            'plant_type_id' => $plantType->id,
            'user_id' => $petani->id,
            'batch_code' => 'BATCH-TEST-2026-01',
            'quantity_seeds' => 100,
            'start_date' => '2026-11-01',
            'status' => 'in_progress',
        ]);

        // Input Log Perawatan
        $resMaint = $this->actingAs($petani)->post('/maintenance-logs', [
            'planting_id' => $planting->id,
            'activity_date' => '2026-11-05 08:30:00',
            'action_type' => 'Pemberian Nutrisi AB Mix',
            'nutrients_ppm' => 1200,
            'notes' => 'PPM dinaikkan sesuai jadwal',
        ]);
        $resMaint->assertRedirect();
        $this->assertDatabaseHas('maintenance_logs', [
            'planting_id' => $planting->id,
            'action_type' => 'Pemberian Nutrisi AB Mix',
            'nutrients_ppm' => 1200,
        ]);

        // Input Log Kualitas Air
        $resWater = $this->actingAs($petani)->post('/water-quality-logs', [
            'planting_id' => $planting->id,
            'checked_at' => '2026-11-05 09:00:00',
            'ph_level' => 6.5,
            'tds_ppm' => 1150,
            'water_temp' => 26.5,
            'notes' => 'Air tandon jernih',
        ]);
        $resWater->assertRedirect();
        $this->assertDatabaseHas('water_quality_logs', [
            'planting_id' => $planting->id,
            'ph_level' => 6.5,
            'tds_ppm' => 1150,
        ]);
    }

    public function test_harvest_store_and_finish_checkbox()
    {
        $petani = $this->createUser('petani');
        $plantType = PlantType::create(['name' => 'Bayam Merah', 'estimated_harvest_days' => 20, 'description' => 'Bayam merah organik']);
        $planting = Planting::create([
            'plant_type_id' => $plantType->id,
            'user_id' => $petani->id,
            'batch_code' => 'BATCH-HARV-2026-01',
            'quantity_seeds' => 100,
            'start_date' => '2026-10-15',
            'status' => 'in_progress',
        ]);

        // Panen parsial (belum selesai / tanpa checkbox is_finished)
        $resPartial = $this->actingAs($petani)->post('/harvests', [
            'planting_id' => $planting->id,
            'harvest_date' => '2026-11-05',
            'total_yield_quantity' => 40,
            'total_yield_weight' => 8.5,
            'quality_grade' => 'Grade A',
            'notes' => 'Panen petik pertama',
        ]);
        $resPartial->assertRedirect();
        $this->assertEquals('in_progress', $planting->fresh()->status);

        // Panen habis (dengan checkbox is_finished = on / 1)
        $resFinished = $this->actingAs($petani)->post('/harvests', [
            'planting_id' => $planting->id,
            'harvest_date' => '2026-11-08',
            'total_yield_quantity' => 60,
            'total_yield_weight' => 12.0,
            'quality_grade' => 'Grade A',
            'is_finished' => '1',
            'notes' => 'Panen tuntas habis',
        ]);
        $resFinished->assertRedirect();
        $this->assertEquals('harvested', $planting->fresh()->status);
    }

    // ==========================================
    // 5. STOK OPNAME (ADMIN & PERSEDIAAN)
    // ==========================================
    public function test_stock_opname_store_adjusts_physical_stock()
    {
        $persediaan = $this->createUser('persediaan');
        $petani = $this->createUser('petani');
        $material = Material::create([
            'code' => 'MAT-OPN01',
            'name' => 'Rockwool Media Tanam',
            'category' => 'operational',
            'unit' => 'pcs',
            'stock' => 50,
            'min_stock' => 10,
            'price_per_unit' => 2000,
            'status' => 'active',
        ]);

        // Petani dilarang akses write opname (403)
        $this->actingAs($petani)->post('/stocks/opname', [
            'material_id' => $material->id,
            'adjustment_date' => '2026-11-08',
            'type' => 'out',
            'quantity' => 5,
            'reason' => 'Rusak / basah',
        ])->assertStatus(403);

        // Persediaan input penyesuaian opname (out = pengurangan fisik 5 pcs)
        $resOpname = $this->actingAs($persediaan)->post('/stocks/opname', [
            'material_id' => $material->id,
            'adjustment_date' => '2026-11-08',
            'type' => 'out',
            'quantity' => 5,
            'reason' => 'Rusak lembab',
            'notes' => 'Ditemukan saat sidak gudang',
        ]);
        $resOpname->assertRedirect('/stocks/opname');

        // Verifikasi database adjustment dan update stok bahan (50 - 5 = 45)
        $this->assertDatabaseHas('stock_adjustments', [
            'material_id' => $material->id,
            'type' => 'out',
            'quantity' => 5,
            'stock_before' => 50,
            'stock_after' => 45,
        ]);
        $this->assertEquals(45, (float) $material->fresh()->stock);
    }

    // ==========================================
    // 6. KEUANGAN / CASH FLOW (ADMIN & KEUANGAN)
    // ==========================================
    public function test_cashflow_store_by_keuangan()
    {
        $keuangan = $this->createUser('keuangan');
        $persediaan = $this->createUser('persediaan');

        // Persediaan dilarang write kas keuangan (403)
        $this->actingAs($persediaan)->post('/finance', [
            'transaction_date' => '2026-11-08',
            'type' => 'in',
            'category' => 'Penjualan Panen',
            'amount' => 2500000,
        ])->assertStatus(403);

        // Keuangan mencatat pemasukan
        $resKas = $this->actingAs($keuangan)->post('/finance', [
            'transaction_date' => '2026-11-08',
            'type' => 'in',
            'category' => 'Penjualan Panen',
            'amount' => 3500000,
            'description' => 'Penjualan selada ke supermarket',
        ]);
        $resKas->assertRedirect('/finance');

        $this->assertDatabaseHas('cash_flows', [
            'type' => 'in',
            'category' => 'Penjualan Panen',
            'amount' => 3500000,
            'reference_type' => 'manual',
        ]);
    }
}
