<?php

use App\Domain\Finance\Exceptions\PaymentAlreadyCancelled;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Store\Models\Product;
use App\Domain\Store\Models\Supplier;
use App\Domain\Store\Services\OrderService;
use App\Domain\Store\Services\PurchaseOrderService;
use App\Domain\Students\Exceptions\InvalidOtp;
use App\Domain\Students\Models\EmailOtp;
use App\Domain\Tenancy\Models\Structure;
use App\Models\User;
use App\Support\TenantContext;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('Concurrency checks require MySQL row locks.');
    }
    $this->seed(RoleSeeder::class);
    $this->structure = Structure::factory()->create();
    TenantContext::set($this->structure);
});

afterEach(fn () => TenantContext::clear());

/**
 * Hold the row until both workers have loaded their own stale model, then
 * release both. The workers use independent connections, not nested test
 * transactions. These tests must run against a disposable database.
 *
 * @return list<string> worker results
 */
function runConcurrentWorkers(string $table, int $lockedId, string $operation, int $tenantId, int $subjectId, string $argument = ''): array
{
    $connection = config('database.connections.mysql');
    $env = array_merge(getenv(), [
        'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'),
        'DB_CONNECTION' => 'mysql', 'DB_HOST' => (string) $connection['host'],
        'DB_PORT' => (string) $connection['port'], 'DB_DATABASE' => (string) $connection['database'],
        'DB_USERNAME' => (string) $connection['username'], 'DB_PASSWORD' => (string) $connection['password'],
        'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'TELESCOPE_ENABLED' => 'false',
    ]);
    $workers = [];
    DB::beginTransaction();
    try {
        DB::table($table)->where('id', $lockedId)->lockForUpdate()->first();
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open(
                [PHP_BINARY, base_path('tests/Fixtures/concurrency/worker.php'), $operation, (string) $tenantId, (string) $subjectId, $argument],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                $env,
            );
            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start concurrency worker.');
            }
            fclose($pipes[0]);
            $workers[] = [$process, $pipes];
            stream_set_timeout($pipes[1], 30);
            if (trim((string) fgets($pipes[1])) !== 'READY') {
                throw new RuntimeException('Concurrency worker did not become ready.');
            }
        }
        DB::commit();
        $results = [];
        while ($workers !== []) {
            [$process, $pipes] = array_shift($workers);
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
            $result = json_decode(trim($output), true);
            if ($status !== 0 || ! isset($result['result'])) {
                throw new RuntimeException("Concurrency worker failed: {$errors} {$output}");
            }
            $results[] = $result['result'];
        }

        return $results;
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($workers as [$process, $pipes]) {
            proc_terminate($process);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }
}

it('serializes concurrent payments and cancellations', function () {
    $invoice = Invoice::factory()->create(['structure_id' => $this->structure->id, 'amount_due' => 100, 'amount_paid' => 0]);
    $results = runConcurrentWorkers('invoices', $invoice->id, 'record', $this->structure->id, $invoice->id);
    expect($results)->toContain('ok')->toContain(ValidationException::class);
    expect((float) $invoice->fresh()->amount_paid)->toBe(60.0);
    $payment = $invoice->payments()->sole();
    $results = runConcurrentWorkers('invoices', $invoice->id, 'cancel-payment', $this->structure->id, $payment->id);
    expect($results)->toContain('ok')->toContain(PaymentAlreadyCancelled::class);
    expect((float) $invoice->fresh()->amount_paid)->toBe(0.0);
    expect(LedgerEntry::query()->count())->toBe(2);
});

it('restores stock once when two requests cancel the same order', function () {
    $product = Product::factory()->create(['structure_id' => $this->structure->id, 'stock_quantity' => 5]);
    $order = app(OrderService::class)->place([['product_id' => $product->id, 'quantity' => 2]], null, 'Client')['order'];
    $results = runConcurrentWorkers('orders', $order->id, 'cancel-order', $this->structure->id, $order->id);
    expect($results)->toBe(['ok', 'ok']);
    expect($product->fresh()->stock_quantity)->toBe(5);
});

it('never receives more than the outstanding purchase order quantity', function () {
    $product = Product::factory()->create(['structure_id' => $this->structure->id, 'stock_quantity' => 0]);
    $supplier = Supplier::factory()->create(['structure_id' => $this->structure->id]);
    $order = app(PurchaseOrderService::class)->place($supplier, [['product_id' => $product->id, 'quantity' => 10]]);
    $line = $order->items()->sole();
    $results = runConcurrentWorkers('purchase_orders', $order->id, 'receive', $this->structure->id, $order->id, (string) $line->id);
    expect($results)->toBe(['ok', 'ok']);
    expect($product->fresh()->stock_quantity)->toBe(10);
    expect($line->fresh()->quantity_received)->toBe(10);
});

it('consumes an OTP only once across concurrent verification requests', function () {
    $user = User::factory()->create(['structure_id' => $this->structure->id]);
    $otp = EmailOtp::factory()->create([
        'user_id' => $user->id,
        'code_hash' => hash_hmac('sha256', '123456', (string) config('app.key')),
    ]);
    $results = runConcurrentWorkers('email_otps', $otp->id, 'otp', $this->structure->id, $user->id, '123456');
    expect($results)->toContain('ok')->toContain(InvalidOtp::class);
    expect($otp->fresh()->consumed_at)->not->toBeNull();
});

it('enforces the final OTP attempt under simultaneous incorrect guesses', function () {
    $user = User::factory()->create(['structure_id' => $this->structure->id]);
    $otp = EmailOtp::factory()->create([
        'user_id' => $user->id,
        'attempts' => 4,
        'code_hash' => hash_hmac('sha256', '123456', (string) config('app.key')),
    ]);
    $results = runConcurrentWorkers('email_otps', $otp->id, 'otp', $this->structure->id, $user->id, '000000');
    expect($results)->toBe([InvalidOtp::class, InvalidOtp::class]);
    expect($otp->fresh()->attempts)->toBe(5);
    expect($otp->fresh()->consumed_at)->toBeNull();
});
