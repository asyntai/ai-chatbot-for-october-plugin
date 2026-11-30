<?php namespace Asyntai\Chatbot\Classes;

use Throwable;
use Cms\Classes\Page as CmsPage;

/**
 * Products of an OFFLINE.Mall shop, as Asyntai store feed v1 records.
 *
 * Only published products and published variants are sent, with the prices
 * an anonymous visitor sees in the shop's default currency. Everything here
 * is read-only and does nothing when Mall is not installed.
 */
class MallProducts
{
    /** Products per feed page, unless Asyntai asks for fewer. */
    const PAGE_SIZE = 100;

    /** The largest page Asyntai may ask for. */
    const MAX_LIMIT = 250;

    /** Ids in one lookup. */
    const MAX_IDS = 50;

    /** Whether an enabled OFFLINE.Mall is on this site. */
    public static function available(): bool
    {
        if (!class_exists('OFFLINE\\Mall\\Models\\Product')) {
            return false;
        }

        try {
            $manager = \System\Classes\PluginManager::instance();
            if (!$manager->exists('OFFLINE.Mall')) {
                return false;
            }
            if (method_exists($manager, 'isDisabled') && $manager->isDisabled('OFFLINE.Mall')) {
                return false;
            }
        }
        catch (Throwable $e) {
            return false;
        }

        return true;
    }

    /** The shop's default currency code, or ''. */
    public static function currencyCode(): string
    {
        $currency = self::currency();

        return $currency ? (string) $currency->code : '';
    }

    /**
     * [page, pages, total, products] for one page of the paging read.
     * $limit is already clamped by the caller.
     */
    public static function page(int $page, int $limit): array
    {
        $query = self::baseQuery();
        $total = (clone $query)->count();
        $pages = (int) ceil($total / max(1, $limit));

        $products = $query->orderBy('id')
            ->skip(($page - 1) * $limit)
            ->take($limit)
            ->get();

        return [$page, $pages, $total, self::records($products)];
    }

