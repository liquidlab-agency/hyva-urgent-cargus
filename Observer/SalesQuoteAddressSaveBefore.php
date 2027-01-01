<?php

/**
 * Copyright © - LiquidLab Agency - All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Liquidlab\HyvaCargus\Observer;

use Liquidlab\HyvaCargus\Model\PickupAddress;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote\Address;
use Psr\Log\LoggerInterface;

class SalesQuoteAddressSaveBefore implements ObserverInterface
{
    public function __construct(
        private readonly PickupAddress $pickupAddress,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * The shipping method can change in many places, so the cart address is checked when it is saved.
     * The cart's own save event is not enough: it is skipped when only the address has changed.
     */
    public function execute(Observer $observer): void
    {
        try {
            /** @var Address $address */
            $address = $observer->getData('quote_address');
            if ($address->getAddressType() !== Address::ADDRESS_TYPE_SHIPPING) {
                return;
            }

            $this->pickupAddress->releaseFromQuote($address);

            if ($address->getPudoId() && !$this->pickupAddress->isPickupMethod($address->getShippingMethod())) {
                $address->setPudoId(null);
            }
        } catch (\Exception $e) {
            $this->logger->error('HyvaCargus SalesQuoteAddressSaveBefore: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}
