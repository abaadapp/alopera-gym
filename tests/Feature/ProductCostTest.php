<?php

namespace Tests\Feature;

use App\Modules\Inventory\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsClubs;
use Tests\TestCase;

/**
 * A product's cost (owner, 2026-12-10): the unit cost typed when it is added is kept, with or without an opening
 * stock, and whoever manages the products may correct it later; purchases keep averaging it as before.
 */
class ProductCostTest extends TestCase
{
    use BuildsClubs, RefreshDatabase;

    public function test_the_cost_typed_when_adding_is_kept_without_an_opening_stock(): void
    {
        $club = $this->club();

        $this->actingAs($this->owner($club))->post(route('club.products.store'), ['name' => 'مياه', 'price' => 0.5, 'opening_cost' => 0.2, 'track_stock' => false, 'is_active' => true])
            ->assertSessionHasNoErrors();

        $this->asTenant($club, fn () => $this->assertSame('0.200', number_format((float) Product::sole()->cost, 3, '.', '')));
    }

    public function test_the_cost_can_be_corrected_later_and_is_audited(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->actingAs($owner)->post(route('club.products.store'), ['name' => 'بروتين', 'price' => 2, 'track_stock' => false, 'is_active' => true]);
        $product = $this->asTenant($club, fn () => Product::sole());

        $this->actingAs($owner)->put(route('club.products.update', $product), ['name' => 'بروتين', 'price' => 2, 'cost' => 1.25])->assertSessionHasNoErrors();

        $this->asTenant($club, fn () => $this->assertSame('1.250', number_format((float) Product::sole()->cost, 3, '.', '')));
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $club->id, 'event' => 'product.updated', 'subject_id' => $product->id]);
    }

    public function test_an_edit_without_a_cost_leaves_it_as_it_is(): void
    {
        $club = $this->club();
        $owner = $this->owner($club);
        $this->actingAs($owner)->post(route('club.products.store'), ['name' => 'مياه', 'price' => 0.5, 'opening_cost' => 0.2, 'track_stock' => false, 'is_active' => true]);
        $product = $this->asTenant($club, fn () => Product::sole());

        $this->actingAs($owner)->put(route('club.products.update', $product), ['name' => 'مياه باردة', 'price' => 0.5])->assertSessionHasNoErrors();

        $this->asTenant($club, fn () => $this->assertSame('0.200', number_format((float) Product::sole()->cost, 3, '.', '')));
    }
}
