<?php
/**
 * Copyright © - LiquidLab Agency
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Liquidlab\HyvaCargus\Observer;

use Liquidlab\HyvaCargus\Model\PickupAddress;
use Magento\Checkout\Model\Session as SessionCheckout;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Urgent\Base\Api\CountyRepositoryInterface;
use Urgent\CargusShipGo\Api\Data\PudoInterface;

class SalesModelServiceQuoteSubmitBefore implements ObserverInterface
{
    public function __construct(
        private readonly SessionCheckout $sessionCheckout,
        private readonly LoggerInterface $logger,
        private readonly PickupAddress $pickupAddress,
        private readonly CountyRepositoryInterface $countyRepository
    ) {
    }

    /**
     * Put the chosen pickup point on the order's shipping address. The cart address is not changed,
     * so it still holds the customer's own address if the order is not paid and the cart comes back.
     * 
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            /** @var Quote $quote */
            $quote = $observer->getData('quote');
            /** @var Order $order */
            $order = $observer->getData('order');

            if (!$quote || !$order) {
                return;
            }

            $quoteAddress = $quote->getShippingAddress();
            $orderAddress = $order->getShippingAddress();
            if (!$orderAddress || !$this->pickupAddress->isPickupMethod($quoteAddress->getShippingMethod())) {
                return;
            }

            // Only a point chosen in this checkout: other checkouts keep their own handling.
            $pudoData = $this->sessionCheckout->getData(PickupAddress::SELECTION_SESSION_KEY);
            if (empty($pudoData['pudo_id'])) {
                return;
            }

            $quotePudoId = (int)$quoteAddress->getPudoId();
            if ($quotePudoId && $quotePudoId !== (int)$pudoData['pudo_id']) {
                return;
            }

            $this->updateShippingAddressWithPudoData($orderAddress, $pudoData);

        } catch (\Exception $e) {
            $this->logger->error('HyvaCargus Observer: Failed to update shipping address with PUDO data: ' . $e->getMessage(), [
                'exception' => $e
            ]);
        }
    }

    /**
     * Write the pickup point's name, address and id on the order address
     * 
     * @param \Magento\Sales\Api\Data\OrderAddressInterface $shippingAddress
     * @param array $pudoData
     * @return void
     */
    private function updateShippingAddressWithPudoData($shippingAddress, array $pudoData): void
    {
        // Parse PUDO address if it's a full address string
        $addressParts = $this->parsePudoAddress($pudoData['address'] ?? '');
        // Fills in what the address string lacks, so no part of the customer's own address stays on the order.
        $point = $this->pickupAddress->getPoint((int)$pudoData['pudo_id']);

        // Update shipping address with PUDO details
        $shippingAddress->setCompany($pudoData['name'] ?? 'PUDO Point');
        
        // Set street address
        if (!empty($addressParts['street'])) {
            $shippingAddress->setStreet([$addressParts['street']]);
        } elseif (!empty($pudoData['address'])) {
            $shippingAddress->setStreet([$pudoData['address']]);
        } elseif ($point) {
            $shippingAddress->setStreet([trim($point->getStreetName() . ' ' . $point->getStreetNo())]);
        }

        // Set city
        if (!empty($addressParts['city'])) {
            $shippingAddress->setCity($addressParts['city']);
        } elseif ($point) {
            $shippingAddress->setCity($point->getCity());
        }

        $shippingAddress->setPostcode($addressParts['postal_code'] ?: (string)$point?->getPostalCode());

        if ($point) {
            $this->setPointCounty($shippingAddress, $point);
        }

        $shippingAddress->setPudoId((int)$pudoData['pudo_id']);
    }

    /**
     * The base module books the AWB to the order address's county, so it has to be the point's.
     *
     * @param \Magento\Sales\Api\Data\OrderAddressInterface $shippingAddress
     * @param PudoInterface $point
     * @return void
     */
    private function setPointCounty($shippingAddress, PudoInterface $point): void
    {
        if ($shippingAddress->getCountryId() !== 'RO') {
            return;
        }

        try {
            $county = $this->countyRepository->getByName($point->getCounty());
        } catch (NoSuchEntityException $e) {
            return;
        }

        // A county with no Magento region is left alone: the base module cannot make an AWB without a region id.
        if ($county->getRegionId()) {
            $shippingAddress->setRegionId($county->getRegionId());
            $shippingAddress->setRegion($county->getName());
        }
    }

    /**
     * Parse PUDO address string into components
     * Expected format: "CITY, Street Name, Nr. X, Postal Code"
     * 
     * @param string $address
     * @return array
     */
    private function parsePudoAddress(string $address): array
    {
        $result = [
            'city' => '',
            'street' => '',
            'postal_code' => ''
        ];

        if (empty($address)) {
            return $result;
        }

        try {
            // Split by comma and clean up parts
            $parts = array_map('trim', explode(',', $address));
            
            if (count($parts) >= 1) {
                $result['city'] = $parts[0];
            }
            
            if (count($parts) >= 2) {
                // Combine street parts (everything except first and last if postal code is present)
                $streetParts = array_slice($parts, 1);
                
                // Check if last part looks like a postal code (digits)
                $lastPart = end($streetParts);
                if (preg_match('/\b\d{6}\b/', $lastPart)) {
                    $result['postal_code'] = trim(preg_replace('/.*?(\d{6}).*/', '$1', $lastPart));
                    array_pop($streetParts); // Remove postal code from street parts
                }
                
                $result['street'] = implode(', ', $streetParts);
            }
            
        } catch (\Exception $e) {
            $this->logger->warning('HyvaCargus Observer: Failed to parse PUDO address: ' . $e->getMessage());
            $result['street'] = $address; // Fallback to full address
        }

        return $result;
    }
}