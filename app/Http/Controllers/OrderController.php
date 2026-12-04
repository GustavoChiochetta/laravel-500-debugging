<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Support\Facades\Http;

/**
 * GET /api/orders?page=N
 *
 * This controller contains 3 bugs ON PURPOSE (see README.md).
 */
class OrderController extends Controller
{
    public function index()
    {
        $orders = Order::orderBy('id')->paginate(20);

        // Exchange rate USD -> EUR from an external service.
        $rate = Http::get(config('services.rates.url'))->json()['rate'];

        $data = $orders->map(fn (Order $order) => [
            'id' => $order->id,
            'customer' => $order->customer->name,
            'customer_order_count' => $order->customer->orders()->count(),
            'total_usd' => (float) $order->total,
            'total_eur' => round($order->total * $rate, 2),
        ]);

        return [
            'data' => $data,
            'page' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
        ];
    }
}
