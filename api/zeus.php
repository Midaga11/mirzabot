<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('Asia/Tehran');

function zeusResponse(bool $ok, string $message, array $data = [], int $http = 200): void
{
    http_response_code($http);
    echo json_encode(['status' => $ok, 'message' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function zeusBody(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw === false ? '' : $raw, true);
    return is_array($data) ? $data : [];
}

function zeusBearer(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\\s+([A-Za-z0-9_-]{40,160})$/i', trim($header), $m)) {
        return null;
    }
    return $m[1];
}

function zeusRedeem(PDO $pdo, array $data): void
{
    $code = strtoupper(trim((string)($data['activation_code'] ?? '')));
    $device = trim((string)($data['device_id'] ?? ''));
    if (!preg_match('/^[A-HJ-NP-Z2-9]{10}$/', $code) || strlen($device) < 16 || strlen($device) > 128) {
        zeusResponse(false, 'کد یا شناسه دستگاه نامعتبر است.', [], 400);
    }

    $codeHash = hash('sha256', $code);
    $deviceHash = hash('sha256', $device);
    $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $tokenHash = hash('sha256', $token);

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id_invoice, expires_at, redeemed_at FROM zeus_activation WHERE code_hash = ? FOR UPDATE');
        $stmt->execute([$codeHash]);
        $activation = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$activation || $activation['redeemed_at'] !== null || strtotime($activation['expires_at']) < time()) {
            $pdo->rollBack();
            zeusResponse(false, 'کد فعال‌سازی نامعتبر، منقضی یا قبلاً استفاده شده است.', [], 403);
        }

        $expires = date('Y-m-d H:i:s', time() + 90 * 86400);
        $update = $pdo->prepare('UPDATE zeus_activation SET redeemed_at = NOW(), device_hash = ?, token_hash = ?, token_expires_at = ? WHERE id_invoice = ? AND redeemed_at IS NULL');
        $update->execute([$deviceHash, $tokenHash, $expires, $activation['id_invoice']]);
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            zeusResponse(false, 'این کد قبلاً فعال شده است.', [], 409);
        }
        $pdo->commit();
        zeusResponse(true, 'فعال‌سازی انجام شد.', ['access_token' => $token, 'token_type' => 'Bearer', 'expires_at' => $expires]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[ZEUS] redeem error: ' . $e->getMessage());
        zeusResponse(false, 'خطای داخلی سرور.', [], 500);
    }
}

function zeusServers(PDO $pdo): void
{
    $token = zeusBearer();
    if ($token === null) {
        zeusResponse(false, 'توکن معتبر ارسال نشده است.', [], 401);
    }

    $stmt = $pdo->prepare('SELECT id_invoice FROM zeus_activation WHERE token_hash = ? AND token_expires_at > NOW() LIMIT 1');
    $stmt->execute([hash('sha256', $token)]);
    $invoiceId = $stmt->fetchColumn();
    if (!$invoiceId) {
        zeusResponse(false, 'نشست معتبر نیست؛ دوباره فعال‌سازی کنید.', [], 401);
    }

    $invoiceStmt = $pdo->prepare("SELECT id_invoice, username, Service_location, name_product, Volume, Service_time, Status FROM invoice WHERE id_invoice = ? AND Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold') LIMIT 1");
    $invoiceStmt->execute([$invoiceId]);
    $invoice = $invoiceStmt->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        zeusResponse(true, 'سرویسی برای این حساب پیدا نشد.', ['servers' => []]);
    }

    try {
        $manager = new ManagePanel();
        $remote = $manager->DataUser($invoice['Service_location'], $invoice['username']);
        if (!is_array($remote) || ($remote['status'] ?? '') === 'Unsuccessful') {
            zeusResponse(false, 'دریافت وضعیت سرویس از پنل ناموفق بود.', [], 502);
        }
        $server = [
            'id' => (string)$invoice['id_invoice'],
            'name' => (string)$invoice['Service_location'],
            'username' => (string)$invoice['username'],
            'product' => (string)$invoice['name_product'],
            'status' => (string)($remote['status'] ?? $invoice['Status']),
            'expire' => (int)($remote['expire'] ?? 0),
            'data_limit' => (int)($remote['data_limit'] ?? 0),
            'used_traffic' => (int)($remote['used_traffic'] ?? 0),
            'subscription_url' => (string)($remote['subscription_url'] ?? ''),
            'links' => is_array($remote['links'] ?? null) ? array_values($remote['links']) : [],
        ];
        zeusResponse(true, 'لیست سرویس‌ها دریافت شد.', ['servers' => [$server], 'refreshed_at' => time()]);
    } catch (Throwable $e) {
        error_log('[ZEUS] server sync error: ' . $e->getMessage());
        zeusResponse(false, 'خطای دریافت سرویس از پنل.', [], 502);
    }
}

try {
    if (!isset($pdo) || !$pdo instanceof PDO) {
        zeusResponse(false, 'دیتابیس در دسترس نیست.', [], 500);
    }
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'POST') {
        $body = zeusBody();
        if (($body['action'] ?? '') !== 'redeem') {
            zeusResponse(false, 'درخواست نامعتبر است.', [], 400);
        }
        zeusRedeem($pdo, $body);
    }
    if ($method === 'GET' && ($_GET['action'] ?? 'servers') === 'servers') {
        zeusServers($pdo);
    }
    zeusResponse(false, 'متد پشتیبانی نمی‌شود.', [], 405);
} catch (Throwable $e) {
    error_log('[ZEUS] endpoint error: ' . $e->getMessage());
    zeusResponse(false, 'خطای داخلی سرور.', [], 500);
}
