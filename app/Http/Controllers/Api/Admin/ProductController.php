<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    /**
     * Menampilkan semua produk, termasuk draft.
     */
    public function index(Request $request): JsonResponse
    {
        $products = Product::with('category')
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->input('search');

                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->when($request->filled('category_id'), function ($query) use ($request) {
                $query->where('category_id', $request->input('category_id'));
            })
            ->latest()
            ->paginate(min((int) $request->input('per_page', 10), 100));

        $products->through(fn (Product $product) => $this->withMediaUrls($product));

        return response()->json([
            'success' => true,
            'message' => 'Daftar produk berhasil diambil.',
            'data' => $products,
        ]);
    }

    /**
     * Menambahkan produk baru.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:180', 'unique:products,slug'],
            'short_description' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'thumbnail' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-\/]+\.[A-Za-z0-9]+$/', 'not_regex:/\.\./'],
            'preview_images' => ['nullable', 'array', 'max:10'],
            'preview_images.*' => ['string', 'max:255', 'regex:/^[A-Za-z0-9_\-\/]+\.[A-Za-z0-9]+$/', 'not_regex:/\.\./'],
            'demo_url' => ['nullable', 'url:http,https', 'max:255'],
            'price' => ['required', 'numeric', 'min:0'],
            'discount_price' => ['nullable', 'numeric', 'min:0', 'lte:price'],
            'file_path' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-]+\.zip$/'],
            'file_name' => ['nullable', 'string', 'max:255'],
            'file_size' => ['nullable', 'integer', 'min:0'],
            'technology' => ['nullable', 'string', 'max:255'],
            'is_free' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(['draft', 'published'])],
        ]);

        $product = Product::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Produk berhasil ditambahkan.',
            'data' => $this->withMediaUrls($product->load('category')),
        ], 201);
    }

    /**
     * Menampilkan detail produk berdasarkan ID.
     */
    public function show(string $id): JsonResponse
    {
        $product = $this->withMediaUrls(
            Product::with('category')->findOrFail($id)
        );

        return response()->json([
            'success' => true,
            'data' => $product,
        ]);
    }

    /**
     * Memperbarui produk.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'category_id' => ['sometimes', 'required', 'integer', 'exists:categories,id'],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:180',
                Rule::unique('products', 'slug')->ignore($product->id),
            ],
            'short_description' => ['sometimes', 'nullable', 'string'],
            'description' => ['sometimes', 'nullable', 'string'],
            'thumbnail' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-\/]+\.[A-Za-z0-9]+$/', 'not_regex:/\.\./'],
            'preview_images' => ['sometimes', 'nullable', 'array', 'max:10'],
            'preview_images.*' => ['string', 'max:255', 'regex:/^[A-Za-z0-9_\-\/]+\.[A-Za-z0-9]+$/', 'not_regex:/\.\./'],
            'demo_url' => ['sometimes', 'nullable', 'url:http,https', 'max:255'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'discount_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'file_path' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-]+\.zip$/'],
            'file_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'file_size' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'technology' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_free' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(['draft', 'published'])],
        ]);

        $product->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Produk berhasil diperbarui.',
            'data' => $this->withMediaUrls($product->fresh()->load('category')),
        ]);
    }

    /**
     * Menghapus produk. Yang belum pernah dipesan dihapus permanen beserta
     * filenya; yang sudah pernah dipesan tetap soft delete agar riwayat
     * pesanan tidak rusak.
     */
    public function destroy(string $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $removed = $product->purge();

        return response()->json([
            'success' => true,
            'message' => $removed
                ? 'Produk berhasil dihapus permanen.'
                : 'Produk berhasil dihapus. Datanya tetap disimpan karena sudah ada di riwayat pesanan.',
            'data' => [
                'permanently_deleted' => $removed,
            ],
        ]);
    }

    /**
     * Menambahkan URL publik gambar, dibuat dengan cara yang sama seperti
     * endpoint katalog publik, agar admin dan toko selalu memakai alamat yang sama.
     */
    private function withMediaUrls(Product $product): Product
    {
        $disk = Storage::disk('public');

        $product->setAttribute(
            'thumbnail_url',
            $product->thumbnail ? $disk->url($product->thumbnail) : null
        );

        $product->setAttribute(
            'preview_image_urls',
            collect($product->preview_images ?? [])
                ->map(fn ($path) => $disk->url($path))
                ->values()
        );

        return $product;
    }
}
    