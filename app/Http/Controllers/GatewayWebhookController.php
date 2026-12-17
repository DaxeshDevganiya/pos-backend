<?php

namespace App\Http\Controllers;

use App\Contracts\PaymentGateway;
use App\Exceptions\ApiException;
use App\Services\Billing\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GatewayWebhookController extends Controller
{
    public function __invoke(Request $request, PaymentGateway $gateway, SubscriptionService $subs): JsonResponse
    {
        if (! $gateway->verifyWebhook($request->getContent(), $request->header('X-Gateway-Signature'))) {
            throw new ApiException('invalid_signature', 'Invalid webhook signature.', 401);
        }

        return response()->json(['handled' => $subs->handleWebhook((array) $request->json()->all())]);
    }
}
