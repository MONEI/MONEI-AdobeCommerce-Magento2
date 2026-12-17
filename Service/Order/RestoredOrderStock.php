<?php

/**
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */

declare(strict_types=1);

namespace Monei\MoneiPayment\Service\Order;

use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockManagementInterface;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * Takes back the stock that Magento's cancel released, for a cancelled order that a payment restores.
 *
 * It undoes the cancel the way the cancel was made. With MSI (Magento_InventorySales enabled), the cancel placed an
 * order_canceled reservation with positive quantities, so this places an order_placed reservation with the same
 * quantities negated, as order placement does. MSI is optional: its classes are resolved by name, only when the
 * module is enabled. Without MSI, the cancel called backItemQty() under the conditions of the legacy
 * CancelOrderItemObserver, so this calls it with the negated quantity under the same conditions. Neither checks the
 * available quantity: the payment is taken, so the stock may go below zero.
 */
class RestoredOrderStock
{
    private const MSI_MODULE = 'Magento_InventorySales';
    private const PLACE_RESERVATIONS = 'Magento\InventorySalesApi\Api\PlaceReservationsForSalesEventInterface';
    private const ITEM_TO_SELL = 'Magento\InventorySalesApi\Api\Data\ItemToSellInterface';
    private const SALES_CHANNEL = 'Magento\InventorySalesApi\Api\Data\SalesChannelInterface';
    private const SALES_EVENT = 'Magento\InventorySalesApi\Api\Data\SalesEventInterface';
    private const SALES_EVENT_EXTENSION_FACTORY = 'Magento\InventorySalesApi\Api\Data\SalesEventExtensionFactory';
    private const ITEMS_TO_CANCEL = 'Magento\InventorySales\Model\GetItemsToCancelFromOrderItem';
    private const STOCK_BY_WEBSITE = 'Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface';
    private const STOCK_ITEM_DATA = 'Magento\InventorySalesApi\Model\GetStockItemDataInterface';
    private const RESERVATIONS_QTY = 'Magento\InventoryReservations\Model\ResourceModel\GetReservationsQuantity';
    private const STOCK_ITEM_CONFIG = 'Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface';

    /**
     * @var ModuleManager
     */
    private ModuleManager $moduleManager;

    /**
     * @var ObjectManagerInterface
     */
    private ObjectManagerInterface $objectManager;

    /**
     * @var StoreManagerInterface
     */
    private StoreManagerInterface $storeManager;

    /**
     * @var StockManagementInterface
     */
    private StockManagementInterface $stockManagement;

    /**
     * @var StockConfigurationInterface
     */
    private StockConfigurationInterface $stockConfiguration;

    /**
     * @var StockStateInterface
     */
    private StockStateInterface $stockState;

    /**
     * @param ModuleManager $moduleManager
     * @param ObjectManagerInterface $objectManager
     * @param StoreManagerInterface $storeManager
     * @param StockManagementInterface $stockManagement
     * @param StockConfigurationInterface $stockConfiguration
     * @param StockStateInterface $stockState
     */
    public function __construct(
        ModuleManager $moduleManager,
        ObjectManagerInterface $objectManager,
        StoreManagerInterface $storeManager,
        StockManagementInterface $stockManagement,
        StockConfigurationInterface $stockConfiguration,
        StockStateInterface $stockState
    ) {
        $this->moduleManager = $moduleManager;
        $this->objectManager = $objectManager;
        $this->storeManager = $storeManager;
        $this->stockManagement = $stockManagement;
        $this->stockConfiguration = $stockConfiguration;
        $this->stockState = $stockState;
    }

    /**
     * Collect the stock the cancel released
     *
     * Call it after the cancelled quantities are reset and before the order is invoiced: an invoiced quantity is no
     * longer one the cancel released.
     *
     * @param Order $order
     * @return array<int, array{sku: string, qty: float, productId: int|null}>
     */
    public function collect(Order $order): array
    {
        $rows = [];
        if ($this->isMsiEnabled()) {
            $itemsToCancel = $this->objectManager->get(self::ITEMS_TO_CANCEL);
            foreach ($order->getAllItems() as $item) {
                foreach ($itemsToCancel->execute($item) as $itemToSell) {
                    if ($itemToSell->getQuantity() > 0) {
                        $rows[] = [
                            'sku' => (string) $itemToSell->getSku(),
                            'qty' => (float) $itemToSell->getQuantity(),
                            'productId' => null,
                        ];
                    }
                }
            }

            return $rows;
        }

        if (!$this->stockConfiguration->getCanBackInStock($order->getStoreId())) {
            return [];
        }
        foreach ($order->getAllItems() as $item) {
            $qty = $item->getQtyOrdered() - max($item->getQtyShipped(), $item->getQtyInvoiced())
                - $item->getQtyCanceled();
            if ($item->getId() && $item->getProductId() && empty($item->getChildrenItems()) && $qty > 0) {
                $rows[] = [
                    'sku' => (string) $item->getSku(),
                    'qty' => (float) $qty,
                    'productId' => (int) $item->getProductId(),
                ];
            }
        }

        return $rows;
    }

