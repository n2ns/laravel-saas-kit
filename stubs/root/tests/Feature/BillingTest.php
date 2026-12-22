<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Jobs\StripeWebhooks\HandleStripeWebhookJob;
use App\Models\CreditGrant;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\StripeService;
use Database\Seeders\ReferenceDataSeeder;
use Filament\Actions\DeleteAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Spatie\WebhookClient\Models\WebhookCall;
use Stripe\Checkout\Session;
use Stripe\Collection;
use Stripe\Invoice;
use Stripe\Service\Checkout\SessionService;
use Stripe\Service\InvoicePaymentService;
use Stripe\Service\InvoiceService;
use Stripe\Service\SubscriptionService;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MockInterface $sessions;

    private MockInterface $stripeSubscriptions;

    private MockInterface $invoicePayments;

    private MockInterface $invoices;

    /** @var array<string, mixed> The subscription as Stripe currently reports it. */
    private array $currentSubscription = [];

    private StripeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(ReferenceDataSeeder::class);
        $this->user = User::factory()->create();

        $this->sessions = Mockery::mock(SessionService::class);
        $this->stripeSubscriptions = Mockery::mock(SubscriptionService::class);
        $this->invoicePayments = Mockery::mock(InvoicePaymentService::class);

        $this->invoices = Mockery::mock(InvoiceService::class);
        $this->stripeSubscriptions->shouldReceive('retrieve')->with('sub_test')
            ->andReturnUsing(fn (): StripeSubscription => StripeSubscription::constructFrom($this->currentSubscription));

        $client = (object) [
            'checkout' => (object) ['sessions' => $this->sessions],
            'subscriptions' => $this->stripeSubscriptions,
            'invoicePayments' => $this->invoicePayments,
            'invoices' => $this->invoices,
        ];

        $this->service = new class($client) extends StripeService
        {
            public function __construct(private readonly object $client) {}

            protected function getStripeClient()
            {
                return $this->client;
            }
        };
        $this->app->instance(StripeService::class, $this->service);
    }

    public function test_cancel_at_period_end_keeps_access_until_the_period_ends(): void
    {
        $plan = $this->plan();
        $periodEnd = now()->addDays(20)->startOfSecond();

        $this->webhook('customer.subscription.created', $this->subscriptionPayload($plan, $periodEnd->timestamp));
        $this->webhook('customer.subscription.updated', $this->subscriptionPayload($plan, $periodEnd->timestamp, ['cancel_at_period_end' => true]));

        $subscription = Subscription::sole();
        $this->assertTrue($periodEnd->equalTo($subscription->current_period_ends_at));
        $this->assertTrue($periodEnd->equalTo($subscription->ends_at));

        $this->travelTo($periodEnd->copy()->subMinute());
        $this->assertTrue($this->user->hasActiveSubscription('starter'));

        $this->travelTo($periodEnd->copy()->addMinute());
        $this->assertFalse($this->user->hasActiveSubscription('starter'));
    }

    public function test_deleted_subscription_ends_access_now(): void
    {
        $plan = $this->plan();
        $payload = $this->subscriptionPayload($plan, now()->addDays(20)->timestamp);

        $this->webhook('customer.subscription.created', $payload);
        $this->webhook('customer.subscription.deleted', ['status' => 'canceled', 'ended_at' => now()->timestamp] + $payload);

        $this->assertFalse($this->user->hasActiveSubscription('starter'));
        $this->assertTrue(Subscription::sole()->ends_at->lessThanOrEqualTo(now()));
    }

    public function test_plan_change_follows_the_subscribed_price(): void
    {
        $oldPlan = $this->plan();
        $newPlan = $this->plan(['tier' => Plan::TIER_ENTERPRISE]);

        $this->webhook('customer.subscription.created', $this->subscriptionPayload($oldPlan));
        $payload = $this->subscriptionPayload($oldPlan);
        $payload['items']['data'][0]['price']['id'] = $newPlan->stripe_price_id;
        $this->webhook('customer.subscription.updated', $payload);

        $this->assertSame($newPlan->id, Subscription::sole()->plan_id);
    }

    public function test_plan_is_kept_when_its_price_was_replaced(): void
    {
        $plan = $this->plan();
        $this->webhook('customer.subscription.created', $this->subscriptionPayload($plan));
        $payload = $this->subscriptionPayload($plan);
        $plan->update(['stripe_price_id' => 'price_replacement']);

        $this->webhook('customer.subscription.updated', $payload);

        $this->assertSame($plan->id, Subscription::sole()->plan_id);
    }

    public function test_renewal_invoice_creates_one_order(): void
    {
        $this->webhook('customer.subscription.created', $this->subscriptionPayload($this->plan()));
        $invoice = [
            'id' => 'in_renewal',
            'billing_reason' => 'subscription_cycle',
            'amount_paid' => 2900,
            'currency' => 'usd',
            'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => 'sub_test']],
        ];

        $this->webhook('invoice.payment_succeeded', $invoice);
        $this->webhook('invoice.payment_succeeded', $invoice);

        $order = Order::sole();
        $this->assertSame(OrderType::Renewal, $order->type);
        $this->assertSame('29.00', $order->total);
        $this->assertSame(Subscription::sole()->id, $order->subscription_id);
    }

    public function test_renewal_invoice_from_an_older_api_version_creates_an_order(): void
    {
        $this->webhook('customer.subscription.created', $this->subscriptionPayload($this->plan()));

        $this->webhook('invoice.payment_succeeded', [
            'id' => 'in_old',
            'billing_reason' => 'subscription_cycle',
            'amount_paid' => 2900,
            'currency' => 'usd',
            'subscription' => 'sub_test',
            'payment_intent' => 'pi_old',
        ]);

        $this->assertSame('pi_old', Order::sole()->provider_payment_id);
    }

    public function test_checkout_webhook_fails_for_retry_when_stripe_is_unavailable(): void
    {
        $this->sessions->shouldReceive('retrieve')->andThrow(new RuntimeException('Stripe is unavailable'));

        $this->expectExceptionMessage('Stripe is unavailable');

        $this->webhook('checkout.session.completed', ['id' => 'cs_test']);
    }

    public function test_fully_discounted_checkout_is_fulfilled(): void
    {
        $plan = $this->plan(['billing_cycle' => Plan::BILLING_ONE_TIME, 'tier' => Plan::TIER_ADDON, 'features' => ['credits' => 10]]);

        $this->checkout($plan, ['payment_status' => 'no_payment_required', 'amount_total' => 0, 'payment_intent' => null]);

        $this->assertSame('0.00', Order::sole()->total);
        $this->assertSame(10, CreditGrant::sole()->remaining());
    }

    public function test_unpaid_checkout_is_not_fulfilled(): void
    {
        $this->checkout($this->plan(), ['payment_status' => 'unpaid']);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_delayed_payment_is_fulfilled_when_it_succeeds(): void
    {
        $plan = $this->plan(['billing_cycle' => Plan::BILLING_LIFETIME]);
        $paymentStatus = 'unpaid';
        $this->sessions->shouldReceive('retrieve')->with('cs_delayed')->andReturnUsing(
            function () use ($plan, &$paymentStatus): Session {
                return Session::constructFrom([
                    'id' => 'cs_delayed',
                    'mode' => 'payment',
                    'payment_status' => $paymentStatus,
                    'payment_intent' => 'pi_delayed',
                    'amount_total' => 2900,
                    'currency' => 'eur',
                    'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $plan->id],
                ]);
            }
        );

        $this->webhook('checkout.session.completed', ['id' => 'cs_delayed']);
        $this->assertDatabaseCount('orders', 0);

        $paymentStatus = 'paid';
        $this->webhook('checkout.session.async_payment_succeeded', ['id' => 'cs_delayed']);

        $this->assertDatabaseCount('orders', 1);
        $this->assertTrue($this->user->hasActiveSubscription('starter'));
    }

    public function test_lifetime_purchase_grants_access_once_and_a_refund_withdraws_it(): void
    {
        $plan = $this->plan(['billing_cycle' => Plan::BILLING_LIFETIME]);

        $this->checkout($plan);
        $this->checkout($plan);

        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('orders', 1);
        $this->assertTrue($this->user->hasActiveSubscription('starter'));
        $this->assertSame('lifetime', $this->user->getPlan());
        $this->actingAs($this->user)->get('/dashboard')->assertOk()->assertSee('Lifetime');

        $this->stripeSubscriptions->shouldNotReceive('cancel');
        $this->refund('pi_test');
        $this->checkout($plan);

        $this->assertFalse($this->user->hasActiveSubscription('starter'));
        $this->assertSame('free', $this->user->getPlan());
    }

    public function test_full_refund_withdraws_unused_credits(): void
    {
        $this->checkout($this->plan(['billing_cycle' => Plan::BILLING_ONE_TIME, 'tier' => Plan::TIER_ADDON, 'features' => ['credits' => 10]]));
        CreditGrant::sole()->update(['used' => 3]);

        $this->refund('pi_test', ['refunded' => false, 'amount_refunded' => 500]);
        $this->assertSame(7, CreditGrant::sole()->remaining());
        $this->assertSame(OrderStatus::PartialRefund, Order::sole()->status);

        $this->refund('pi_test');
        $this->assertSame(0, CreditGrant::sole()->remaining());
        $this->assertSame(3, CreditGrant::sole()->used);
        $this->assertSame(OrderStatus::Refunded, Order::sole()->status);
    }

    public function test_full_refund_of_a_subscription_payment_cancels_it_in_stripe(): void
    {
        $plan = $this->plan();
        $this->currentSubscription = $this->subscriptionPayload($plan);
        $this->checkout($plan, ['mode' => 'subscription', 'subscription' => 'sub_test', 'invoice' => 'in_first', 'payment_intent' => null]);
        $this->assertTrue($this->user->hasActiveSubscription('starter'));

        $this->linkPaymentToInvoice('pi_invoice', 'in_first');
        $this->stripeSubscriptions->shouldReceive('cancel')->once()->with('sub_test');

        $this->refund('pi_invoice');

        $this->assertSame(OrderStatus::Refunded, Order::sole()->status);
        $this->assertFalse($this->user->hasActiveSubscription('starter'));
    }

    public function test_refund_is_retried_when_the_stripe_cancellation_fails(): void
    {
        $plan = $this->plan();
        $this->webhook('customer.subscription.created', $this->subscriptionPayload($plan));
        $order = Order::factory()->create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'subscription_id' => Subscription::sole()->id,
            'provider_payment_id' => 'pi_test',
        ]);
        $this->stripeSubscriptions->shouldReceive('cancel')->andThrow(new RuntimeException('Stripe is unavailable'));

        try {
            $this->refund('pi_test');
            $this->fail('The webhook job must fail so that it is retried.');
        } catch (RuntimeException) {
            $this->assertSame(OrderStatus::Paid, $order->refresh()->status);
        }
    }

    public function test_late_subscription_events_do_not_restore_an_older_state(): void
    {
        $payload = $this->subscriptionPayload($this->plan());

        $this->webhook('customer.subscription.updated', $payload);
        $this->deliver('customer.subscription.created', ['status' => 'incomplete'] + $payload);
        $this->assertTrue($this->user->hasActiveSubscription('starter'));

        $canceled = ['status' => 'canceled', 'ended_at' => now()->timestamp] + $payload;
        $this->currentSubscription = $canceled;
        $this->deliver('customer.subscription.deleted', $canceled);
        $this->deliver('customer.subscription.updated', $payload);
        $this->assertFalse($this->user->hasActiveSubscription('starter'));
    }

    public function test_checkout_fails_for_retry_when_the_order_cannot_be_stored(): void
    {
        PaymentGateway::query()->delete();

        $this->expectException(ModelNotFoundException::class);

        $this->checkout($this->plan(['billing_cycle' => Plan::BILLING_LIFETIME]));
    }

    public function test_refund_that_arrives_before_the_checkout_event_is_applied(): void
    {
        $plan = $this->plan(['billing_cycle' => Plan::BILLING_LIFETIME]);
        $this->stubSession($plan);
        $this->linkPaymentToInvoice('pi_test', null);
        $this->sessions->shouldReceive('all')->with(['payment_intent' => 'pi_test', 'limit' => 1])
            ->andReturn(Collection::constructFrom(['data' => [['id' => 'cs_test']]]));

        $this->refund('pi_test');
        $this->checkout($plan);

        $this->assertSame(OrderStatus::Refunded, Order::sole()->status);
        $this->assertFalse($this->user->hasActiveSubscription('starter'));
    }

    public function test_refund_finds_a_first_subscription_order_stored_without_its_invoice(): void
    {
        $plan = $this->plan();
        $this->currentSubscription = $this->subscriptionPayload($plan);
        $this->checkout($plan, ['mode' => 'subscription', 'subscription' => 'sub_test', 'payment_intent' => null]);

        $this->linkPaymentToInvoice('pi_invoice', 'in_first');
        $this->invoices->shouldReceive('retrieve')->with('in_first')->andReturn(Invoice::constructFrom([
            'id' => 'in_first',
            'billing_reason' => 'subscription_create',
            'parent' => ['subscription_details' => ['subscription' => 'sub_test']],
        ]));
        $this->sessions->shouldReceive('all')->with(['subscription' => 'sub_test', 'limit' => 1])
            ->andReturn(Collection::constructFrom(['data' => [['id' => 'cs_test']]]));
        $this->stripeSubscriptions->shouldReceive('cancel')->once()->with('sub_test');

        $this->refund('pi_invoice');

        $this->assertSame(OrderStatus::Refunded, Order::sole()->status);
    }

    public function test_late_partial_refund_does_not_replace_a_full_refund(): void
    {
        $this->checkout($this->plan(['billing_cycle' => Plan::BILLING_ONE_TIME]));

        $this->refund('pi_test');
        $this->refund('pi_test', ['refunded' => false, 'amount_refunded' => 500]);

        $this->assertSame(OrderStatus::Refunded, Order::sole()->status);
        $this->assertSame('29.00', Order::sole()->refunded_amount);
    }

    public function test_lifetime_plan_with_credits_grants_both(): void
    {
        $this->checkout($this->plan(['billing_cycle' => Plan::BILLING_LIFETIME, 'features' => ['credits' => 100]]));

        $this->assertTrue($this->user->hasActiveSubscription('starter'));
        $this->assertSame(100, CreditGrant::sole()->remaining());
    }

    public function test_migration_gives_earlier_lifetime_buyers_their_subscription(): void
    {
        $plan = $this->plan(['billing_cycle' => Plan::BILLING_LIFETIME]);
        $order = fn (OrderStatus $status, string $session): Order => Order::factory()->create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'gateway_id' => PaymentGateway::findByCode(PaymentGateway::STRIPE)->id,
            'subscription_id' => null,
            'provider_order_id' => $session,
            'status' => $status,
        ]);
        $paid = $order(OrderStatus::Paid, 'cs_paid');
        $refunded = $order(OrderStatus::Refunded, 'cs_refunded');
        $migration = require database_path('migrations/2026_12_23_000003_create_subscriptions_for_lifetime_orders.php');

        $migration->up();
        $migration->up();

        $subscription = Subscription::sole();
        $this->assertSame('lifetime_cs_paid', $subscription->stripe_id);
        $this->assertSame($subscription->id, $paid->refresh()->subscription_id);
        $this->assertNull($refunded->refresh()->subscription_id);
        $this->assertTrue($this->user->hasActiveSubscription('starter'));
    }

    public function test_amounts_follow_the_minor_unit_of_the_currency(): void
    {
        $plan = $this->plan(['billing_cycle' => Plan::BILLING_ONE_TIME]);

        foreach (['usd' => '30.00', 'jpy' => '3000.00', 'ugx' => '30.00', 'kwd' => '3.00'] as $currency => $total) {
            $this->checkout($plan, ['id' => "cs_{$currency}", 'currency' => $currency, 'amount_total' => 3000]);

            $this->assertSame($total, Order::where('provider_order_id', "cs_{$currency}")->value('total'), $currency);
        }
    }

    public function test_orders_survive_the_deletion_of_their_user_and_plan(): void
    {
        $plan = $this->plan(['billing_cycle' => Plan::BILLING_ONE_TIME]);
        $this->checkout($plan);

        $plan->delete();
        $this->user->delete();

        $order = Order::sole();
        $this->assertNull($order->user_id);
        $this->assertNull($order->plan_id);
    }

    public function test_payment_gateway_with_orders_cannot_be_deleted(): void
    {
        $this->checkout($this->plan(['billing_cycle' => Plan::BILLING_ONE_TIME]));
        $gateway = PaymentGateway::findByCode(PaymentGateway::STRIPE);
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->callAction(DeleteAction::class)
            ->assertNotified('Payment gateways with orders cannot be deleted. Deactivate them instead.');

        $this->assertModelExists($gateway);
        $this->assertDatabaseCount('orders', 1);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function plan(array $attributes = []): Plan
    {
        return Plan::factory()->create($attributes + [
            'product_id' => Product::findByCode('starter')->id,
            'tier' => Plan::TIER_PRO,
            'billing_cycle' => Plan::BILLING_MONTHLY,
            'stripe_price_id' => 'price_'.fake()->unique()->uuid(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function subscriptionPayload(Plan $plan, ?int $periodEnd = null, array $overrides = []): array
    {
        return $overrides + [
            'id' => 'sub_test',
            'object' => 'subscription',
            'status' => 'active',
            'customer' => 'cus_test',
            'cancel_at_period_end' => false,
            'cancel_at' => null,
            'ended_at' => null,
            'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $plan->id],
            'items' => ['object' => 'list', 'data' => [[
                'id' => 'si_test',
                'quantity' => 1,
                'current_period_end' => $periodEnd ?? now()->addMonth()->timestamp,
                'price' => ['id' => $plan->stripe_price_id],
            ]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function checkout(Plan $plan, array $overrides = []): void
    {
        $this->webhook('checkout.session.completed', ['id' => $this->stubSession($plan, $overrides)]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function stubSession(Plan $plan, array $overrides = []): string
    {
        $session = $overrides + [
            'id' => 'cs_test',
            'object' => 'checkout.session',
            'mode' => 'payment',
            'payment_status' => 'paid',
            'subscription' => null,
            'invoice' => null,
            'payment_intent' => 'pi_test',
            'amount_total' => 2900,
            'currency' => 'usd',
            'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $plan->id],
        ];
        $this->sessions->shouldReceive('retrieve')->with($session['id'])->andReturn(Session::constructFrom($session));

        return $session['id'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function refund(string $paymentIntent, array $overrides = []): void
    {
        $this->webhook('charge.refunded', $overrides + [
            'id' => 'ch_test',
            'payment_intent' => $paymentIntent,
            'refunded' => true,
            'amount_refunded' => 2900,
            'currency' => 'usd',
        ]);
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function webhook(string $type, array $object): void
    {
        if (in_array($type, ['customer.subscription.created', 'customer.subscription.updated'], true)) {
            $this->currentSubscription = $object;
        }

        $this->deliver($type, $object);
    }

    private function linkPaymentToInvoice(string $paymentIntent, ?string $invoice): void
    {
        $this->invoicePayments->shouldReceive('all')
            ->with(Mockery::on(fn (array $params): bool => $params['payment']['payment_intent'] === $paymentIntent))
            ->andReturn(Collection::constructFrom(['data' => $invoice === null ? [] : [['id' => 'inpay_test', 'invoice' => $invoice]]]));
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function deliver(string $type, array $object): void
    {
        $call = WebhookCall::create([
            'name' => 'stripe',
            'url' => 'https://example.test/stripe/webhook',
            'payload' => ['id' => 'evt_'.uniqid(), 'type' => $type, 'data' => ['object' => $object]],
        ]);

        (new HandleStripeWebhookJob($call))->handle($this->service);
    }
}
