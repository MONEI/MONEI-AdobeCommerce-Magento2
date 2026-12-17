<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Agent;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Cms\Api\GetPageByIdentifierInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Directory\Model\AllowedCountries;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Monei\MoneiPayment\Service\Logger;
use RuntimeException;
use Throwable;

/**
 * The public product feed of a store view (contract "Product feed"): gzipped JSON Lines, one OpenAI product
 * object per line, for each product that the quote sells.
 *
 * The built file is kept 60 s per store view and mode, and a stale copy 5 min for the requests that come while
 * another request rebuilds it. Agent sales are checked before the cache is read.
 */
class AgentFeed
{
    public const FILE = 'monei-agent-feed.jsonl.gz';

    private const FRESH = 60;
    private const STALE = 300;

    /** Magento's default privacy page; the luma footer links to it */
    private const PRIVACY_PAGE = 'privacy-policy-cookie-restriction-mode';

    /** Magento has no terms page: a merchant who adds a CMS page with this URL key gets `seller_tos` */
    private const TERMS_PAGE = 'terms-and-conditions';

    /**
     * @var AgentRegistration
     */
    private AgentRegistration $registration;

    /**
     * @var AgentCatalog
     */
    private AgentCatalog $catalog;

    /**
     * @var CacheInterface
     */
    private CacheInterface $cache;

    /**
     * @var LockManagerInterface
     */
    private LockManagerInterface $locks;

    /**
     * @var CollectionFactory
     */
    private CollectionFactory $products;

    /**
     * @var Configurable
     */
    private Configurable $configurable;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var GuestPrice
     */
    private GuestPrice $guestPrice;

    /**
     * @var MediaConfig
     */
    private MediaConfig $mediaConfig;

    /**
     * @var AllowedCountries
     */
    private AllowedCountries $allowedCountries;

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfig;

    /**
     * @var GetPageByIdentifierInterface
     */
    private GetPageByIdentifierInterface $pages;

    /**
     * @var Logger
     */
    private Logger $logger;

    /**
     * @param AgentRegistration $registration
     * @param AgentCatalog $catalog
     * @param CacheInterface $cache
     * @param LockManagerInterface $locks
     * @param CollectionFactory $products
     * @param Configurable $configurable
     * @param StoreManagerInterface $storeManager
     * @param GuestPrice $guestPrice
     * @param MediaConfig $mediaConfig
     * @param AllowedCountries $allowedCountries
     * @param ScopeConfigInterface $scopeConfig
     * @param GetPageByIdentifierInterface $pages
     * @param Logger $logger
     */
    public function __construct(
        AgentRegistration $registration,
        AgentCatalog $catalog,
        CacheInterface $cache,
        LockManagerInterface $locks,
        CollectionFactory $products,
        Configurable $configurable,
        StoreManagerInterface $storeManager,
        GuestPrice $guestPrice,
        MediaConfig $mediaConfig,
        AllowedCountries $allowedCountries,
        ScopeConfigInterface $scopeConfig,
        GetPageByIdentifierInterface $pages,
        Logger $logger
    ) {
        $this->registration = $registration;
        $this->catalog = $catalog;
        $this->cache = $cache;
        $this->locks = $locks;
        $this->products = $products;
        $this->configurable = $configurable;
        $this->storeManager = $storeManager;
        $this->guestPrice = $guestPrice;
        $this->mediaConfig = $mediaConfig;
        $this->allowedCountries = $allowedCountries;
        $this->scopeConfig = $scopeConfig;
        $this->pages = $pages;
        $this->logger = $logger;
    }

    /**
     * Answer a request for the feed file
     *
     * @param string $method The HTTP method
     * @param int $storeId The store view of the request URL
     * @return array{status: int, headers: array<string, string>, body: string} HEAD gets the GET headers, no body
     */
    public function answer(string $method, int $storeId): array
    {
        $answer = $method === 'GET' || $method === 'HEAD'
            ? $this->get($storeId)
            : self::refusal(405, 'method', ['Allow' => 'GET, HEAD']);
        if ($method === 'HEAD') {
            $answer['body'] = '';
        }

        return $answer;
    }