    /** Products for a lookup by id. Unknown or hidden ids are left out. */
    public static function byIds(array $ids): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, self::MAX_IDS);
        if (!$ids) {
            return [];
        }

        return self::records(self::baseQuery()->whereIn('id', $ids)->orderBy('id')->get());
    }

    /** Category records for page 1. */
    public static function categories(): array
    {
        try {
            $categories = \OFFLINE\Mall\Models\Category::with('publishedProducts')->get();
        }
        catch (Throwable $e) {
            return [];
        }

        $page = self::settingPage('category_page', 'category');
        $out = [];
        foreach ($categories as $category) {
            $count = 0;
            try {
                $count = $category->publishedProducts->count();
            }
            catch (Throwable $e) {
            }
            $out[] = [
                'name' => (string) $category->name,
                'url' => self::pageUrl($page, ['slug' => self::categorySlug($category)]),
                'description' => self::plain((string) ($category->description ?? '')),
                'products' => $count,
            ];
        }

        return $out;
    }

    // -----------------------------------------------------------------

    private static function baseQuery()
    {
        return \OFFLINE\Mall\Models\Product::published()->with([
            'brand',
            'categories',
            'prices',
            'additional_prices',
            'image_sets.images',
            'variants' => function ($query) {
                $query->where('published', true)->with(['prices', 'additional_prices']);
            },
        ]);
    }

    private static function records($products): array
    {
        $currency = self::currency();
        $productPage = self::settingPage('product_page', 'product');
        $out = [];

        foreach ($products as $product) {
            try {
                $record = self::record($product, $currency, $productPage);
            }
            catch (Throwable $e) {
                $record = null;
            }
            if ($record !== null) {
                $out[] = $record;
            }
        }

        return $out;
    }

    /** One feed record, or null when the product has nothing to sell. */
    private static function record($product, $currency, string $productPage): ?array
    {
        $record = [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
        ];

        $description = self::plain((string) ($product->description ?: $product->description_short));

        $url = self::pageUrl($productPage, ['slug' => (string) $product->slug]);
        if ($url !== '') {
            $record['url'] = $url;
        }

        $image = self::imageUrl($product);
        if ($image !== '') {
            $record['image_url'] = $image;
        }

        if ($product->inventory_management_method === 'variant') {
            $variants = $product->variants;
            if (!$variants || $variants->count() === 0) {
                return null;
            }

            // The product is offered from its cheapest variant. Each variant
            // is listed in the text, so a question about one size or colour
            // gets its own price and stock.
            $lowest = null;
            $stock = 0;
            $anyInStock = false;
            $lines = [];
            foreach ($variants as $variant) {
                list($price, $offer) = self::prices($variant, $currency);
                $current = $offer !== null ? $offer : $price;
                // Cheapest first; on a tie, the smaller "was" price, so the
                // saving is never shown larger than most variants give.
                if ($current !== null && ($lowest === null || $current < $lowest[2]
                        || ($current == $lowest[2] && (float) $price < (float) $lowest[0]))) {
                    $lowest = [$price, $offer, $current];
                }
                $inStock = self::inStock($variant);
                $anyInStock = $anyInStock || $inStock;
                $stock += max(0, (int) $variant->stock);

                $line = '- ' . (string) $variant->name;
                if ($current !== null) {
                    $line .= ': ' . self::money($current, $currency);
                    if ($offer !== null && $price !== null && $price > $offer) {
                        $line .= ' (was ' . self::money($price, $currency) . ')';
                    }
                }
                $line .= $inStock ? '' : ' (out of stock)';
                $lines[] = $line;
            }

            if ($lines) {
                $description = trim($description . "\n\nVariants:\n" . implode("\n", $lines));
            }
            if ($lowest !== null) {
                self::putPrices($record, $lowest[0], $lowest[1]);
            }
            if (!$anyInStock) {
                $record['stock_status'] = 'Out of stock';
            }
            $record['quantity'] = $stock;
        }
        else {
            list($price, $offer) = self::prices($product, $currency);
            self::putPrices($record, $price, $offer);
            if (!self::inStock($product)) {
                $record['stock_status'] = 'Out of stock';
            }
            $record['quantity'] = max(0, (int) $product->stock);
        }

        if ($description !== '') {
            $record['description'] = $description;
        }
        if ($currency) {
            $record['currency'] = (string) $currency->code;
        }
        if ($product->brand) {
            $record['manufacturer'] = (string) $product->brand->name;
        }

        $categories = [];
        foreach ($product->categories ?: [] as $category) {
            $categories[] = (string) $category->name;
        }
        if ($categories) {
            $record['categories'] = $categories;
        }

        foreach (['user_defined_id' => 'sku', 'mpn' => 'mpn', 'gtin' => 'ean'] as $field => $key) {
            $value = trim((string) ($product->{$field} ?? ''));
            if ($value !== '') {
                $record[$key] = $value;
            }
        }

        return $record;
    }

    /**
     * [regular, offer] for a product or variant. The offer is set when the
     * shop shows a higher "old price" next to the current one.
     */
    private static function prices($item, $currency): array
    {
        $current = null;
        try {
            $value = $item->price($currency);
            $current = $value ? $value->float : null;
        }
        catch (Throwable $e) {
            $current = null;
        }

        $old = null;
        try {
            if (method_exists($item, 'oldPrice')) {
                $value = $item->oldPrice($currency);
                $old = $value ? $value->float : null;
            }
        }
        catch (Throwable $e) {
            $old = null;
        }

        if ($current !== null && $old !== null && $old > $current) {
            return [(float) $old, (float) $current];
        }

        return [$current !== null ? (float) $current : null, null];
    }

    private static function putPrices(array &$record, ?float $price, ?float $offer): void
    {
        if ($price !== null) {
            $record['price'] = round($price, 2);
        }
        if ($offer !== null) {
            $record['special'] = round($offer, 2);
        }
    }

    private static function inStock($item): bool
    {
        try {
            return (bool) $item->isInStock();
        }
        catch (Throwable $e) {
            return true;
        }
    }

    private static function money(float $amount, $currency): string
    {
        $code = $currency ? (string) $currency->code : '';

        return trim(number_format($amount, 2, '.', '') . ' ' . $code);
    }

    private static function imageUrl($product): string
    {
        try {
            $image = $product->image;
            if ($image) {
                return self::absolute((string) $image->getPath());
            }
        }
        catch (Throwable $e) {
        }

        return '';
    }

    private static function currency()
    {
        try {
            return \OFFLINE\Mall\Models\Currency::defaultCurrency();
        }
        catch (Throwable $e) {
            return null;
        }
    }

    /** The theme page Mall uses for products or categories. */
    private static function settingPage(string $key, string $default): string
    {
        try {
            $page = (string) \OFFLINE\Mall\Models\GeneralSettings::get($key, '');
        }
        catch (Throwable $e) {
            $page = '';
        }

        return $page !== '' ? $page : $default;
    }

    private static function categorySlug($category): string
    {
        try {
            $slug = (string) $category->nested_slug;
            if ($slug !== '') {
                return $slug;
            }
        }
        catch (Throwable $e) {
        }

        return (string) $category->slug;
    }

    private static function pageUrl(string $page, array $params): string
    {
        try {
            $url = (string) CmsPage::url($page, $params);
        }
        catch (Throwable $e) {
            return '';
        }

        return $url !== '' ? self::absolute($url) : '';
    }

    private static function absolute(string $url): string
    {
        if ($url === '' || preg_match('#^https?://#i', $url)) {
            return $url;
        }

        return State::siteUrl() . '/' . ltrim($url, '/');
    }

    /** Plain text from shop HTML. The whole text, never cut. */
    private static function plain(string $html): string
    {
        $html = preg_replace('#<br\s*/?>|</(p|div|li|h[1-6]|tr)>#i', "\n", $html);
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = preg_replace('/\s*\n\s*/', "\n", (string) $text);

        return trim((string) $text);
    }
}
