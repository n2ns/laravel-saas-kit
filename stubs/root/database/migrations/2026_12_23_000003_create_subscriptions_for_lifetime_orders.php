<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lifetime purchases made before the local lifetime subscription existed get
 * the same record that new purchases get.
 */
return new class extends Migration
{
    public function up(): void
    {
        $orders = DB::table('orders')
            ->join('payment_gateways', 'payment_gateways.id', '=', 'orders.gateway_id')
            ->join('plans', 'plans.id', '=', 'orders.plan_id')
            ->join('products', 'products.id', '=', 'plans.product_id')
            ->where('payment_gateways.code', 'stripe')
            ->where('plans.billing_cycle', 'lifetime')
            ->whereIn('orders.status', ['paid', 'partial_refund'])
            ->whereNull('orders.subscription_id')
            ->whereNotNull('orders.user_id')
            ->whereNotNull('orders.provider_order_id')
            ->select('orders.id as order_id', 'orders.user_id', 'orders.plan_id', 'orders.provider_order_id', 'orders.created_at', 'plans.stripe_price_id', 'products.code')
            ->lazyById(200, 'orders.id', 'order_id');

        foreach ($orders as $order) {
            DB::transaction(function () use ($order): void {
                $subscriptionId = DB::table('subscriptions')->insertGetId([
                    'user_id' => $order->user_id,
                    'plan_id' => $order->plan_id,
                    'type' => $order->code,
                    'stripe_id' => 'lifetime_'.$order->provider_order_id,
                    'stripe_status' => 'active',
                    'stripe_price' => $order->stripe_price_id,
                    'quantity' => 1,
                    'created_at' => $order->created_at,
                    'updated_at' => now(),
                ]);

                DB::table('orders')->where('id', $order->order_id)->update(['subscription_id' => $subscriptionId]);
                DB::table('users')->where('id', $order->user_id)->increment('auth_epoch');
            });
        }
    }

    /**
     * The records stay: they cannot be told apart from those of new purchases.
     */
    public function down(): void {}
};