    /**
     * Answer a GET
     *
     * @param int $storeId
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function get(int $storeId): array
    {
        ['mode' => $mode, 'registration' => $state, 'enabled' => $enabled] = $this->registration->selling($storeId);
        if (!$enabled) {
            return self::refusal(404, 'not_found');
        }
        $gzip = $this->file($storeId, $mode, 'https://' . $state['host'] . $state['installPrefix'] . '/');
        if ($gzip === null) {
            return self::refusal(503, 'unavailable', ['Retry-After' => '1']);
        }

        return [
            'status' => 200,
            'headers' => [
                'Content-Type' => 'application/gzip',
                'Content-Length' => (string) strlen($gzip),
                'Cache-Control' => 'public, max-age=60',
            ],
            'body' => $gzip,
        ];
    }

    /**
     * Get the gzip file from the cache, or build it when no other request does
     *
     * @param int $storeId
     * @param string $mode
     * @param string $homeUrl The store view's base URL, as the AgentShop registered it
     * @return string|null Null while another request builds it, or the build failed, and no stale copy is left
     */
    private function file(int $storeId, string $mode, string $homeUrl): ?string
    {
        $key = 'monei_agent_feed_' . $storeId . '_' . $mode;
        $cached = $this->cache->load($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        if (!$this->locks->lock($key, 0)) {
            return $this->stale($key);
        }
        try {
            $cached = $this->cache->load($key);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
            $lines = '';
            foreach ($this->rows($storeId, $homeUrl) as $row) {
                $line = json_encode(
                    $row,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
                );
                if ($line !== false) {
                    $lines .= $line . "\n";
                }
            }
            $gzip = (string) gzencode($lines);
            $tags = [AgentRegistration::FEED_CACHE_TAG];
            $this->cache->save($gzip, $key . '_stale', $tags, self::STALE);
            $this->cache->save($gzip, $key, $tags, self::FRESH);

            return $gzip;
        } catch (Throwable $e) {
            $this->logger->error('[Agent] Feed build failed', ['storeId' => $storeId, 'error' => $e->getMessage()]);

            return $this->stale($key);
        } finally {
            $this->locks->unlock($key);
        }
    }

    /**
     * Get the stale copy of a feed file
     *
     * @param string $key
     * @return string|null
     */
    private function stale(string $key): ?string
    {
        $stale = $this->cache->load($key . '_stale');

        return is_string($stale) && $stale !== '' ? $stale : null;
    }

    /**
     * Build the row of each product that the quote sells
     *
     * @param int $storeId
     * @param string $homeUrl
     * @return array[]
     */
    private function rows(int $storeId, string $homeUrl): array
    {
        /** @var Store $store */
        $store = $this->storeManager->getStore($storeId);
        $currency = (string) $store->getBaseCurrencyCode();
        if (in_array($currency, AgentCatalog::REFUSED_CURRENCIES, true)) {
            return [];
        }
        $sellerName = (string) $store->getFrontendName();
        $seller = ['seller_name' => $sellerName, 'seller_url' => $homeUrl];
        $privacy = $this->pageUrl(self::PRIVACY_PAGE, $storeId, $homeUrl);
        if ($privacy !== null) {
            $seller['seller_privacy_policy'] = $privacy;
        }
        $terms = $this->pageUrl(self::TERMS_PAGE, $storeId, $homeUrl);
        if ($terms !== null) {
            $seller['seller_tos'] = $terms;
        }
        $market = [
            'target_countries' => array_values(
                $this->allowedCountries->getAllowedCountries(ScopeInterface::SCOPE_STORE, $storeId)
            ),
            'store_country' => (string) ($this->scopeConfig->getValue(
                'general/store_information/country_id',
                ScopeInterface::SCOPE_STORE,
                $storeId
            ) ?: $this->scopeConfig->getValue('general/country/default', ScopeInterface::SCOPE_STORE, $storeId)),
        ];

        $collection = $this->products->create();
        $collection->setStoreId($storeId);
        $collection->addWebsiteFilter([(int) $store->getWebsiteId()]);
        $collection->addAttributeToFilter('type_id', ['in' => [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL]]);
        $ids = array_map('intval', $collection->getAllIds());
        sort($ids);

        $rows = [];
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $found = $this->catalog->product((string) $id, $storeId);
                $row = $found !== null
                    ? $this->row($found['product'], $found['parent'], $storeId, $currency, $sellerName)
                    : null;
            } catch (Throwable $e) {
                // One broken product must not take the whole feed down.
                $this->logger->error('[Agent] Feed row skipped', ['productId' => $id, 'error' => $e->getMessage()]);
                $row = null;
                $failed++;
            }
            if ($row !== null) {
                $rows[] = $row + $seller + $market;
            }
        }
        if ($failed > count($rows)) {
            // Most rows failing is a broken build, not broken products: keep the stale copy.
            throw new RuntimeException($failed . ' feed rows failed');
        }

