<?php

use App\Http\Controllers\CreditNoteLineReturnPdfController;
use App\Http\Controllers\CreditNotePdfController;
use App\Http\Controllers\InvoicePdfController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PurchaseOrderItemReturnPdfController;
use App\Http\Controllers\VtcRideReceiptController;
use App\Http\Controllers\VtcQuotationController;
use App\Http\Controllers\VtcInvoiceController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/dashboard', function () {
    return Inertia::render('Dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/vtc-invoices/{invoice}/pdf', [VtcInvoiceController::class, 'show'])->name('vtc-invoices.pdf');
    Route::get('/vtc-quotations/{quotation}/invoice-preview', [VtcInvoiceController::class, 'preview'])->name('vtc-invoices.preview');
    Route::get('/vtc-quotations/{quotation}/pdf', [VtcQuotationController::class, 'show'])->name('vtc-quotations.pdf');
    Route::get('/vtc-rides/{vtcRide}/quotation-preview', [VtcQuotationController::class, 'preview'])->name('vtc-quotations.preview');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Étape 5.9 : reçu récapitulatif imprimable d'une course VTC
    // confirmée. Hors du panel Filament (pas de layout admin, pensé
    // pour l'impression) — l'autorisation est vérifiée dans le
    // contrôleur, pas ici (cf. VtcRideReceiptController).
    Route::get('/vtc-rides/{vtcRide}/receipt', [VtcRideReceiptController::class, 'show'])
        ->name('vtc-rides.receipt');

    // Étape T23 — PDF d'une facture émise, régénéré à chaque appel
    // depuis les données figées d'Invoice/InvoiceLine (jamais depuis
    // SalesOrder/Customer/CompanySettings, contrainte 9). Hors du panel
    // Filament, même principe que le reçu VTC ci-dessus : l'autorisation
    // est vérifiée dans le contrôleur (cf. InvoicePdfController).
    Route::get('/invoices/{invoice}/pdf', [InvoicePdfController::class, 'show'])
        ->name('invoices.pdf');

    // Étape T24 — PDF d'un avoir émis, régénéré à chaque appel depuis
    // les données figées de CreditNote/CreditNoteLine (jamais depuis
    // Invoice/Customer/CompanySettings). Même principe que le PDF de
    // facture ci-dessus.
    Route::get('/credit-notes/{creditNote}/pdf', [CreditNotePdfController::class, 'show'])
        ->name('credit-notes.pdf');

    // Chantier "bon de retour" (décisions 1 à 6, validées) — PDF d'un
    // retour physique client, régénéré à chaque appel depuis les
    // données figées de CreditNoteLineReturn (jamais depuis
    // CreditNoteLine/Product). Même principe que les routes PDF
    // ci-dessus : autorisation vérifiée dans le contrôleur (cf.
    // CreditNoteLineReturnPdfController).
    Route::get('/credit-note-line-returns/{creditNoteLineReturn}/pdf', [CreditNoteLineReturnPdfController::class, 'show'])
        ->name('credit-note-line-returns.pdf');

    // Chantier "bon de retour" — PDF d'un retour physique fournisseur,
    // régénéré à chaque appel depuis les données figées de
    // PurchaseOrderItemReturn (jamais depuis PurchaseOrderItem/Product/
    // Supplier). Même principe que ci-dessus (cf.
    // PurchaseOrderItemReturnPdfController).
    Route::get('/purchase-order-item-returns/{purchaseOrderItemReturn}/pdf', [PurchaseOrderItemReturnPdfController::class, 'show'])
        ->name('purchase-order-item-returns.pdf');
});

require __DIR__.'/auth.php';
Route::get('/admin/agent', function () {
    return 'Agent IA fonctionne !';
});