    /**
     * Take back the collected stock
     *
     * @param Order $order
     * @param array<int, array{sku: string, qty: float, productId: int|null}> $rows The result of collect()
     * @return string[] The SKUs whose available quantity is now below zero
     */
    public function take(Order $order, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $websiteId = (int) $order->getStore()->getWebsiteId();

        return $this->isMsiEnabled()
            ? $this->placeReservations($order, $websiteId, $rows)
            : $this->deductLegacyStock($websiteId, $rows);
    }

    /**
     * Place an order_placed reservation with negated quantities, as order placement does
     *
     * @param Order $order
     * @param int $websiteId
     * @param array<int, array{sku: string, qty: float, productId: int|null}> $rows
     * @return string[]
     */
    private function placeReservations(Order $order, int $websiteId, array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->objectManager->create(self::ITEM_TO_SELL, ['sku' => $row['sku'], 'qty' => -$row['qty']]);
        }
        $salesChannel = $this->objectManager->create(self::SALES_CHANNEL, [
            'data' => ['type' => 'website', 'code' => $this->storeManager->getWebsite($websiteId)->getCode()],
        ]);
        $salesEvent = $this->objectManager->create(self::SALES_EVENT, [
            'type' => 'order_placed',
            'objectType' => 'order',
            'objectId' => (string) $order->getEntityId(),
        ]);
        $salesEvent->setExtensionAttributes($this->objectManager->get(self::SALES_EVENT_EXTENSION_FACTORY)->create([
            'data' => ['objectIncrementId' => (string) $order->getIncrementId()],
        ]));
        $this->objectManager->get(self::PLACE_RESERVATIONS)->execute($items, $salesChannel, $salesEvent);

        $oversold = [];
        try {
            $stockId = (int) $this->objectManager->get(self::STOCK_BY_WEBSITE)->execute($websiteId)->getStockId();
        } catch (Throwable $e) {
            return [];
        }
        // Not GetProductSalableQtyInterface: it answers 0 while the async index marks the SKU not salable, which it
        // does once the last unit sells. The reservations are read uncached: the frontend cache predates the placement.
        $stockItemData = $this->objectManager->get(self::STOCK_ITEM_DATA);
        $reservations = $this->objectManager->get(self::RESERVATIONS_QTY);
        $stockItemConfig = $this->objectManager->get(self::STOCK_ITEM_CONFIG);
        foreach ($rows as $row) {
            try {
                $data = $stockItemData->execute($row['sku'], $stockId);
                $config = $stockItemConfig->execute($row['sku'], $stockId);
                if ($data !== null && $config->isManageStock() && (float) $data['quantity']
                    + $reservations->execute($row['sku'], $stockId) - $config->getMinQty() < 0) {
                    $oversold[] = $row['sku'];
                }
            } catch (Throwable $e) {
                // A product without source items (stock not managed) has no salable quantity: it cannot be oversold.
                continue;
            }
        }

        return array_values(array_unique($oversold));
    }

    /**
     * Deduct the legacy stock with the negated quantity of the cancel's backItemQty()
     *
     * @param int $websiteId
     * @param array<int, array{sku: string, qty: float, productId: int|null}> $rows
     * @return string[]
     */
    private function deductLegacyStock(int $websiteId, array $rows): array
    {
        $oversold = [];
        foreach ($rows as $row) {
            $this->stockManagement->backItemQty($row['productId'], -$row['qty'], $websiteId);
            if ($this->stockState->getStockQty($row['productId'], $websiteId) < 0) {
                $oversold[] = $row['sku'];
            }
        }

        return array_values(array_unique($oversold));
    }

    /**
     * Check whether MSI handles the stock
     *
     * @return bool
     */
    private function isMsiEnabled(): bool
    {
        return (bool) $this->moduleManager->isEnabled(self::MSI_MODULE);
    }
}