        return $rows;
    }

    /**
     * Build the product fields of one row
     *
     * A configurable child is "Not Visible Individually", so its URL is its parent's, and with no image of its own it
     * shows its parent's image.
     *
     * @param Product $item
     * @param Product|null $parent
     * @param int $storeId
     * @param string $currency
     * @param string $sellerName The brand of a product with no manufacturer
     * @return array|null Null for an item with no URL, no image or no price
     */
    private function row(Product $item, ?Product $parent, int $storeId, string $currency, string $sellerName): ?array
    {
        $url = (string) ($parent ?? $item)->getProductUrl();
        $image = self::image($item) ?? ($parent !== null ? self::image($parent) : null);
        $prices = $this->prices($item, $storeId, $currency);
        if ($url === '' || $image === null || $prices === null) {
            return null;
        }
        $title = (string) $item->getName();
        $description = self::text((string) ($item->getDescription() ?: $item->getShortDescription()));
        $brand = $item->getData('manufacturer') ? $item->getAttributeText('manufacturer') : null;

        $row = [
            'item_id' => (string) $item->getId(),
            'title' => $title,
            'description' => $description !== '' ? $description : $title,
            'brand' => is_string($brand) && $brand !== '' ? $brand : $sellerName,
            'url' => $url,
            'image_url' => $this->mediaConfig->getMediaUrl($image),
            'availability' => $item->isSalable() ? 'in_stock' : 'out_of_stock',
        ] + $prices;
        if ($parent !== null) {
            $row['group_id'] = (string) $parent->getId();
            $row['listing_has_variations'] = true;
            $row['variant_dict'] = (object) $this->variant($item, $parent);
        }

        return $row;
    }

    /**
     * Get the price fields (contract price rules) from the guest prices in the base currency
     *
     * Not the price info amounts: they are in the display currency, and the quote charges the base currency.
     *
     * @param Product $item
     * @param int $storeId
     * @param string $currency
     * @return array{price: string, sale_price?: string}|null Null when the active price is 0 or less
     */
    private function prices(Product $item, int $storeId, string $currency): ?array
    {
        ['active' => $active, 'regular' => $regular] = $this->guestPrice->cents($item, $storeId);
        if ($active <= 0) {
            return null;
        }
        if ($regular <= $active) {
            return ['price' => self::money($active, $currency)];
        }

        return ['price' => self::money($regular, $currency), 'sale_price' => self::money($active, $currency)];
    }

    /**
     * Map each option label of the parent to the child's value label
     *
     * @param Product $item
     * @param Product $parent
     * @return array<string, string>
     */
    private function variant(Product $item, Product $parent): array
    {
        $choice = [];
        foreach ($this->configurable->getConfigurableAttributesAsArray($parent) as $attribute) {
            $label = (string) ($attribute['label'] ?: $attribute['store_label']);
            foreach ($attribute['values'] as $value) {
                if ((string) $value['value_index'] === (string) $item->getData($attribute['attribute_code'])) {
                    $choice[$label] = (string) $value['label'];
                }
            }
        }

        return $choice;
    }

    /**
     * Get the URL of an active CMS page of the store view
     *
     * @param string $identifier
     * @param int $storeId
     * @param string $homeUrl
     * @return string|null
     */
    private function pageUrl(string $identifier, int $storeId, string $homeUrl): ?string
    {
        try {
            $page = $this->pages->execute($identifier, $storeId);
        } catch (NoSuchEntityException $e) {
            return null;
        }

        return $page->isActive() ? $homeUrl . $page->getIdentifier() : null;
    }

    /**
     * Get the main image file of a product
     *
     * @param Product $product
     * @return string|null
     */
    private static function image(Product $product): ?string
    {
        $file = (string) $product->getImage();

        return $file !== '' && $file !== 'no_selection' ? $file : null;
    }

    /**
     * Turn a description's HTML into one line of plain text
     *
     * @param string $html
     * @return string
     */
    private static function text(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Format cents as the feed's major-unit amount and currency
     *
     * @param int $cents
     * @param string $currency
     * @return string
     */
    private static function money(int $cents, string $currency): string
    {
        return number_format($cents / 100, 2, '.', '') . ' ' . $currency;
    }

    /**
     * Build a refusal: never kept by a cache
     *
     * @param int $status
     * @param string $error
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function refusal(int $status, string $error, array $headers = []): array
    {
        $body = (string) json_encode(['error' => $error]);

        return [
            'status' => $status,
            'headers' => $headers + [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Content-Length' => (string) strlen($body),
                'Cache-Control' => 'no-store',
            ],
            'body' => $body,
        ];
    }
}
