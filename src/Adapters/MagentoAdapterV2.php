<?php

declare(strict_types=1);

namespace BradSearch\SyncSdk\Adapters;

use BradSearch\SyncSdk\Exceptions\ValidationException;
use BradSearch\SyncSdk\V2\ValueObjects\BulkOperations\BulkOperation;
use BradSearch\SyncSdk\V2\ValueObjects\BulkOperations\BulkOperationsRequest;
use BradSearch\SyncSdk\V2\ValueObjects\BulkOperations\Product;
use BradSearch\SyncSdk\V2\ValueObjects\Product\ImageUrl;
use BradSearch\SyncSdk\V2\ValueObjects\Product\ProductPricing;

/**
 * Transforms Magento GraphQL product data into V2 ValueObjects for bulk operations.
 *
 * A Magento store view is one language. The adapter runs in one of two modes:
 * - single view: constructed with one locale, `transform()` takes one GraphQL response and
 *   suffixes every locale-aware field with that locale (e.g. name → name_lt-LT);
 * - multiple views: constructed with a `storeCode => locale` map, `transform()` takes the per-view
 *   responses under `store_views` and emits one Product per SKU carrying every locale suffix.
 *   A payload without `store_views` is read as the primary view alone.
 *
 * Produces the unified cross-platform data format:
 * - Locale-suffixed text fields: `name_{locale}`, `brand_{locale}`, `description_{locale}`, etc.
 * - Flat `feature_{code}_{locale}` fields for text search (searchable attributes only)
 * - Nested `features` array with `{name, value}` pairs for filtering/aggregations (filterable-only attributes)
 * - Brand extraction from `code === 'manufacturer'`
 * - Product identifiers: `mpn`, `barcode`, `mpn_without_symbols` → top-level fields (no locale suffix)
 * - Name prefix: `beginning_of_product_nam` → `nameShort` for fuzzy matching (no locale suffix)
 * - SDK sends raw {name, value} pairs — Go handles numeric_value/unit enrichment
 */
class MagentoAdapterV2
{
    /**
     * Top-level key of a multi-view payload: `['store_views' => ['lv_store' => <GraphQL response>, ...]]`.
     */
    public const STORE_VIEWS_KEY = 'store_views';

    private readonly string $locale;

    /**
     * @var array<string, string> Store view code => locale. Empty in single-view mode.
     */
    private readonly array $storeViewLocales;

    /**
     * @var array<int, array{type: string, product_index: int, product_id: string, message: string, exception: string, store_view?: string}>
     */
    private array $errors = [];

    /**
     * @param string|array<string, string> $locale Store view locale (e.g., "lt_LT", "lt-LT", "lt"),
     *        or a `storeCode => locale` map whose first entry is the primary view.
     */
    public function __construct(string|array $locale)
    {
        if (is_string($locale)) {
            $this->locale = $locale;
            $this->storeViewLocales = [];

            return;
        }

        if ($locale === []) {
            throw new ValidationException('Magento store view map cannot be empty');
        }

        foreach ($locale as $storeCode => $viewLocale) {
            if (!is_string($storeCode) || $storeCode === '' || !is_string($viewLocale) || $viewLocale === '') {
                throw new ValidationException('Magento store view map must be non-empty storeCode => locale strings');
            }
        }

        $this->storeViewLocales = $locale;
        $this->locale = (string) reset($locale);
    }

    /**
     * Transform Magento GraphQL product data to BulkOperationsRequest.
     *
     * @param array<string, mixed> $magentoData The Magento GraphQL API response, or a multi-view payload
     *        (`store_views` => storeCode => response) when constructed with a store view map.
     * @return array{request: BulkOperationsRequest|null, products: array<int, Product>, errors: array<int, array{type: string, product_index: int, product_id: string, message: string, exception: string, store_view?: string}>}
     */
    public function transform(array $magentoData): array
    {
        if ($this->storeViewLocales !== [] && array_key_exists(self::STORE_VIEWS_KEY, $magentoData)) {
            return $this->transformStoreViews($magentoData[self::STORE_VIEWS_KEY]);
        }

        $items = $this->extractItems($magentoData);

        if ($items === null) {
            return [
                'request' => null,
                'products' => [],
                'errors' => [],
            ];
        }

        $this->errors = [];
        $products = [];
        $fault = null;

        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            try {
                $products[] = $this->transformProduct($item);
            } catch (\Throwable $e) {
                if ($e instanceof \Error) {
                    $fault ??= $e;
                }
                $this->errors[] = [
                    'type' => 'transformation_error',
                    'product_index' => $index,
                    'product_id' => (string) ($item['id'] ?? ''),
                    'message' => $e->getMessage(),
                    'exception' => get_class($e),
                ];
            }
        }

