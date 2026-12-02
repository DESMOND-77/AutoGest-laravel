<?php

// Invoked by the concurrency suite in a separate PHP process and connection.
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Services\PaymentService;
use App\Domain\Store\Models\Order;
use App\Domain\Store\Models\PurchaseOrder;
use App\Domain\Store\Services\OrderService;
use App\Domain\Store\Services\PurchaseOrderService;
use App\Domain\Students\Services\EmailOtpService;
use App\Domain\Tenancy\Models\Structure;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $operation, $tenantId, $id, $argument] = $argv;
TenantContext::set(Structure::query()->findOrFail((int) $tenantId));
$subject = match ($operation) {
    'record' => Invoice::query()->findOrFail((int) $id),
    'cancel-payment' => Payment::query()->findOrFail((int) $id),
    'cancel-order' => Order::query()->findOrFail((int) $id),
    'receive' => PurchaseOrder::query()->findOrFail((int) $id),
    'otp' => User::query()->findOrFail((int) $id),
};

echo "READY\n";
flush();

try {
    match ($operation) {
        'record' => app(PaymentService::class)->record($subject, ['amount' => '60', 'method' => 'cash']),
        'cancel-payment' => app(PaymentService::class)->cancel($subject),
        'cancel-order' => app(OrderService::class)->cancel($subject),
        'receive' => app(PurchaseOrderService::class)->receive($subject, [(int) $argument => 7]),
        'otp' => app(EmailOtpService::class)->verify($subject, $argument),
    };
    echo json_encode(['result' => 'ok'])."\n";
} catch (Throwable $e) {
    echo json_encode(['result' => get_class($e), 'message' => $e->getMessage()])."\n";
}
