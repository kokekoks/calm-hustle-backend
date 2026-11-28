<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Http\Resources\ProductResource;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    private const MAX_IMAGES = 5;

    private function deleteLocalImage(?string $url): void
    {
        if ($url && str_contains($url, '/storage/products/')) {
            Storage::disk('public')->delete('products/' . basename(parse_url($url, PHP_URL_PATH)));
        }
    }

    private function storeImages(Product $product, array $files, array $urls, int $startOrder): void
    {
        $order = $startOrder;

        foreach ($files as $file) {
            $path = $file->store('products', 'public');
            $product->images()->create([
                'url' => asset('storage/' . $path),
                'sort_order' => $order++,
            ]);
        }

        foreach ($urls as $url) {
            $product->images()->create([
                'url' => $url,
                'sort_order' => $order++,
            ]);
        }
    }

    private function refreshCover(Product $product): void
    {
        $first = $product->images()->first();
        if ($first) {
            $product->update(['image' => $first->url]);
        }
    }

    public function index()
    {
        return ProductResource::collection(Product::with(['category', 'images'])->get());
    }

    public function store(Request $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['message' => 'Unauthorized. Admin access required.'], 403);
        }

        $validated = $request->validate([
            'category_id' => 'required|exists:categories,category_id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'price' => 'required|numeric',
            'stock' => 'required|integer',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'image_url' => 'nullable|string|max:2048',
            'images' => 'nullable|array|max:' . self::MAX_IMAGES,
            'images.*' => 'image|mimes:jpg,jpeg,png,webp|max:2048',
            'image_urls' => 'nullable|array|max:' . self::MAX_IMAGES,
            'image_urls.*' => 'url|max:2048',
        ]);

        $files = $request->file('images', []);
        $urls = $validated['image_urls'] ?? [];

        if (count($files) + count($urls) > self::MAX_IMAGES) {
            throw ValidationException::withMessages([
                'images' => ['A product can have at most ' . self::MAX_IMAGES . ' images.'],
            ]);
        }

        $data = Arr::except($validated, ['image', 'image_url', 'images', 'image_urls']);

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('products', 'public');
            $data['image'] = asset('storage/' . $path);
        } else {
            $data['image'] = $validated['image_url'] ?? null;
        }

        $product = Product::create($data);

        if (! empty($files) || ! empty($urls)) {
            $this->storeImages($product, $files, $urls, 0);
            $this->refreshCover($product);
        }

        return new ProductResource($product->load(['category', 'images']));
    }

    public function show($id)
    {
        $product = Product::with(['category', 'images'])->findOrFail($id);
        return new ProductResource($product);
    }

    public function update(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['message' => 'Unauthorized. Admin access required.'], 403);
        }

        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'category_id' => 'sometimes|required|exists:categories,category_id',
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'price' => 'sometimes|required|numeric',
            'stock' => 'sometimes|required|integer',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'image_url' => 'nullable|string|max:2048',
            'images' => 'nullable|array|max:' . self::MAX_IMAGES,
            'images.*' => 'image|mimes:jpg,jpeg,png,webp|max:2048',
            'image_urls' => 'nullable|array|max:' . self::MAX_IMAGES,
            'image_urls.*' => 'url|max:2048',
            'remove_image_ids' => 'nullable|array',
            'remove_image_ids.*' => 'integer',
        ]);

        $newFiles = $request->file('images', []);
        $newUrls = $validated['image_urls'] ?? [];
        $removeIds = $validated['remove_image_ids'] ?? [];
        $existing = $product->images()->get();
        $removing = $existing->whereIn('image_id', $removeIds);

        $total = ($existing->count() - $removing->count()) + count($newFiles) + count($newUrls);
        if ($total > self::MAX_IMAGES) {
            throw ValidationException::withMessages([
                'images' => ['A product can have at most ' . self::MAX_IMAGES . ' images.'],
            ]);
        }

        $data = Arr::except($validated, ['image', 'image_url', 'images', 'image_urls', 'remove_image_ids']);

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('products', 'public');
            $this->deleteLocalImage($product->image);
            $data['image'] = asset('storage/' . $path);
        } elseif ($request->has('image_url')) {
            $newUrl = $validated['image_url'] ?? null;
            if ($newUrl !== $product->image) {
                $this->deleteLocalImage($product->image);
            }
            $data['image'] = $newUrl;
        }

        $product->update($data);

        foreach ($removing as $image) {
            $this->deleteLocalImage($image->url);
            if ($product->image === $image->url) {
                $product->update(['image' => null]);
            }
            $image->delete();
        }

        if (! empty($newFiles) || ! empty($newUrls)) {
            $nextOrder = ((int) ($product->images()->max('sort_order') ?? -1)) + 1;
            $this->storeImages($product, $newFiles, $newUrls, $nextOrder);
        }

        $this->refreshCover($product);

        return new ProductResource($product->load(['category', 'images']));
    }

    public function destroy(Request $request, $id)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['message' => 'Unauthorized. Admin access required.'], 403);
        }

        $product = Product::findOrFail($id);

        foreach ($product->images as $image) {
            $this->deleteLocalImage($image->url);
        }
        $this->deleteLocalImage($product->image);

        $product->delete();

        return response()->json(['message' => 'Product deleted successfully']);
    }
}