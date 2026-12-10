<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Core\Support\Images\ImageRule;
use App\Core\Support\Images\ImageUpload;
use App\Core\Support\ImageStore;
use App\Core\Tenancy\BranchContext;
use App\Core\Tenancy\TenantContext;
use App\Core\Tenancy\TenantRule;
use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductAddon;
use App\Modules\Inventory\Models\ProductCategory;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Inventory\Services\ShopSettings;
use App\Modules\Inventory\Services\StockService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The products section's first tab, and the one place products are created and changed: the list (table or cards)
 * with its filters, the add/edit page with photos, stock and the product's add-ons, quick on/off switches, stock
 * counts and the stock card. Selling them (point of sale, website shop) needs no right to change them.
 */
class ProductController extends Controller
{
    /** Photos per product: the main one and up to five more. */
    private const PHOTOS = 6;

    /** @var array<int, array{book: string, held: string}>|null the branch in view's book and held units, by product id */
    private ?array $shelf = null;

    public function index(Request $request): Response
    {
        $filters = [
            'q' => $request->string('q')->trim()->toString(),
            'category' => $request->string('category')->toString(),
            'status' => in_array($request->query('status'), ['active', 'inactive'], true) ? $request->query('status') : '',
            // ?low=1 and ?website=1 are the addresses older links (dashboard, sales summary) still use.
            'stock' => in_array($request->query('stock'), ['low', 'out', 'untracked'], true) ? $request->query('stock') : ($request->boolean('low') ? 'low' : ''),
            'website' => $request->boolean('website') ? '1' : ($request->query('website') === '0' ? '0' : ''),
            'sort' => in_array($request->query('sort'), ['price', 'stock', 'newest'], true) ? $request->query('sort') : 'name',
        ];

        // The shelf in view, counted as the stock screen counts it (InventoryController::columns): the branch's own
        // quantity and reorder level, or the club's total when no branch is in view (a club-wide user who chose none).
        [$qty, $min] = $this->shelfColumns(app(BranchContext::class)->id());

        $base = fn () => Product::query()
            ->when($filters['q'], fn ($q, $t) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.$t.'%')->orWhere('sku', 'ilike', $t)->orWhere('barcode', $t)))
            ->when($filters['category'] === 'none', fn ($q) => $q->whereNull('product_category_id'))
            ->when(ctype_digit($filters['category']), fn ($q) => $q->where('product_category_id', (int) $filters['category']))
            ->when($filters['stock'] === 'low', fn ($q) => $q->where('track_stock', true)->whereRaw("{$qty} <= {$min}"))
            ->when($filters['stock'] === 'out', fn ($q) => $q->where('track_stock', true)->whereRaw("{$qty} <= 0"))
            ->when($filters['stock'] === 'untracked', fn ($q) => $q->where('track_stock', false))
            ->when($filters['website'] !== '', fn ($q) => $q->where('show_on_website', $filters['website'] === '1'));

        $counts = $base()->toBase()->selectRaw('count(*) as total, count(*) filter (where is_active) as active, count(*) filter (where not is_active) as inactive')->first();
        $addons = ProductAddon::where('is_active', true)->with(['products:products.id', 'categories:product_categories.id'])->get();

        $products = $base()->with('category:id,name')
            ->select('products.*')->selectRaw("{$qty} as shelf_quantity, {$min} as shelf_min")
            ->when($filters['status'] !== '', fn ($q) => $q->where('is_active', $filters['status'] === 'active'))
            ->tap(fn (Builder $q) => match ($filters['sort']) {
                'price' => $q->orderByDesc('price'),
                'stock' => $q->orderByRaw("track_stock desc, {$qty} asc"),
                'newest' => $q->latest('id'),
                default => $q->orderBy('name'),
            })
            ->paginate(30)->withQueryString()
            ->through(fn (Product $p) => $this->row($p) + ['addons' => $addons->filter(fn (ProductAddon $a) => $a->fits($p))->count()]);

        return Inertia::render('Inventory/Products/Index', [
            'products' => $products,
            'counts' => ['all' => (int) $counts->total, 'active' => (int) $counts->active, 'inactive' => (int) $counts->inactive],
            'categories' => ProductCategory::ordered()->get(['id', 'name']),
            'filters' => $filters,
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(Product $product): Response
    {
        return $this->form($product);
    }

    public function store(Request $request, StockService $stock): RedirectResponse
    {
        $data = $this->validated($request);
        // Photos are stored before anything is saved: a refused photo saves nothing, a failed save leaves no file.
        $photos = $this->storePhotos($request, self::PHOTOS);
        $product = $this->keepingPhotos($photos, fn () => DB::transaction(function () use ($data, $request, $stock, $photos) {
            $product = new Product($this->attributes($data));
            $product->product_category_id = $this->category($data);
            // The unit cost typed is kept with or without an opening stock (2026-12-10); an opening stock below averages
            // from it, at that same cost.
            if (isset($data['opening_cost'])) {
                $product->cost = $data['opening_cost'];
            }
            $paths = $photos;
            $product->image_path = array_shift($paths);
            $product->images = $paths ?: null;
            $product->save();
            if ($request->boolean('link_addons')) {
                $this->syncAddons($product, $data['addon_ids'] ?? []);
            }
            if (! empty($data['opening_stock']) && $product->track_stock) {
                // On the shelf of the branch the user works in, as a stock count from the product page; the main branch's
                // for whoever works for the whole club.
                $branches = app(BranchContext::class);
                $stock->move($product, (float) $data['opening_stock'], 'adjustment', null, 'رصيد افتتاحي', (float) ($data['opening_cost'] ?? 0),
                    branchId: $branches->assign() ?? $branches->mainId());
            }

            return $product;
        }));

        return redirect()->route('club.products.index')->with('success', 'تمت إضافة المنتج «'.$product->name.'».');
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $data = $this->validated($request, $product);
        $photos = $this->storePhotos($request, max(0, self::PHOTOS - count($product->imagePaths())));
        $this->keepingPhotos($photos, fn () => DB::transaction(function () use ($data, $request, $product, $photos) {
            $product->fill($this->attributes($data));
            $product->product_category_id = $this->category($data);
            // Whoever manages the products may correct the cost (2026-12-10); purchases keep averaging it from there.
            if (isset($data['cost'])) {
                $product->cost = $data['cost'];
            }
            $paths = $photos;
            if ($paths && ! $product->image_path) {
                $product->image_path = array_shift($paths);
            }
            $product->images = array_values([...($product->images ?? []), ...$paths]) ?: null;
            $product->save();
            if ($request->boolean('link_addons')) {
                $this->syncAddons($product, $data['addon_ids'] ?? []);
            }
        }));

        return redirect()->route('club.products.index')->with('success', 'تم حفظ «'.$product->name.'».');
    }

    /** The switches on the list: available for sale, shown in the website shop. */
    public function toggle(Request $request, Product $product, ShopSettings $shop, TenantContext $tenants): RedirectResponse
    {
        $data = $request->validate(['field' => ['required', 'in:is_active,show_on_website'], 'value' => ['required', 'boolean']]);
        $product->update([$data['field'] => (bool) $data['value']]);

        $message = $data['field'] === 'is_active'
            ? ($data['value'] ? 'أصبح «'.$product->name.'» متاحًا للبيع.' : 'أُوقف بيع «'.$product->name.'».')
            : ($data['value'] ? $this->shownMessage($product, $shop->shopOpen($tenants->require())) : 'أُخفي «'.$product->name.'» من متجر الموقع.');

        return back()->with('success', $message);
    }

    /**
     * What choosing a product for the website shop really does now: it is on the site only when it is also for
     * sale and the shop itself is open, so the owner is never told it shows while visitors find nothing.
     */
    private function shownMessage(Product $product, bool $shopOpen): string
    {
        if (! $product->is_active) {
            return 'اختير «'.$product->name.'» لمتجر الموقع، ويظهر فيه حين يصبح «متاح للبيع».';
        }

        return $shopOpen
            ? 'يظهر «'.$product->name.'» الآن في متجر الموقع.'
            : 'اختير «'.$product->name.'» لمتجر الموقع، لكن المتجر لا يظهر في الموقع الآن: فعّل «إظهار المتجر في موقع النادي» من «الإعدادات» ← «إعدادات المبيعات والمتجر».';
    }

    /** A photo of the product as it was uploaded, for download (0 is the main one). */
    public function original(Product $product, int $index): \Symfony\Component\HttpFoundation\Response
    {
        $paths = array_values(array_filter([$product->image_path, ...($product->images ?? [])]));
        abort_unless(isset($paths[$index]), 404);

        return ImageStore::download($paths[$index], $product->name.($index ? ' '.($index + 1) : ''));
    }

    /** A photo of the product (0 is the main one): made the main photo, or removed. */
    public function photo(Request $request, Product $product, int $index): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:main,remove']]);
        $paths = array_values(array_filter([$product->image_path, ...($product->images ?? [])]));
        abort_unless(isset($paths[$index]), 404);

        $removed = null;
        if ($data['action'] === 'remove') {
            $removed = array_splice($paths, $index, 1)[0];
        } else {
            array_unshift($paths, ...array_splice($paths, $index, 1));
        }
        $product->image_path = $paths[0] ?? null;
        $product->images = array_slice($paths, 1) ?: null;
        $product->save();
        // The file goes only once the product no longer points at it.
        ImageStore::delete($removed);

        return back()->with('success', $data['action'] === 'remove' ? 'حُذفت الصورة.' : 'أصبحت الصورة الرئيسية.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $product->update(['is_active' => false]);
        $product->delete();

        return back()->with('success', 'تم حذف «'.$product->name.'». تبقى مبيعاته وحركات مخزونه في السجلات والتقارير.');
    }

    /**
     * A count from the product's page: what is on the shelf of the branch in view. The difference is recorded as the
     * inventory screen records an adjustment («جرد»): its own number, the branch, the note and the audit trail.
     */
    public function adjust(Request $request, Product $product, InventoryService $inventory, StockService $stock, BranchContext $branches): RedirectResponse
    {
        $data = $request->validate([
            'counted' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'reason' => ['required', 'string', 'max:200'],
        ]);
        $branch = $branches->assign() ?? $branches->mainId();
        $moved = DB::transaction(function () use ($product, $data, $branch, $inventory, $stock) {
            Product::whereKey($product->id)->lockForUpdate()->first();
            // Units website orders hold are on the shelf until handed over, so they are counted with it (#132).
            $shelf = $stock->shelf($branch, [$product->id])[$product->id] ?? ['book' => 0, 'held' => 0];
            $diff = round((float) $data['counted'] - (float) $shelf['book'] - (float) $shelf['held'], 3);

            return $diff == 0.0 ? null : $inventory->adjust($product, $branch, $diff, 'count', $data['reason']);
        });

        return back()->with('success', $moved ? 'تم تعديل المخزون بالمستند '.$moved->document.'.' : 'الكمية على الرف كما في النظام؛ لم يتغير شيء.');
    }

    public function movements(Product $product): JsonResponse
    {
        // A user tied to a branch reads their branch's shelf only (costs and notes included).
        return response()->json(BranchContext::scope(StockMovement::with('user:id,name')->where('product_id', $product->id))->latest('id')->limit(100)->get()
            ->map(fn ($m) => $m->only('id', 'type', 'quantity', 'unit_cost', 'balance_after', 'note') + ['user' => $m->user?->name, 'at' => $m->created_at->format('Y-m-d H:i')]));
    }

    private function form(?Product $product): Response
    {
        $linked = $product ? $product->addons()->pluck('product_addons.id')->all() : [];
        $addons = ProductAddon::ordered()->with(['categories:product_categories.id,name'])->get();

        return Inertia::render('Inventory/Products/Form', [
            'product' => $product ? $this->row($product->load('category:id,name')) + [
                'description' => $product->description,
                'name_en' => $product->name_en,
                'description_en' => $product->description_en,
                'reorder_level' => $product->reorder_level,
                'photos' => $product->imageUrls(),
                'photo_downloads' => array_map(fn (int $i) => route('club.products.photo.original', [$product, $i]), array_keys($product->imagePaths())),
                'photo_originals' => array_map(fn (string $path) => ImageStore::hasOriginal($path), array_values($product->imagePaths())),
            ] : null,
            'categories' => ProductCategory::ordered()->get(['id', 'name']),
            // Add-ons chosen product by product are switched here; the others follow their own rule (all products,
            // or categories) and are changed on the add-ons tab.
            'addons' => $addons->map(fn (ProductAddon $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'price' => $a->price,
                'is_active' => $a->is_active,
                'applies_to' => $a->applies_to,
                'categories' => $a->categories->pluck('id')->all(),
                'category_names' => $a->categories->pluck('name')->all(),
                'linked' => in_array($a->id, $linked, true),
            ]),
            'maxPhotos' => self::PHOTOS,
        ]);
    }

    /**
     * The quantity and reorder level of the shelf in view, as SQL on `products`: a branch's from product_stocks (none
     * there: 0, and the product's own level), or the club's total.
     *
     * @return array{0: string, 1: string}
     */
    private function shelfColumns(?int $branch): array
    {
        if ($branch === null) {
            return ['products.stock_quantity', 'products.reorder_level'];
        }
        $row = fn (string $column) => "(select ps.{$column} from product_stocks ps where ps.product_id = products.id and ps.branch_id = {$branch})";

        return ['coalesce('.$row('quantity').', 0)', 'coalesce('.$row('min_quantity').', products.reorder_level)'];
    }

    /** @return array<string, mixed> */
    private function row(Product $p): array
    {
        $price = (float) $p->price;
        // In the list, the shelf in view (index); on the product's own page, the club's total as before.
        $quantity = $p->getAttribute('shelf_quantity') ?? $p->stock_quantity;
        $min = $p->getAttribute('shelf_min') ?? $p->reorder_level;

        // The shelf of the branch in view, which a count from this page sets.
        $this->shelf ??= app(StockService::class)->shelf(app(BranchContext::class)->assign());

        return $p->only('id', 'name', 'sku', 'barcode', 'price', 'cost', 'track_stock', 'is_active', 'show_on_website', 'product_category_id') + [
            'shelf' => $p->track_stock ? (float) ($this->shelf[$p->id]['book'] ?? 0) : null,
            'held' => $p->track_stock ? (float) ($this->shelf[$p->id]['held'] ?? 0) : null,
            'category' => $p->category?->name,
            'image_url' => $p->thumbUrl(),
            'photos_count' => count($p->imagePaths()),
            'stock_quantity' => number_format((float) $quantity, 3, '.', ''),
            'low' => $p->track_stock && (float) $quantity <= (float) $min,
            'out' => $p->track_stock && (float) $quantity <= 0,
            'margin' => $price > 0 ? round(($price - (float) $p->cost) / $price * 100, 1) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function attributes(array $data): array
    {
        return collect($data)->only(['name', 'name_en', 'sku', 'barcode', 'description', 'description_en', 'price', 'reorder_level', 'track_stock', 'is_active', 'show_on_website'])->all();
    }

    private function category(array $data): ?int
    {
        if (! empty($data['category_name'])) {
            return ProductCategory::firstOrCreate(['name' => trim($data['category_name'])])->id;
        }

        return $data['product_category_id'] ?? null;
    }

    /**
     * Only add-ons offered on chosen products are linked from here; the rest keep their own rule. The form says it
     * sent the list (link_addons), since an empty list is not sent at all.
     */
    private function syncAddons(Product $product, array $ids): void
    {
        $chosen = ProductAddon::where('applies_to', ProductAddon::PRODUCTS)->pluck('id');
        $product->addons()->detach($chosen->diff($ids)->all());
        $product->addons()->syncWithoutDetaching($chosen->intersect($ids)->all());
    }

    /**
     * Stores the uploaded photos that fit, all or none: when one is refused, those already stored are removed.
     *
     * @return list<string>
     */
    private function storePhotos(Request $request, int $room): array
    {
        $paths = [];
        try {
            foreach (array_slice(ImageUpload::all($request, 'photos'), 0, $room) as $upload) {
                $paths[] = ImageStore::store($upload, 'products');
            }
        } catch (\Throwable $e) {
            array_map(ImageStore::delete(...), $paths);

            throw $e;
        }

        return $paths;
    }

    /**
     * Runs the save; if it fails, the photos stored for it are removed so no file is left without a product.
     *
     * @template T
     *
     * @param  list<string>  $photos
     * @param  callable(): T  $save
     * @return T
     */
    private function keepingPhotos(array $photos, callable $save): mixed
    {
        try {
            return $save();
        } catch (\Throwable $e) {
            array_map(ImageStore::delete(...), $photos);

            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Product $product = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'sku' => ['nullable', 'string', 'max:60', TenantRule::unique('products', 'sku')->ignore($product?->id)],
            'barcode' => ['nullable', 'string', 'max:60', TenantRule::unique('products', 'barcode')->ignore($product?->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            // The English website shop's words (#68); without them it shows the Arabic.
            'name_en' => ['nullable', 'string', 'max:160'],
            'description_en' => ['nullable', 'string', 'max:2000'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999'],
            'reorder_level' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'track_stock' => ['boolean'],
            'is_active' => ['boolean'],
            'show_on_website' => ['boolean'],
            'product_category_id' => ['nullable', TenantRule::exists('product_categories')],
            'category_name' => ['nullable', 'string', 'max:80'],
            'opening_stock' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'opening_cost' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'photos' => ['nullable', 'array', 'max:'.self::PHOTOS],
            // A photo put straight into the bucket is sent as its ticket (photos_direct), its file slot left empty.
            'photos.*' => ImageRule::rules(),
            'photos_preview' => ['nullable', 'array'],
            'photos_preview.*' => ImageRule::previewRules(),
            'photos_direct' => ['nullable', 'array', 'max:'.self::PHOTOS],
            'photos_direct.*' => ImageRule::ticketRules(),
            'addon_ids' => ['nullable', 'array'],
            'addon_ids.*' => ['integer', TenantRule::exists('product_addons')->whereNull('deleted_at')],
        ]);
        $data['reorder_level'] ??= 0;

        return $data;
    }
}