        // Nothing built and a type or code error among the causes: the feed or the SDK is broken,
        // not one product. Rethrow, so the caller does not read the page as products that are gone.
        if ($products === [] && $fault !== null) {
            throw $fault;
        }

        return $this->buildResult($products);
    }

    /**
     * Transform a single Magento product to V2 Product ValueObject.
     *
     * @param array<string, mixed> $product The Magento product data
     * @param string|null $locale Locale suffix to use; defaults to the primary locale
     * @return Product
     */
    public function transformProduct(array $product, ?string $locale = null): Product
    {
        return $this->buildProduct($product, $locale ?? $this->locale, []);
    }

    /**
     * Get transformation errors from the last transform() call.
     *
     * @return array<int, array{type: string, product_index: int, product_id: string, message: string, exception: string, store_view?: string}>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Merge per-store-view responses by SKU into one Product per SKU.
     *
     * The first view a SKU appears in (map order) supplies the locale-agnostic fields;
     * every other view contributes only its `*_{locale}` fields. When that view's copy cannot be
     * built, the next view's copy becomes the base, so one broken view does not drop the SKU.
     * Errors are one per product, carry the store view they came from, and `product_index` is the
     * index inside that view's page.
     *
     * @param mixed $storeViews storeCode => Magento GraphQL response
     * @return array{request: BulkOperationsRequest|null, products: array<int, Product>, errors: array<int, array{type: string, product_index: int, product_id: string, message: string, exception: string, store_view?: string}>}
     */
    private function transformStoreViews(mixed $storeViews): array
    {
        if (!is_array($storeViews)) {
            throw new ValidationException('Invalid Magento data: store_views must be an array');
        }

        foreach (array_keys($storeViews) as $storeCode) {
            if (!isset($this->storeViewLocales[$storeCode])) {
                throw new ValidationException("Invalid Magento data: unknown store view '{$storeCode}'");
            }
        }

        $this->errors = [];

        /** @var array<string, array<int, array{storeCode: string, locale: string, item: array<string, mixed>, index: int}>> $bySku */
        $bySku = [];

        /** @var array<string, true> $skuLessIds */
        $skuLessIds = [];

        foreach ($this->storeViewLocales as $storeCode => $locale) {
            if (!isset($storeViews[$storeCode])) {
                continue;
            }

            if (!is_array($storeViews[$storeCode])) {
                throw new ValidationException("Invalid Magento data: store view '{$storeCode}' must be an array");
            }

            $items = $this->extractItems($storeViews[$storeCode]) ?? [];

            foreach ($items as $index => $item) {
                if (!is_array($item)) {
                    continue;
                }

                $sku = $item['sku'] ?? null;
                if ($sku === null || (string) $sku === '') {
                    $productId = (string) ($item['id'] ?? '');

                    if ($productId === '' || !isset($skuLessIds[$productId])) {
                        $this->errors[] = [
                            'type' => 'transformation_error',
                            'product_index' => $index,
                            'product_id' => $productId,
                            'message' => "Required field 'sku' is missing from Magento data",
                            'exception' => ValidationException::class,
                            'store_view' => $storeCode,
                        ];
                    }

                    if ($productId !== '') {
                        $skuLessIds[$productId] = true;
                    }
                    continue;
                }

                $bySku[(string) $sku][] = ['storeCode' => $storeCode, 'locale' => $locale, 'item' => $item, 'index' => $index];
            }
        }

        $products = [];
        $fault = null;

        foreach ($bySku as $views) {
            $firstFailure = null;

            foreach ($views as $baseIndex => $base) {
                try {
                    $extraFields = [];
                    foreach ($views as $viewIndex => $view) {
                        if ($viewIndex !== $baseIndex) {
                            $extraFields += $this->localeFields($view['item'], $view['locale']);
                        }
                    }

                    $products[] = $this->buildProduct($base['item'], $base['locale'], $extraFields);
                    $firstFailure = null;
                    break;
                } catch (\Throwable $e) {
                    if ($e instanceof \Error) {
                        $fault ??= $e;
                    }
                    $firstFailure ??= ['view' => $base, 'exception' => $e];
                }
            }

            if ($firstFailure !== null) {
                $this->errors[] = [
                    'type' => 'transformation_error',
                    'product_index' => $firstFailure['view']['index'],
                    'product_id' => (string) ($firstFailure['view']['item']['id'] ?? ''),
                    'message' => $firstFailure['exception']->getMessage(),
                    'exception' => get_class($firstFailure['exception']),
                    'store_view' => $firstFailure['view']['storeCode'],
                ];
            }
        }

        // Nothing built and a type or code error among the causes: the feed or the SDK is broken,
        // not one product. Rethrow, so the caller does not read the page as products that are gone.
        if ($products === [] && $fault !== null) {
            throw $fault;
        }

        return $this->buildResult($products);
    }

    /**
     * @param array<int, Product> $products
     * @return array{request: BulkOperationsRequest|null, products: array<int, Product>, errors: array<int, array{type: string, product_index: int, product_id: string, message: string, exception: string, store_view?: string}>}
     */
    private function buildResult(array $products): array
    {
        $request = null;
        if (count($products) > 0) {
            $request = new BulkOperationsRequest([
                BulkOperation::indexProducts($products),
            ]);
        }

        return [
            'request' => $request,
            'products' => $products,
            'errors' => $this->errors,
        ];
    }

    /**
     * Validate a GraphQL response and return its product items, or null when the items key is absent.
     *
     * @param array<string, mixed> $magentoData
     * @return array<int|string, mixed>|null
     */
    private function extractItems(array $magentoData): ?array
    {
        if (!isset($magentoData['data'])) {
            throw new ValidationException('Invalid Magento data: missing data field');
        }

        $responseKey = $this->resolveResponseKey($magentoData['data']);

        if ($responseKey === null) {
            throw new ValidationException('Invalid Magento data: missing products field');
        }

        if (!isset($magentoData['data'][$responseKey]['items'])) {
            return null;
        }

        if (!is_array($magentoData['data'][$responseKey]['items'])) {
            throw new ValidationException('Invalid Magento data: products items must be an array');
        }

        return $magentoData['data'][$responseKey]['items'];
    }

    /**
     * @param array<string, mixed> $product
     * @param array<string, mixed> $extraLocaleFields Locale-suffixed fields from other store views
     */
    private function buildProduct(array $product, string $locale, array $extraLocaleFields): Product
    {
        $id = $this->getRequiredField($product, 'id');
        $sku = $this->getRequiredField($product, 'sku');

        $pricing = $this->extractPricing($product);
        $imageUrl = $this->extractImageUrl($product);
        $inStock = $this->extractInStock($product);

        $additionalFields = [];

        $this->addLocaleTextFields($additionalFields, $product, $locale);

        // Popularity/sorting metrics (locale-agnostic)
        // Magento's sort_popularity_sales: 1 = most popular, 999 = least popular.
        // V2 "popularity" scoring uses field_value_factor (higher = better boost),
        // so we invert: 1000 - original, making higher values = more popular.
        if (isset($product['sort_popularity_sales'])) {
            $original = (int) $product['sort_popularity_sales'];
            $additionalFields['sort_popularity_sales'] = max(0, 1000 - $original);
        }

        // Extract hasImage and delivery_speed from sort_popularity composite string
        // Format: [stock(1)][sales_rank(3)][has_image(1)][delivery_delay(3)] e.g. "I042I003"
        if (isset($product['sort_popularity']) && is_string($product['sort_popularity']) && strlen($product['sort_popularity']) === 8) {
            $sortPopularity = $product['sort_popularity'];

            // Position 5: Has image (I=true, N=false) — used to penalize products without images
            $imageFlag = $sortPopularity[4];
            if ($imageFlag === 'I' || $imageFlag === 'N') {
                $additionalFields['hasImage'] = ($imageFlag === 'I');
            }

            // Positions 6-8: Delivery delay in days (000-999, NUL = no data)
            // Invert so higher = faster delivery = bigger boost (same pattern as sort_popularity_sales)
            $delayPart = substr($sortPopularity, 5, 3);
            if ($delayPart !== 'NUL' && ctype_digit($delayPart)) {
                $additionalFields['delivery_speed'] = max(0, 999 - (int) $delayPart);
            }
        }
        // Override hasImage if the image URL is actually a placeholder
        if (AdapterUtils::isPlaceholderImage($imageUrl->small)) {
            $additionalFields['hasImage'] = false;
        }

        // Process attributes: flat feature_ fields + nested features array + brand
        $this->processAttributes($additionalFields, $product, $locale);

        return new Product(
            id: $id,
            sku: $sku,
            pricing: $pricing,
            imageUrl: $imageUrl,
            inStock: $inStock,
            additionalFields: $additionalFields + $extraLocaleFields
        );
    }

    /**
     * Only the `*_{locale}` fields of a product as seen from one store view.
     *
     * @param array<string, mixed> $product
     * @return array<string, mixed>
     */
    private function localeFields(array $product, string $locale): array
    {
        $fields = [];
        $this->addLocaleTextFields($fields, $product, $locale);
        $this->processAttributes($fields, $product, $locale);

        return array_filter(
            $fields,
            fn(string $key): bool => str_ends_with($key, "_{$locale}"),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Name, descriptions, URL and categories, suffixed with the locale.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $product
     */
    private function addLocaleTextFields(array &$result, array $product, string $locale): void
    {
        // Name (locale-aware)
        if (isset($product['name']) && is_string($product['name']) && $product['name'] !== '') {
            $result["name_{$locale}"] = strip_tags($product['name']);
        }

        // Description (locale-aware)
        $description = $this->extractHtmlField($product, 'description');
        if ($description !== null) {
            $result["description_{$locale}"] = $description;
        }

        // Short description (locale-aware)
        $shortDescription = $this->extractHtmlField($product, 'short_description');
        if ($shortDescription !== null) {
            $result["descriptionShort_{$locale}"] = $shortDescription;
        }

        // Product URL (locale-aware)
        if (isset($product['full_url']) && is_string($product['full_url']) && $product['full_url'] !== '') {
            $result["productUrl_{$locale}"] = $product['full_url'];
        }

        // Categories (locale-aware)
        $categories = $this->buildHierarchicalCategories($product);
        if (!empty($categories)) {
            $result["categories_{$locale}"] = $categories;

            $flatCategories = AdapterUtils::splitCategoryLevels($categories);
            if (!empty($flatCategories)) {
                $result["categoriesFlat_{$locale}"] = $flatCategories;
            }
        }

        $categoryDefault = $this->extractDefaultCategory($product);
        if ($categoryDefault !== null) {
            $result["categoryDefault_{$locale}"] = $categoryDefault;
        }
    }

    /**
     * Resolve the response key from Magento GraphQL data.
     *
     * @param array<string, mixed> $data
     * @return string|null
     */
    private function resolveResponseKey(array $data): ?string
    {
        if (isset($data['bradProducts'])) {
            return 'bradProducts';
        }

        if (isset($data['products'])) {
            return 'products';
        }

        return null;
    }

    /**
     * Process attributes into flat feature_ fields, nested features array, and brand.
     *
     * - code=manufacturer → extracted as `brand_{locale}`
     * - ALL non-special attributes → flat `feature_{code}_{locale}` field for text search (v1 searched all attributes)
     * - is_filterable=true → also added to nested `features` array for filtering/aggregations
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $product
     */
    private function processAttributes(array &$result, array $product, string $locale): void
    {
        if (!isset($product['attributes']) || !is_array($product['attributes'])) {
            return;
        }

        $features = [];

        foreach ($product['attributes'] as $attr) {
            if (!is_array($attr) || !isset($attr['code'], $attr['value'])) {
                continue;
            }

            $code = (string) $attr['code'];
            $value = (string) $attr['value'];

            if ($code === '' || $value === '') {
                continue;
            }

            // Brand extraction from manufacturer (locale-aware)
            // Also falls through to create feature_manufacturer_{locale} for aggregations
            if ($code === 'manufacturer') {
                $result["brand_{$locale}"] = $value;
            }

            // Product identifiers — top-level fields, no locale suffix (searchable alongside sku)
            if ($code === 'mpn') {
                $result['mpn'] = $value;
                continue;
            }
            if ($code === 'barcode') {
                $result['barcode'] = $value;
                continue;
            }
            if ($code === 'mpn_without_symbols') {
                $result['mpn_without_symbols'] = $value;
                continue;
            }

            // Name components — top-level fields, no locale suffix
            if ($code === 'beginning_of_product_nam') {
                $result['nameShort'] = $value;
                continue;
            }

            $isFilterable = (bool) ($attr['is_filterable'] ?? false);

            // Flat field for text search with locale suffix (all attributes, matching v1 behavior)
            $result["feature_{$code}_{$locale}"] = $value;

            // Nested array for filtering/aggregations (filterable attributes)
            if ($isFilterable) {
                $features[] = [
                    'name' => $code,
                    'value' => $value,
                ];
            }
        }

        if (!empty($features)) {
            $result['features'] = $features;
        }
    }

    /**
     * Extract pricing from Magento calculated_price structure.
     *
     * @param array<string, mixed> $product
     * @return ProductPricing
     */
    private function extractPricing(array $product): ProductPricing
    {
        $price = (float) (AdapterUtils::getNestedValue(
            $product,
            ['calculated_price', 'minimum_price', 'final_price', 'value']
        ) ?? 0);

        $priceTaxExcluded = (float) (AdapterUtils::getNestedValue(
            $product,
            ['calculated_price', 'minimum_price', 'final_price_excl_tax', 'value']
        ) ?? $price);

        $basePrice = (float) (AdapterUtils::getNestedValue(
            $product,
            ['calculated_price', 'minimum_price', 'regular_price', 'value']
        ) ?? $price);

        // No regular_price_excl_tax from the API; derive it via the final-price tax ratio.
        $taxRatio = $price > 0.0 ? $priceTaxExcluded / $price : 1.0;
        $basePriceTaxExcluded = $basePrice * $taxRatio;

        return new ProductPricing(
            price: $price,
            basePrice: $basePrice,
            priceTaxExcluded: $priceTaxExcluded,
            basePriceTaxExcluded: $basePriceTaxExcluded,
        );
    }

    /**
     * Extract image URL from Magento image_optimized or image field.
     *
     * @param array<string, mixed> $product
     * @return ImageUrl
     */
    private function extractImageUrl(array $product): ImageUrl
    {
        $url = null;

        // Try image_optimized first (single string URL)
        if (isset($product['image_optimized']) && is_string($product['image_optimized']) && $product['image_optimized'] !== '') {
            $url = $product['image_optimized'];
        }

        // Fallback to nested image.url
        if ($url === null) {
            $url = AdapterUtils::extractNestedImageUrl($product, 'image');
        }

        // Fallback to small_image.url
        if ($url === null) {
            $url = AdapterUtils::extractNestedImageUrl($product, 'small_image');
        }

        if ($url === null) {
            throw new ValidationException("Product image URL is required");
        }

        return new ImageUrl(
            small: $url,
            medium: $url
        );
    }

    /**
     * Extract stock status.
     *
     * @param array<string, mixed> $product
     * @return bool
     */
    private function extractInStock(array $product): bool
    {
        if (isset($product['is_in_stock'])) {
            return (bool) $product['is_in_stock'];
        }

        if (isset($product['stock_status']) && is_string($product['stock_status'])) {
            return $product['stock_status'] === 'IN_STOCK';
        }

        return false;
    }

    /**
     * Extract and clean an HTML field (description, short_description).
     *
     * @param array<string, mixed> $product
     * @param string $field
     * @return string|null
     */
    private function extractHtmlField(array $product, string $field): ?string
    {
        $html = AdapterUtils::getNestedValue($product, [$field, 'html']);
        if ($html !== null && is_string($html) && $html !== '') {
            return strip_tags($html);
        }

        return null;
    }

    /**
     * Build hierarchical category paths.
     *
     * @param array<string, mixed> $product
     * @return array<int, string>
     */
    private function buildHierarchicalCategories(array $product): array
    {
        if (!isset($product['categories']) || !is_array($product['categories'])) {
            return [];
        }

        $idToName = [];
        foreach ($product['categories'] as $cat) {
            if (is_array($cat) && isset($cat['id'], $cat['name'])) {
                $idToName[(string) $cat['id']] = $cat['name'];
            }
        }

        if (empty($idToName)) {
            return [];
        }

        $paths = [];
        foreach ($product['categories'] as $cat) {
            if (!is_array($cat) || !isset($cat['path'], $cat['name'])) {
                continue;
            }

            $pathIds = explode('/', $cat['path']);
            $pathNames = [];

            foreach ($pathIds as $id) {
                if (isset($idToName[$id])) {
                    $pathNames[] = $idToName[$id];
                }
            }

            if (!empty($pathNames)) {
                $paths[] = implode(' > ', $pathNames);
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Extract default/primary category (deepest level).
     *
     * @param array<string, mixed> $product
     * @return string|null
     */
    private function extractDefaultCategory(array $product): ?string
    {
        if (!isset($product['categories']) || !is_array($product['categories'])) {
            return null;
        }

        $defaultCategory = null;
        $highestLevel = -1;

        foreach ($product['categories'] as $cat) {
            if (!is_array($cat) || !isset($cat['name'], $cat['level'])) {
                continue;
            }

            $level = (int) $cat['level'];
            if ($level > $highestLevel) {
                $highestLevel = $level;
                $defaultCategory = $cat['name'];
            }
        }

        return $defaultCategory;
    }

    /**
     * Get required field with validation.
     *
     * @param array<string, mixed> $data
     * @param string $field
     * @return string
     */
    private function getRequiredField(array $data, string $field): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            throw new ValidationException("Required field '{$field}' is missing from Magento data");
        }

        return (string) $data[$field];
    }
}
