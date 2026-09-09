<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Tests\Fixtures;

use Carbon\CarbonImmutable;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Category;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Customer;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Order;
use Prolaxu\IntentQL\Tests\Fixtures\Models\OrderItem;
use Prolaxu\IntentQL\Tests\Fixtures\Models\OrderStage;
use Prolaxu\IntentQL\Tests\Fixtures\Models\Product;
use Prolaxu\IntentQL\Tests\Fixtures\Models\User;

trait SeedsTestData
{
    protected function seedTestData(): void
    {
        $now = CarbonImmutable::now();

        $alice = User::create(['name' => 'Alice', 'email' => 'alice@example.test', 'password' => 'x']);
        $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.test', 'password' => 'x']);

        $ram = Customer::create(['name' => 'Ram', 'email' => 'ram@example.test', 'country' => 'Nepal', 'city' => 'Kathmandu']);
        $sita = Customer::create(['name' => 'Sita', 'email' => 'sita@example.test', 'country' => 'Nepal', 'city' => 'Pokhara']);
        $john = Customer::create(['name' => 'John', 'email' => 'john@example.test', 'country' => 'India', 'city' => 'Delhi']);

        $category = Category::create(['name' => 'Hardware']);
        $keyboard = Product::create(['category_id' => $category->id, 'name' => 'Keyboard', 'sku' => 'KB-1', 'price' => 120]);
        $monitor = Product::create(['category_id' => $category->id, 'name' => 'Monitor', 'sku' => 'MN-1', 'price' => 400]);

        $orders = [
            [$ram, $alice, 'completed', 8000, $now->startOfMonth()->addDay()],
            [$ram, $alice, 'completed', 6500, $now->startOfMonth()->addDays(2)],
            [$ram, $bob, 'pending', 9000, $now->startOfMonth()->addDays(3)],
            [$sita, $alice, 'completed', 3000, $now->startOfMonth()->addDays(4)],
            [$sita, $bob, 'completed', 12000, $now->startOfMonth()->addDays(5)],
            [$john, $bob, 'cancelled', 500, $now->subMonthNoOverflow()],
        ];

        foreach ($orders as [$customer, $agent, $status, $total, $placedAt]) {
            $order = Order::create([
                'customer_id' => $customer->id,
                'agent_id' => $agent->id,
                'status' => $status,
                'total' => $total,
                'internal_cost' => $total * 0.4,
                'priority' => $total > 8000,
                'stage' => $status === 'completed' ? OrderStage::COMPLETED : OrderStage::DRAFT,
                'placed_at' => $placedAt,
            ]);

            $order->forceFill(['created_at' => $placedAt, 'updated_at' => $placedAt])->save();

            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $total > 5000 ? $monitor->id : $keyboard->id,
                'quantity' => 2,
                'unit_price' => $total / 2,
            ]);
        }
    }
}
