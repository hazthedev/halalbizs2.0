<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use App\Models\Wishlist;
use Illuminate\Support\Collection;

/** The buyer's saved products — heart toggles on cards and the wishlist page. */
class WishlistService
{
    /**
     * Save or unsave a product; returns the new state (true = now wishlisted).
     * Null = refused: only a live product can be saved. Removing an already-saved
     * product always works, live or not.
     */
    public function toggle(User $user, Product $product): ?bool
    {
        $deleted = Wishlist::where('user_id', $user->id)->where('product_id', $product->id)->delete();

        if ($deleted > 0) {
            return false;
        }

        if (! $product->isLive()) {
            return null;
        }

        Wishlist::firstOrCreate(['user_id' => $user->id, 'product_id' => $product->id]);

        return true;
    }

    /** @return list<int> product ids in the user's wishlist — for heart states */
    public function ids(User $user): array
    {
        // Cast to int: every caller tests membership with in_array(..., true), and
        // a plucked column can arrive as a numeric STRING, in which case the
        // strict compare is always false and no heart ever fills. Proven on the
        // preview — the row is written and the toast fires, but the button is
        // byte-identical afterwards and stays that way through a full reload.
        return $this->liveRows($user)
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Wishlisted products, most recently saved first, with what a product card needs.
     *
     * @return Collection<int, Product>
     */
    public function products(User $user): Collection
    {
        $productIds = $this->liveRows($user)
            ->latest()
            ->pluck('product_id');

        return Product::query()->live()->with(['halalCertificate', 'variants', 'store', 'media'])
            ->whereIn('id', $productIds)
            ->get()
            ->sortBy(fn (Product $product) => $productIds->search($product->id))
            ->values();
    }

    /** How many saved products are live — always equals products()->count(). */
    public function count(User $user): int
    {
        return $this->liveRows($user)->count();
    }

    /** The user's saved rows whose product is live now; others stay stored and return if it goes live again. */
    private function liveRows(User $user)
    {
        return Wishlist::where('user_id', $user->id)
            ->whereIn('product_id', Product::query()->live()->select('products.id'));
    }
}
