<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Mail\SubscriptionActivatedMail;
use App\Models\CreditGrant;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Support\LocaleProfile;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Cashier\Cashier;
use Stripe\BillingPortal\Session as BillingPortalSession;
use Stripe\ErrorObject;
use Stripe\Exception\InvalidRequestException;

/**
 * StripeService
 *
 * Implements official "Post-Checkout Provisioning" best practices from Stripe and Laravel Cashier.
 *
 * Logic Flow:
 * 1. Checkout Session Creation: Attaches metadata to both Session and Subscription.
 * 2. Fulfillment (Idempotent): Guaranteed activation via Webhooks or Success-page polling.
 */
class StripeService
{
    /**
     * Currencies whose Stripe amounts have no minor unit. ISK and UGX are left
     * out on purpose: Stripe still represents them as two-decimal amounts.
     *
     * @see https://docs.stripe.com/currencies
     */
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    private const THREE_DECIMAL_CURRENCIES = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];

    /**
     * Create a Stripe Checkout Session.
     */
    public function createCheckoutSession(User $user, Product $product, Plan $plan, ?string $locale = 'auto')
    {
        if (! $plan->stripe_price_id) {
            throw new Exception('Plan does not have a Stripe price ID configured');
        }

        $locale = $locale ?? 'auto';
        $stripeLocale = $this->determineStripeLocale($locale);
        [$successUrl, $cancelUrl] = $this->checkoutReturnUrls($product, $locale);

        // Core Metadata used for fulfillment
        $metadata = [
            'user_id' => (string) $user->id,
            'product_id' => (string) $product->id,
            'plan_id' => (string) $plan->id,
            'source' => 'web_checkout',
        ];

        if ($plan->isLifetime() || $plan->isCreditPack()) {
            return $user->checkout([$plan->stripe_price_id => 1], [
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'locale' => $stripeLocale,
                'metadata' => $metadata,
                'allow_promotion_codes' => true,
            ]);
        }

        // Subscription Mode
        return $user->newSubscription($product->code, $plan->stripe_price_id)
            ->withMetadata($metadata) // Attaches to Subscription object
            ->checkout([
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'locale' => $stripeLocale,
                'metadata' => $metadata, // Attaches to Checkout Session object
                'allow_promotion_codes' => true,
            ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function checkoutReturnUrls(Product $product, ?string $locale): array
    {
        $localizedLocale = $locale === 'auto' ? null : $locale;
        $localePrefix = LocaleProfile::prefixFor($localizedLocale);
        $localePath = "{$localePrefix}/";

        return [
            url($localePath.'checkout/success?session_id={CHECKOUT_SESSION_ID}&product='.$product->code),
            url($localePath.'checkout/cancel?product='.$product->code),
        ];
    }

    /**
     * Fulfill a Checkout Session (Initial Purchase).
     * Official Entry Point for checkout.session.completed and, for delayed payment
     * methods, checkout.session.async_payment_succeeded.
     *
     * Returns false when the session cannot be fulfilled. Stripe API and database
     * errors are thrown so that the webhook job is retried.
     */
    public function fulfillCheckout(string $sessionId): bool
    {
        $session = $this->getStripeClient()->checkout->sessions->retrieve($sessionId);

        // A fully discounted Checkout completes with "no_payment_required".
        if (! in_array($session->payment_status, ['paid', 'no_payment_required'], true)) {
            Log::info('StripeService: Session not paid yet', ['session_id' => $sessionId]);

            return false;
        }

        $metadata = $session->metadata;
        $userId = $metadata['user_id'] ?? null;
        $planId = $metadata['plan_id'] ?? null;

        if (! $userId || ! $planId) {
            Log::error('StripeService: Missing metadata in session', ['session_id' => $sessionId]);

            return false;
        }

        $user = User::find($userId);
        $plan = Plan::find($planId);

        if (! $user || ! $plan) {
            Log::error('StripeService: User or Plan not found', ['user_id' => $userId, 'plan_id' => $planId]);

            return false;
        }

        $stripeSubscription = $session->mode === 'subscription' && $session->subscription
            ? $this->retrieveStripeSubscription((string) $session->subscription)
            : null;

        $isNewOrder = DB::transaction(function () use ($user, $plan, $session, $stripeSubscription): bool {
            $subscription = $stripeSubscription !== null
                ? $this->syncSubscriptionFromStripe($stripeSubscription, $user, $plan)
                : null;

            $order = Order::query()->firstOrCreate(
                [
                    'gateway_id' => $this->stripeGatewayId(),
                    'provider_order_id' => (string) $session->id,
                ],
                [
                    'user_id' => $user->id,
                    'plan_id' => $plan->id,
                    'subscription_id' => $subscription?->id,
                    'type' => OrderType::New,
                    'status' => OrderStatus::Paid,
                    'total' => $this->amountFromStripe($session->amount_total, $session->currency),
                    'currency' => strtoupper($session->currency),
                    'provider_invoice_id' => $session->invoice ?? null,
                    'provider_payment_id' => $session->payment_intent ?? null,
                    'paid_at' => now(),
                ],
            );

            if (! $order->wasRecentlyCreated) {
                return false;
            }

            if ($plan->isLifetime()) {
                $order->update(['subscription_id' => $this->createLifetimeSubscription($user, $plan, (string) $session->id)->id]);
            }

            $this->grantCreditsForOrder($order, $plan);
            $user->increment('auth_epoch');

            return true;
        });

        if ($isNewOrder) {
            try {
                Mail::to($user)->send(new SubscriptionActivatedMail($user, $plan));
            } catch (Exception $e) {
                Log::error('StripeService: Failed to send subscription activation email: '.$e->getMessage());
            }
        }

        return true;
    }

    /**
     * Handle Manual Refund from Stripe Dashboard (charge.refunded Webhook).
     *
     * @param  array  $charge  The Stripe Charge object
     */
    public function handleRefund(array $charge): bool
    {
        $paymentIntentId = $charge['payment_intent'] ?? null;
        $isFullRefund = (bool) ($charge['refunded'] ?? false);

        Log::info("StripeService: Processing refund for PI: {$paymentIntentId}", [
            'amount' => $charge['amount_refunded'] ?? 0,
            'is_full' => $isFullRefund,
        ]);

        if (! $paymentIntentId) {
            return false;
        }

        // 1. Find the local order
        $order = $this->findOrderForPaymentIntent((string) $paymentIntentId);

        if (! $order) {
            Log::warning("StripeService: Order not found for PI {$paymentIntentId} during refund.");

            return false;
        }

        $amountRefunded = $this->amountFromStripe($charge['amount_refunded'] ?? 0, $charge['currency'] ?? $order->currency);

        // The refunded amount of a charge only grows: a smaller one is an older event that arrived late.
        if ($amountRefunded < (float) $order->refunded_amount) {
            return true;
        }

        // 2. Stop future billing first: a failure here is thrown and the webhook job retries.
        $subscription = $isFullRefund && $order->subscription_id
            ? Subscription::find($order->subscription_id)
            : null;

        if ($subscription) {
            $this->cancelStripeSubscription($subscription);
        }

        return DB::transaction(function () use ($order, $subscription, $amountRefunded, $isFullRefund, $paymentIntentId) {
            // 3. Update Order Status
            $order->update([
                'status' => $isFullRefund ? OrderStatus::Refunded : OrderStatus::PartialRefund,
                'refunded_amount' => $amountRefunded,
                'refunded_at' => now(),
                'provider_payment_id' => $paymentIntentId,
            ]);

            if (! $isFullRefund) {
                return true;
            }

            // 4. A full refund withdraws what the order granted: unused credits and the subscription.
            CreditGrant::query()
                ->where('source_type', 'order')
                ->where('source_id', (string) $order->id)
                ->whereColumn('used', '<', 'quantity')
                ->update(['quantity' => DB::raw('used')]);

            if ($subscription) {
                $subscription->update([
                    'stripe_status' => Subscription::STATUS_CANCELLED,
                    'ends_at' => now(),
                ]);
                $subscription->user?->increment('auth_epoch');
                Log::info("StripeService: Cancelled subscription for User [{$order->user_id}] due to full refund.");
            }

            return true;
        });
    }

    /**
     * Handle subscription creation (Webhook).
     *
     * Events can arrive late or out of order, so creations and updates load the
     * current subscription from Stripe instead of using the event's snapshot.
     */
    public function handleSubscriptionCreated(array $stripeSubscription): void
    {
        Log::info('StripeService: Handling subscription created', ['subscription_id' => $stripeSubscription['id']]);

        $this->syncSubscriptionFromStripe($this->retrieveStripeSubscription($stripeSubscription['id']));
    }

    /**
     * Handle subscription update (Renewal/Change).
     */
    public function handleSubscriptionUpdated(array $stripeSubscription): void
    {
        Log::info('StripeService: Handling subscription updated', ['subscription_id' => $stripeSubscription['id']]);

        $subscription = $this->syncSubscriptionFromStripe($this->retrieveStripeSubscription($stripeSubscription['id']));

        $subscription?->user?->increment('auth_epoch');
    }

    /**
     * Handle invoice paid (Recurring payments).
     *
     * @param  array<string, mixed>  $stripeInvoice
     */
    public function handleInvoicePaid(array $stripeInvoice): void
    {
        Log::info('StripeService: Handling invoice paid', ['invoice_id' => $stripeInvoice['id']]);

        // Only handle subscription cycle/renewals (avoid duplicating initial checkout)
        if (($stripeInvoice['billing_reason'] ?? '') !== 'subscription_cycle') {
            Log::info('StripeService: Skipping non-renewal invoice', ['reason' => $stripeInvoice['billing_reason'] ?? null]);

            return;
        }

        $stripeSubscriptionId = $this->stripeInvoiceSubscriptionId($stripeInvoice);
        if (! $stripeSubscriptionId) {
            return;
        }

        $subscription = Subscription::where('stripe_id', $stripeSubscriptionId)->first();
        if (! $subscription) {
            Log::warning('StripeService: Subscription not found for renewal invoice', ['subscription_id' => $stripeSubscriptionId]);

            return;
        }

        DB::transaction(function () use ($subscription, $stripeInvoice) {
            $order = Order::query()->firstOrCreate(
                [
                    'gateway_id' => $this->stripeGatewayId(),
                    'provider_order_id' => (string) $stripeInvoice['id'],
                ],
                [
                    'user_id' => $subscription->user?->id,
                    'plan_id' => $subscription->plan?->id,
                    'subscription_id' => $subscription->id,
                    'type' => OrderType::Renewal,
                    'status' => OrderStatus::Paid,
                    'total' => $this->amountFromStripe($stripeInvoice['amount_paid'], $stripeInvoice['currency']),
                    'currency' => strtoupper($stripeInvoice['currency']),
                    'provider_invoice_id' => (string) $stripeInvoice['id'],
                    'provider_payment_id' => $stripeInvoice['payment_intent'] ?? null,
                    'paid_at' => now(),
                ],
            );

            if ($order->wasRecentlyCreated) {
                $subscription->user?->increment('auth_epoch');
            }
        });
    }

    /**
     * Handle subscription deletion (Webhook/Cancellation).
     */
    public function handleSubscriptionDeleted(array $stripeSubscription): void
    {
        Log::info('StripeService: Handling subscription deleted', ['subscription_id' => $stripeSubscription['id']]);

        $subscription = Subscription::where('stripe_id', $stripeSubscription['id'])->first();

        if ($subscription) {
            // Sync subscription status. A deleted Stripe subscription no longer grants access.
            $subscription->update([
                'ends_at' => $this->stripeTimestamp($stripeSubscription['ended_at'] ?? null) ?? now(),
                'current_period_ends_at' => $this->stripePeriodEnd($stripeSubscription) ?? $subscription->current_period_ends_at,
                'stripe_status' => $stripeSubscription['status'] ?? Subscription::STATUS_CANCELLED,
            ]);
            $subscription->user?->increment('auth_epoch');
        }
    }

    /**
     * Determine best Stripe locale.
     */
    protected function determineStripeLocale(?string $locale): string
    {
        $stripeSupported = [
            'ar', 'bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'he', 'hu',
            'id', 'it', 'ja', 'ko', 'lt', 'lv', 'ms', 'nb', 'nl', 'pl', 'pt', 'ro', 'ru',
            'sk', 'sl', 'sv', 'th', 'tr', 'vi', 'zh', 'zh-HK', 'zh-TW',
        ];
        // Official Stripe Supported Locales (as of 2026)
        // Simplified Chinese must be 'zh'
        $strictMap = [
            'zh_CN' => 'zh',
            'zh' => 'zh',
            'zh-CN' => 'zh',
            'zh-HK' => 'zh-HK',
            'zh-TW' => 'zh-TW',
            'es' => 'es',
            'de' => 'de',
            'en' => 'en',
            'en-US' => 'en',
        ];

        if (isset($strictMap[$locale])) {
            return $strictMap[$locale];
        }

        // Final fallback: check for base language (e.g., 'es-ES' -> 'es')
        $base = explode('-', str_replace('_', '-', $locale ?? LocaleProfile::default()))[0];
        if (isset($strictMap[$base])) {
            return $strictMap[$base];
        }

        return 'auto';
    }

    /**
     * Portal Session.
     */
    public function createPortalSession(User $user, string $returnUrl): BillingPortalSession
    {
        $options = [];
        if (config('services.stripe.portal_configuration')) {
            $options['configuration'] = config('services.stripe.portal_configuration');
        }

        return $user->redirectToBillingPortal($returnUrl, $options);
    }

    /**
     * Get Stripe Client instance.
     */
    protected function getStripeClient()
    {
        return Cashier::stripe();
    }

    private function amountFromStripe(int|float|null $amount, string $currency): float
    {
        $currency = strtoupper($currency);

        return ($amount ?? 0) / match (true) {
            in_array($currency, self::ZERO_DECIMAL_CURRENCIES, true) => 1,
            in_array($currency, self::THREE_DECIMAL_CURRENCIES, true) => 1000,
            default => 100,
        };
    }

    /**
     * Subscription payments are linked to an invoice, not to the Checkout Session.
     * A refund can also arrive before the event that creates its order, for example
     * while that event waits for a retry: the order is then created here first.
     */
    private function findOrderForPaymentIntent(string $paymentIntentId): ?Order
    {
        $order = Order::where('provider_payment_id', $paymentIntentId)->first();

        if ($order) {
            return $order;
        }

        $stripe = $this->getStripeClient();
        $invoiceId = $stripe->invoicePayments->all([
            'payment' => ['type' => 'payment_intent', 'payment_intent' => $paymentIntentId],
            'limit' => 1,
        ])->data[0]->invoice ?? null;

        if (! $invoiceId) {
            return $this->findOrderForCheckoutSession(['payment_intent' => $paymentIntentId]);
        }

        $order = $this->findOrderForInvoice((string) $invoiceId);

        if ($order) {
            return $order;
        }

        $invoice = $this->stripeObjectToArray($stripe->invoices->retrieve((string) $invoiceId));
        $subscriptionId = $this->stripeInvoiceSubscriptionId($invoice);

        if ($subscriptionId && ($invoice['billing_reason'] ?? null) === 'subscription_create') {
            return $this->findOrderForCheckoutSession(['subscription' => $subscriptionId]);
        }

        $this->handleInvoicePaid($invoice);

        return $this->findOrderForInvoice((string) $invoiceId);
    }

    private function findOrderForInvoice(string $invoiceId): ?Order
    {
        return Order::query()
            ->where('gateway_id', $this->stripeGatewayId())
            ->where(fn ($query) => $query
                ->where('provider_invoice_id', $invoiceId)
                ->orWhere('provider_order_id', $invoiceId))
            ->first();
    }

    /**
     * @param  array<string, string>  $filter
     */
    private function findOrderForCheckoutSession(array $filter): ?Order
    {
        $sessionId = $this->getStripeClient()->checkout->sessions->all($filter + ['limit' => 1])->data[0]->id ?? null;

        if (! $sessionId) {
            return null;
        }

        $query = Order::query()
            ->where('gateway_id', $this->stripeGatewayId())
            ->where('provider_order_id', $sessionId);

        if (! $query->exists()) {
            $this->fulfillCheckout($sessionId);
        }

        return $query->first();
    }

    /**
     * Stripe API 2025-03-31 and later moved the subscription ID below "parent".
     *
     * @param  array<string, mixed>  $invoice
     */
    private function stripeInvoiceSubscriptionId(array $invoice): ?string
    {
        return data_get($invoice, 'parent.subscription_details.subscription') ?? $invoice['subscription'] ?? null;
    }

    private function cancelStripeSubscription(Subscription $subscription): void
    {
        // Lifetime purchases have a local record only.
        if (! str_starts_with($subscription->stripe_id, 'sub_') || $subscription->stripe_status === Subscription::STATUS_CANCELLED) {
            return;
        }

        try {
            $this->getStripeClient()->subscriptions->cancel($subscription->stripe_id);
        } catch (InvalidRequestException $e) {
            // Already canceled in Stripe.
            if ($e->getStripeCode() !== ErrorObject::CODE_RESOURCE_MISSING) {
                throw $e;
            }
        }
    }

    /**
     * A lifetime purchase is a one-time payment without a Stripe subscription. The
     * local record is what license checks, the dashboard and refunds work with.
     */
    private function createLifetimeSubscription(User $user, Plan $plan, string $sessionId): Subscription
    {
        return Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => $plan->product->code,
            'stripe_id' => Subscription::LIFETIME_ID_PREFIX.$sessionId,
            'stripe_status' => Subscription::STATUS_ACTIVE,
            'stripe_price' => $plan->stripe_price_id,
            'quantity' => 1,
        ]);
    }

    private function stripeTimestamp(mixed $timestamp): ?Carbon
    {
        return is_numeric($timestamp) ? Carbon::createFromTimestamp((int) $timestamp) : null;
    }

    /**
     * Stripe API 2025-03-31 and later report the billing period on the subscription item.
     *
     * @param  array<string, mixed>  $payload
     */
    private function stripePeriodEnd(array $payload): ?Carbon
    {
        return $this->stripeTimestamp(
            data_get($payload, 'items.data.0.current_period_end') ?? $payload['current_period_end'] ?? null
        );
    }

    private function stripeGatewayId(): int
    {
        return PaymentGateway::where('code', PaymentGateway::STRIPE)->firstOrFail()->id;
    }

    private function grantCreditsForOrder(Order $order, Plan $plan): void
    {
        $credits = $plan->credits();
        if ($credits <= 0) {
            return;
        }

        $plan->loadMissing('product');

        CreditGrant::query()->firstOrCreate(
            [
                'source_type' => 'order',
                'source_id' => (string) $order->id,
                'product_code' => $plan->product->code ?? 'starter',
            ],
            [
                'user_id' => $order->user_id,
                'quantity' => $credits,
                'used' => 0,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function retrieveStripeSubscription(string $subscriptionId): array
    {
        $subscription = $this->getStripeClient()->subscriptions->retrieve($subscriptionId);

        return $this->stripeObjectToArray($subscription);
    }

    /**
     * @param  array<string, mixed>|object  $stripeSubscription
     */
    private function syncSubscriptionFromStripe(array|object $stripeSubscription, ?User $knownUser = null, ?Plan $knownPlan = null): ?Subscription
    {
        $payload = $this->stripeObjectToArray($stripeSubscription);
        $stripeId = $payload['id'] ?? null;

        if (! $stripeId) {
            return null;
        }

        $existingSubscription = Subscription::where('stripe_id', $stripeId)->with('user', 'plan')->first();
        $metadata = $this->stripeObjectToArray($payload['metadata'] ?? []);
        $existingUser = $existingSubscription?->user;
        $plan = $this->resolvePlanFromStripeSubscription($payload, $metadata, $knownPlan ?? $existingSubscription?->plan);
        $user = $knownUser
            ?? ($existingUser instanceof User ? $existingUser : null)
            ?? $this->resolveUserFromStripeSubscription($payload, $metadata);

        if (! $user || ! $plan) {
            Log::warning('StripeService: Cannot sync subscription without user or plan', [
                'subscription_id' => $stripeId,
                'user_id' => $metadata['user_id'] ?? null,
                'plan_id' => $metadata['plan_id'] ?? null,
            ]);

            return $existingSubscription;
        }

        $price = $this->stripeSubscriptionPrice($payload);
        $currentPeriodEndsAt = $this->stripePeriodEnd($payload);
        $status = (string) ($payload['status'] ?? Subscription::STATUS_ACTIVE);
        $endsAt = match (true) {
            $status === Subscription::STATUS_CANCELLED => $this->stripeTimestamp($payload['ended_at'] ?? null) ?? now(),
            isset($payload['cancel_at']) => $this->stripeTimestamp($payload['cancel_at']),
            (bool) ($payload['cancel_at_period_end'] ?? false) => $currentPeriodEndsAt,
            default => null,
        };

        return Subscription::updateOrCreate(
            ['stripe_id' => (string) $stripeId],
            [
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'type' => $plan->product->code,
                'stripe_status' => $status,
                'stripe_price' => $price['id'] ?? $plan->stripe_price_id,
                'quantity' => $price['quantity'] ?? 1,
                'trial_ends_at' => $this->stripeTimestamp($payload['trial_end'] ?? null),
                'current_period_ends_at' => $currentPeriodEndsAt,
                'ends_at' => $endsAt,
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     */
    private function resolveUserFromStripeSubscription(array $payload, array $metadata): ?User
    {
        if (! empty($metadata['user_id'])) {
            return User::find($metadata['user_id']);
        }

        if (! empty($payload['customer'])) {
            return User::where('stripe_id', (string) $payload['customer'])->first();
        }

        return null;
    }

    /**
     * The subscribed price decides the plan, because the metadata keeps the plan
     * from checkout after a plan change. The current plan only applies when no plan
     * uses that price anymore.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     */
    private function resolvePlanFromStripeSubscription(array $payload, array $metadata, ?Plan $currentPlan): ?Plan
    {
        $currentPlan ??= empty($metadata['plan_id']) ? null : Plan::find($metadata['plan_id']);
        $priceId = $this->stripeSubscriptionPrice($payload)['id'];

        if (! $priceId || $currentPlan?->stripe_price_id === $priceId) {
            return $currentPlan;
        }

        return Plan::where('stripe_price_id', $priceId)->orderByDesc('is_active')->first() ?? $currentPlan;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{id: string|null, quantity: int|null}
     */
    private function stripeSubscriptionPrice(array $payload): array
    {
        $items = $this->stripeObjectToArray($payload['items'] ?? []);
        $data = $items['data'] ?? [];
        $firstItem = is_array($data) ? ($data[0] ?? []) : [];
        $firstItem = $this->stripeObjectToArray($firstItem);
        $price = $this->stripeObjectToArray($firstItem['price'] ?? []);

        return [
            'id' => isset($price['id']) ? (string) $price['id'] : null,
            'quantity' => isset($firstItem['quantity']) ? (int) $firstItem['quantity'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stripeObjectToArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value) && method_exists($value, 'toArray')) {
            return $value->toArray();
        }

        if (is_object($value)) {
            return get_object_vars($value);
        }

        return [];
    }
}
