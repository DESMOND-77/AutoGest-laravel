<?php

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\LedgerEntryType;
use App\Domain\Finance\Exceptions\PaymentAlreadyCancelled;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Finance\Services\PaymentService;
use App\Domain\Students\Models\Student;
use App\Domain\Tenancy\Enums\StructureStatus;
use App\Domain\Tenancy\Models\Structure;
use App\Models\User;
use App\Support\TenantContext;
use Database\Seeders\RoleSeeder;
use Illuminate\Validation\ValidationException;

/**
 * Regression coverage for the still-open remark in fixs.md #1: the legacy
 * admin/eleves.php edit form showed payment fields but its save handler only
 * ever touched the `eleves` table, never `paiements`. In the rewrite, Student
 * and Invoice/Payment are separate aggregates behind separate policies and
 * controllers - there is no shared form to desync in the first place.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);

    $this->structure = Structure::factory()->create(['status' => StructureStatus::Active]);
    $this->admin = User::factory()->create(['structure_id' => $this->structure->id]);
    $this->admin->assignRole('admin');

    $this->student = Student::factory()->create([
        'structure_id' => $this->structure->id,
        'last_name' => 'Mabika',
        'first_name' => 'Sylvie',
    ]);

    $this->invoice = Invoice::factory()->create([
        'structure_id' => $this->structure->id,
        'student_id' => $this->student->id,
        'amount_due' => 200000,
        'amount_paid' => 0,
    ]);
});

it('records a partial payment, updates the invoice, and journals a ledger entry', function () {
    $this->actingAs($this->admin)
        ->post(route('finance.invoices.payments.store', $this->invoice), [
            'amount' => 80000,
            'method' => 'cash',
        ])
        ->assertRedirect(route('finance.invoices.show', $this->invoice));

    $this->invoice->refresh();
    expect((float) $this->invoice->amount_paid)->toBe(80000.0);
    expect($this->invoice->status)->toBe(InvoiceStatus::Partial);

    $entry = LedgerEntry::query()->where('structure_id', $this->structure->id)->sole();
    expect((float) $entry->amount)->toBe(80000.0);
    expect($entry->type)->toBe(LedgerEntryType::Income);
});

it('marks the invoice paid once payments cover the full amount', function () {
    $this->actingAs($this->admin)->post(route('finance.invoices.payments.store', $this->invoice), [
        'amount' => 200000, 'method' => 'bank',
    ]);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Paid);
    expect($this->invoice->balanceDue())->toBe(0.0);
});

it('rejects a payment larger than the invoice balance due', function () {
    $this->actingAs($this->admin)
        ->post(route('finance.invoices.payments.store', $this->invoice), [
            'amount' => 250000,
            'method' => 'cash',
        ])
        ->assertSessionHasErrors('amount');

    expect((float) $this->invoice->refresh()->amount_paid)->toBe(0.0);
});

it('rejects a payment that would exceed the remaining balance after a partial payment', function () {
    $this->actingAs($this->admin)->post(route('finance.invoices.payments.store', $this->invoice), [
        'amount' => 150000, 'method' => 'cash',
    ]);

    $this->actingAs($this->admin)
        ->post(route('finance.invoices.payments.store', $this->invoice), [
            'amount' => 50001,
            'method' => 'cash',
        ])
        ->assertSessionHasErrors('amount');

    expect((float) $this->invoice->refresh()->amount_paid)->toBe(150000.0);
});

it('cancels a payment, reverses the invoice balance, and journals a compensating entry', function () {
    $this->actingAs($this->admin)->post(route('finance.invoices.payments.store', $this->invoice), [
        'amount' => 80000, 'method' => 'cash',
    ]);

    $payment = $this->invoice->payments()->sole();

    $this->actingAs($this->admin)
        ->post(route('finance.payments.cancel', $payment), ['reason' => 'Erreur de saisie'])
        ->assertRedirect(route('finance.invoices.show', $this->invoice));

    $payment->refresh();
    expect($payment->isCancelled())->toBeTrue();
    expect($payment->cancellation_reason)->toBe('Erreur de saisie');

    $this->invoice->refresh();
    expect((float) $this->invoice->amount_paid)->toBe(0.0);
    expect($this->invoice->status)->toBe(InvoiceStatus::Unpaid);

    $entries = LedgerEntry::query()->where('structure_id', $this->structure->id)->get();
    expect($entries)->toHaveCount(2);
    expect($entries->firstWhere('type', LedgerEntryType::Expense))->not->toBeNull();
});

it('does not let a payment be cancelled twice', function () {
    $this->actingAs($this->admin)->post(route('finance.invoices.payments.store', $this->invoice), [
        'amount' => 80000, 'method' => 'cash',
    ]);

    $payment = $this->invoice->payments()->sole();

    $this->actingAs($this->admin)->post(route('finance.payments.cancel', $payment));

    $this->actingAs($this->admin)
        ->post(route('finance.payments.cancel', $payment))
        ->assertSessionHasErrors('payment');
});

it('a cancelled payment frees up balance for a new payment within the cap', function () {
    $this->actingAs($this->admin)->post(route('finance.invoices.payments.store', $this->invoice), [
        'amount' => 200000, 'method' => 'cash',
    ]);

    $payment = $this->invoice->payments()->sole();
    $this->actingAs($this->admin)->post(route('finance.payments.cancel', $payment));

    $this->actingAs($this->admin)
        ->post(route('finance.invoices.payments.store', $this->invoice), [
            'amount' => 200000, 'method' => 'cash',
        ])
        ->assertRedirect(route('finance.invoices.show', $this->invoice));

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Paid);
});

it('editing a student never changes any invoice or payment', function () {
    $this->actingAs($this->admin)->post(route('finance.invoices.payments.store', $this->invoice), [
        'amount' => 50000, 'method' => 'cash',
    ]);

    $before = $this->invoice->refresh()->only(['amount_paid', 'status']);

    $this->actingAs($this->admin)->put(route('students.update', $this->student), [
        'last_name' => 'Mabika',
        'first_name' => 'Sylvie-Renamed',
        'license_category' => 'B',
        'course_type' => 'normal',
    ])->assertRedirect();

    expect($this->invoice->refresh()->only(['amount_paid', 'status']))->toBe($before);
});

it('rechecks the current balance and cancellation status even with stale models', function () {
    TenantContext::set($this->structure);
    try {
        $service = app(PaymentService::class);
        $stale = $this->invoice->fresh();
        $payment = $service->record($this->invoice, ['amount' => 150000, 'method' => 'cash'], $this->admin);
        expect(fn () => $service->record($stale, ['amount' => 60000, 'method' => 'cash'], $this->admin))
            ->toThrow(ValidationException::class);
        $stalePayment = $payment->fresh();
        $service->cancel($payment, $this->admin);
        expect(fn () => $service->cancel($stalePayment, $this->admin))
            ->toThrow(PaymentAlreadyCancelled::class);
        expect((float) $this->invoice->fresh()->amount_paid)->toBe(0.0);
        expect(LedgerEntry::query()->count())->toBe(2);
    } finally {
        TenantContext::clear();
    }
});

it('rejects non-decimal and overly precise payment amounts without a server error', function () {
    foreach (['invalid', '1e4', '1.234'] as $amount) {
        $this->actingAs($this->admin)->post(route('finance.invoices.payments.store', $this->invoice), [
            'amount' => $amount, 'method' => 'cash',
        ])->assertSessionHasErrors('amount');
    }
    expect((float) $this->invoice->fresh()->amount_paid)->toBe(0.0);
});
