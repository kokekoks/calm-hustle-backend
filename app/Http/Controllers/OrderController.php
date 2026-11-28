<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    private function format(Order $order): array
    {
        $order->loadMissing('items', 'user');

        return [
            'order_id' => $order->order_id,
            'order_number' => $order->order_number,
            'user_id' => $order->user_id,
            'customer_name' => $order->user
                ? trim($order->user->first_name . ' ' . $order->user->last_name)
                : 'Unknown',
            'items' => $order->items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'name' => $item->product_name,
                'size' => $item->size,
                'price' => (float) $item->price,
                'quantity' => $item->quantity,
            ])->values(),
            'subtotal' => (float) $order->total,
            'shipping' => [
                'full_name' => $order->shipping_name,
                'phone' => $order->shipping_phone,
                'address' => $order->shipping_address,
                'city' => $order->shipping_city,
                'notes' => $order->notes,
            ],
            'payment_method' => $order->payment_method,
            'status' => $order->status,
            'created_at' => $order->created_at->toISOString(),
        ];
    }

    public function index(Request $request)
    {
        $query = Order::with('items', 'user')->latest();

        if ($request->user()->role !== 'admin') {
            $query->where('user_id', $request->user()->user_id);
        }

        return response()->json([
            'data' => $query->get()->map(fn ($order) => $this->format($order))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,product_id',
            'items.*.quantity' => 'required|integer|min:1|max:100',
            'items.*.size' => 'nullable|in:S,M,L,XL,2XL',
            'shipping.full_name' => 'required|string|max:255',
            'shipping.phone' => ['required', 'string', 'regex:/^[0-9+\-\s]{7,15}$/'],
            'shipping.address' => 'required|string|max:500',
            'shipping.city' => 'required|string|max:255',
            'shipping.notes' => 'nullable|string|max:1000',
            'payment_method' => 'required|in:Cash on Delivery,GCash',
        ]);

        $order = DB::transaction(function () use ($request, $validated) {
            $lines = collect($validated['items'])
                ->groupBy(fn ($item) => $item['product_id'] . '|' . ($item['size'] ?? ''))
                ->map(fn ($rows) => [
                    'product_id' => (int) $rows[0]['product_id'],
                    'size' => $rows[0]['size'] ?? null,
                    'quantity' => (int) $rows->sum('quantity'),
                ])
                ->values();

            $needed = $lines
                ->groupBy('product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'));

            $products = Product::whereIn('product_id', $needed->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy('product_id');

            foreach ($needed as $productId => $quantity) {
                $product = $products[(int) $productId];

                if ($product->stock < $quantity) {
                    throw ValidationException::withMessages([
                        'items' => ["{$product->name} only has {$product->stock} in stock."],
                    ]);
                }
            }

            $total = $lines->sum(
                fn ($line) => $products[$line['product_id']]->price * $line['quantity']
            );

            $order = Order::create([
                'order_number' => 'CH-' . now()->format('ymd') . '-' . strtoupper(Str::random(5)),
                'user_id' => $request->user()->user_id,
                'shipping_name' => $validated['shipping']['full_name'],
                'shipping_phone' => $validated['shipping']['phone'],
                'shipping_address' => $validated['shipping']['address'],
                'shipping_city' => $validated['shipping']['city'],
                'notes' => $validated['shipping']['notes'] ?? null,
                'payment_method' => $validated['payment_method'],
                'status' => 'Pending',
                'total' => $total,
            ]);

            foreach ($lines as $line) {
                $product = $products[$line['product_id']];

                OrderItem::create([
                    'order_id' => $order->order_id,
                    'product_id' => $product->product_id,
                    'product_name' => $product->name,
                    'size' => $line['size'],
                    'price' => $product->price,
                    'quantity' => $line['quantity'],
                ]);
            }

            foreach ($needed as $productId => $quantity) {
                $products[(int) $productId]->decrement('stock', $quantity);
            }

            return $order;
        });

        return response()->json(['data' => $this->format($order)], 201);
    }

    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:Pending,Shipped,Delivered,Cancelled',
        ]);

        $order = DB::transaction(function () use ($id, $validated) {
            $order = Order::with('items')->lockForUpdate()->findOrFail($id);

            if ($order->status === 'Cancelled' && $validated['status'] !== 'Cancelled') {
                throw ValidationException::withMessages([
                    'status' => ['A cancelled order cannot be reopened.'],
                ]);
            }

            if ($validated['status'] === 'Cancelled' && $order->status !== 'Cancelled') {
                foreach ($order->items as $item) {
                    if ($item->product_id) {
                        Product::where('product_id', $item->product_id)
                            ->increment('stock', $item->quantity);
                    }
                }
            }

            $order->update(['status' => $validated['status']]);

            return $order;
        });

          return response()->json(['data' => $this->format($order->fresh(['items', 'user']))]);
    }

    public function cancel(Request $request, $id)
    {
        $order = DB::transaction(function () use ($request, $id) {
            $order = Order::with('items')->lockForUpdate()->findOrFail($id);

            if ((int) $order->user_id !== (int) $request->user()->user_id) {
                abort(403, 'You can only cancel your own orders.');
            }

            if ($order->status !== 'Pending') {
                throw ValidationException::withMessages([
                    'status' => ['Only pending orders can be cancelled.'],
                ]);
            }

            foreach ($order->items as $item) {
                if ($item->product_id) {
                    Product::where('product_id', $item->product_id)
                        ->increment('stock', $item->quantity);
                }
            }

            $order->update(['status' => 'Cancelled']);

            return $order;
        });

        return response()->json(['data' => $this->format($order->fresh(['items', 'user']))]);
    }
}