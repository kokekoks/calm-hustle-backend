<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    private function format(Review $review): array
    {
        $first = $review->user?->first_name ?? 'Customer';
        $last = $review->user?->last_name ?? '';
        $initial = $last !== '' ? ' ' . mb_substr($last, 0, 1) . '.' : '';

        return [
            'review_id' => $review->review_id,
            'product_id' => $review->product_id,
            'user_id' => $review->user_id,
            'reviewer' => $first . $initial,
            'rating' => (int) $review->rating,
            'comment' => $review->comment,
            'created_at' => $review->created_at,
        ];
    }

    private function hasPurchased($user, Product $product): bool
    {
        return Order::where('user_id', $user->user_id)
            ->where('status', '!=', 'Cancelled')
            ->whereHas('items', fn ($query) => $query->where('product_id', $product->product_id))
            ->exists();
    }

    public function index(Request $request, $id)
    {
        $product = Product::findOrFail($id);
        $user = $request->user('sanctum');

        $reviews = Review::with('user')
            ->where('product_id', $product->product_id)
            ->latest()
            ->get();

        $own = $user ? $reviews->firstWhere('user_id', $user->user_id) : null;

        return response()->json([
            'data' => $reviews->map(fn ($review) => $this->format($review))->values(),
            'summary' => [
                'average' => round((float) $reviews->avg('rating'), 1),
                'count' => $reviews->count(),
            ],
            'can_review' => (bool) ($user && $user->role !== 'admin' && $this->hasPurchased($user, $product)),
            'my_review' => $own ? $this->format($own) : null,
        ]);
    }

    public function store(Request $request, $id)
    {
        $product = Product::findOrFail($id);
        $user = $request->user();

        if ($user->role === 'admin') {
            abort(403, 'Administrators cannot write reviews.');
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        if (! $this->hasPurchased($user, $product)) {
            abort(403, 'Only customers who bought this product can review it.');
        }

        $review = Review::updateOrCreate(
            ['product_id' => $product->product_id, 'user_id' => $user->user_id],
            [
                'rating' => $validated['rating'],
                'comment' => isset($validated['comment']) ? trim($validated['comment']) : null,
            ]
        );

        return response()->json(['data' => $this->format($review->load('user'))], 201);
    }

    public function destroy(Request $request, $id)
    {
        $review = Review::findOrFail($id);
        $user = $request->user();

        if ($user->role !== 'admin' && $review->user_id !== $user->user_id) {
            abort(403, 'You can only delete your own review.');
        }

        $review->delete();

        return response()->json(['message' => 'Review deleted successfully.']);
    }

    public function summaries()
    {
        $rows = Review::selectRaw('product_id, AVG(rating) as average, COUNT(*) as total')
            ->groupBy('product_id')
            ->get();

        $data = [];
        foreach ($rows as $row) {
            $data[$row->product_id] = [
                'average' => round((float) $row->average, 1),
                'count' => (int) $row->total,
            ];
        }

        return response()->json(['data' => (object) $data]);
    }
}