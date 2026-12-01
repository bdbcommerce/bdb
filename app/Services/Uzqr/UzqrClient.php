<?php

namespace App\Services\Uzqr;

use App\Models\UzqrSetting;
use App\Services\AiErrorAlerts;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UzQR POS API (.claude/docs "ТИ UzQR API POS 1.1"): dynamic QR invoices, their status, cancel, the fiscal receipt
 * link. Every request carries `Auth: INN:sha1(timestamp + API key):timestamp`; HTTPS only, 20 s, no redirects.
 * Settings: Settings → UzQR (`UzqrSetting`, the key encrypted); a value set in .env (UZQR_BASE_URL, UZQR_INN,
 * UZQR_API_KEY, UZQR_FISCAL_MODULE) wins over the saved one and is locked in the form.
 */
class UzqrClient
{
    public const TIMEOUT = 20;

    public const ALREADY_PAID = 3002;

    public const NOT_FOUND = 3001;

    private ?UzqrSetting $settings = null;

    private function credential(string $name): string
    {
        return ($this->settings ??= UzqrSetting::current())->credential($name);
    }

    /**
     * https://host.name[:port][/path]: a public host name with a dot and a letters-only ending — never an IP address,
     * a bare number, localhost or an internal name (the signed Auth header must not be sent inside our own network).
     */
    public static function validUrl(mixed $url): bool
    {
        if (! is_string($url) || ! preg_match('#^https://([a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,24})(:\d{1,5})?(/[^\s?\#]*)?\z#i', $url, $m)) {
            return false;
        }

        return ! preg_match('/(^|\.)(localhost|local|localdomain|internal|intranet|lan|home|corp)\z/i', $m[1]);
    }

    /** What is still missing ([] = ready). */
    public function missing(): array
    {
        $this->settings = UzqrSetting::current(); // fresh: the settings may have just been saved
        $url = $this->credential('base_url');

        return array_keys(array_filter([
            'the switch "UzQR payment codes are switched on"' => ! $this->settings->enabled,
            'the UzQR API address (an https address)' => ! self::validUrl($url),
            'the company INN' => ! preg_match('/^(\d{9}|\d{14})\z/', $this->credential('inn')),
            'the API key' => blank($this->credential('key')),
            'the fiscal module number (14 characters)' => ! preg_match('/^[A-Za-z0-9]{14}\z/', $this->credential('fiscal_module')),
        ]));
    }

    public function configured(): bool
    {
        return $this->missing() === [];
    }

    /** @return array{ok: bool, status: int, data: array, code: ?int, message: ?string} */
    public function createInvoice(string $externalId, float $amount): array
    {
        return $this->request('post', 'invoice/create', [
            'external_id' => $externalId,
            'amount' => number_format($amount, 2, '.', ''),
            'fiscal_module' => $this->credential('fiscal_module'),
        ]);
    }

    public function status(string $invoiceId): array
    {
        return $this->request('get', 'invoice/status', ['invoice_id' => $invoiceId]);
    }

    public function cancel(string $invoiceId): array
    {
        return $this->request('post', 'invoice/cancel', ['invoice_id' => $invoiceId]);
    }

    public function sendReceipt(string $payId, string $url): array
    {
        return $this->request('post', 'receipt/send', ['pay_id' => $payId, 'fiscal_receipt_url' => $url]);
    }

    /** The settings test from the instruction: an empty create — 400 means the connection works, 401 a wrong key. */
    public function test(): array
    {
        return $this->request('post', 'invoice/create', []);
    }

    private function request(string $method, string $path, array $data): array
    {
        $failed = fn (int $status, ?int $code, string $message) => ['ok' => false, 'status' => $status, 'data' => [], 'code' => $code, 'message' => $message];
        if (! $this->configured()) {
            return $failed(0, null, 'UzQR is not set up: '.implode(', ', $this->missing()).'.');
        }
        $timestamp = (string) time();
        $key = $this->credential('key');
        $url = rtrim($this->credential('base_url'), '/').'/api/v1/pos/'.$path;

        try {
            $http = Http::withHeaders(['Auth' => $this->credential('inn').':'.sha1($timestamp.$key).':'.$timestamp])
                ->acceptJson()->timeout(self::TIMEOUT)->connectTimeout(10)->withoutRedirecting();
            $response = $method === 'get' ? $http->get($url, $data) : $http->asJson()->post($url, $data === [] ? (object) [] : $data);
        } catch (Throwable $e) {
            Log::warning('UzQR request failed', ['path' => $path, 'error' => str_replace($key, '***', $e->getMessage())]);

            return $failed(0, null, 'UzQR did not answer.');
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];
        if (is_array($error = $body['error'] ?? null) || ! $response->successful()) {
            $code = is_numeric($error['error_code'] ?? null) ? (int) $error['error_code'] : null;
            // The provider's own words, one line, never trusted as HTML.
            $text = is_string($error['user_message'] ?? null) ? $error['user_message'] : (is_string($error['message'] ?? null) ? $error['message'] : 'HTTP '.$response->status());

            // Masked before it is cut, so every reader (the invoice row, the log, the chats) gets it without our keys.
            $text = AiErrorAlerts::withoutSecrets($text, $key, config('services.uzqr.key'), UzqrSetting::current()->storedKey());

            return $failed($response->status(), $code, mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $text) ?? ''), 0, 200));
        }

        return ['ok' => true, 'status' => $response->status(), 'data' => $body, 'code' => null, 'message' => null];
    }
}
