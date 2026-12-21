<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessAppleNotificationV2;
use App\Jobs\ProcessGoogleNotification;
use App\Jobs\ProcessRevenueCatWebhook;
use App\Services\AppStoreConnectAuth;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use App\Models\Subscription;
use Carbon\Carbon;
use Exception;



class WebhookController extends Controller
{
    public function handle(Request $request)
    {
        $signedPayload = $request->input('signedPayload');

        if (!$signedPayload) {
            // Log the error for missing payload but still return 200 to prevent retries
            Log::error('App Store V2 Notification received with missing signedPayload.');
            return response()->json(['status' => 'ok']);
        }
        // This is crucial: respond quickly (within a few seconds) and process asynchronously.
        ProcessAppleNotificationV2::dispatch($signedPayload)->onQueue('apple-webhooks');

        // 3. Respond with 200 OK to acknowledge receipt
        return response()->json(['status' => 'ok'], 200);
    }

    public function handleGoogle(Request $request)
    {

        $data = $request->input('message.data');
        // here ye need to set a job for better and background processing
        ProcessGoogleNotification::dispatch($data)->onQueue('google-webhooks');
        // Must return a 200 status code to acknowledge receipt
        return response()->json(['status' => 'ok'], 200);
    }

    public function handleRevenueCat(Request $request): JsonResponse
    {
        $expectedAuth = trim((string) config('services.revenuecat.webhook_auth'));
        [$authHeader, $authSource] = $this->revenueCatAuthorizationHeader($request);
        $parsed = $this->parseAuthorizationHeader($authHeader);
        $expected = $this->parseAuthorizationHeader($expectedAuth);
        $schemeAllowed = $parsed['scheme'] === null || $parsed['scheme'] === 'bearer';

        if (!$schemeAllowed || !$this->revenueCatAuthMatches($parsed['token'], $expected['token'])) {
            Log::error('RevenueCat webhook unauthorized', [
                'has_expected_auth' => $expectedAuth !== '',
                'has_auth_header' => $authHeader !== '',
                'auth_source' => $authSource,
                'auth_scheme' => $parsed['scheme'],
                'received_header' => $authHeader,
                'received_token' => $parsed['token'],
                'expected_token' => $expected['token'],
            ]);
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $payload = $request->all();
        $event = $payload['event'] ?? $payload;
        if (is_array($event) && strtoupper((string) ($event['type'] ?? '')) === 'TEST') {
            return response()->json(['status' => 'ok'], 200);
        }

        ProcessRevenueCatWebhook::dispatch($payload)->onQueue('revenuecat-webhooks');

        return response()->json(['status' => 'ok'], 200);
    }

    /**
     * Authorization can arrive as the request header, or on Apache/CGI as a server variable.
     * MDN format: Authorization: <auth-scheme> <authorization-parameters>
     */
    private function revenueCatAuthorizationHeader(Request $request): array
    {
        $candidates = [
            'header' => $request->headers->get('Authorization'),
            'authorization' => $request->header('Authorization'),
            'http_authorization' => $request->server('HTTP_AUTHORIZATION'),
            'redirect_http_authorization' => $request->server('REDIRECT_HTTP_AUTHORIZATION'),
        ];

        if (function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    $candidates['apache_request_headers'] = $value;
                    break;
                }
            }
        }

        foreach ($candidates as $source => $value) {
            if (is_string($value) && trim($value) !== '') {
                return [trim($value), $source];
            }
        }

        return ['', null];
    }

    private function parseAuthorizationHeader(string $header): array
    {
        $header = trim($header);
        if ($header === '') {
            return ['scheme' => null, 'token' => ''];
        }

        if (preg_match('/^([A-Za-z][A-Za-z0-9._-]*)\s+(.+)$/', $header, $matches)) {
            return [
                'scheme' => strtolower($matches[1]),
                'token' => trim($matches[2]),
            ];
        }

        return ['scheme' => null, 'token' => $header];
    }

    private function revenueCatAuthMatches(string $receivedToken, string $expectedToken): bool
    {
        if ($expectedToken === '' || $receivedToken === '') {
            return false;
        }

        return hash_equals($expectedToken, $receivedToken);
    }

    public function decodeApple(Request $request): JsonResponse
    {
        $signedPayload = $request->input('signedPayload');
        if (!$signedPayload) {
            return response()->json(['error' => 'signedPayload is required'], 400);
        }
        $auth = new AppStoreConnectAuth();
        try {
            $decodedTransactionInfo = $auth->JWSParse($signedPayload);
            return response()->json(['decodedTransactionInfo' => $decodedTransactionInfo], 200);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage() ], 500);
        }
        
    }
}