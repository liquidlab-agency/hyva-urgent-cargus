<?php

/**
 * Copyright © - LiquidLab Agency - All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Liquidlab\HyvaCargus\Model;

use Magento\Checkout\Model\Session as SessionCheckout;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote\Address;
use Urgent\CargusShipGo\Api\Data\PudoInterface;
use Urgent\CargusShipGo\Api\PudoRepositoryInterface;

/**
 * The cart keeps the customer's own address; the pickup point's address only goes on the order.
 * Carts saved by version 1.0.3 and older may still hold a point's address, which is taken off here.
 */
class PickupAddress
{
    public const SELECTION_SESSION_KEY = 'cargus_selected_pudo_point';
    private const ORIGINAL_SESSION_KEY = 'original_shipping_address';

    public function __construct(
        private readonly SessionCheckout $sessionCheckout,
        private readonly PudoRepositoryInterface $pudoRepository
    ) {
    }

    public function isPickupMethod(?string $shippingMethod): bool
    {
        return str_contains((string)$shippingMethod, 'cargus_shipandgo');
    }

    /**
     * Give a cart address that holds a pickup point's data the customer's own data again.
     * When the session no longer has it, the fields are emptied, so the customer has to fill them in.
     */
    public function releaseFromQuote(Address $address): void
    {
        if (!$this->holdsPickupPoint($address)) {
            return;
        }

        $original = (array)$this->sessionCheckout->getData(self::ORIGINAL_SESSION_KEY);
        // Null, not an empty string: the base module then puts the customer's name on the AWB.
        $address->setCompany($original['company'] ?? null);
        $address->setStreet($original['street'] ?? []);
        $address->setCity($original['city'] ?? '');
        $address->setPostcode($original['postcode'] ?? '');
        $this->sessionCheckout->unsetData(self::ORIGINAL_SESSION_KEY);
    }

    public function getPoint(int $pudoId): ?PudoInterface
    {
        try {
            return $this->pudoRepository->getByPudoId($pudoId);
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    /**
     * Those versions set the point's name as the company, together with its id.
     */
    private function holdsPickupPoint(Address $address): bool
    {
        $pudoId = (int)$address->getPudoId();
        $company = (string)$address->getCompany();

        return $pudoId && $company !== '' && $company === $this->getPointName($pudoId);
    }

    private function getPointName(int $pudoId): string
    {
        $selection = $this->sessionCheckout->getData(self::SELECTION_SESSION_KEY);
        if (is_array($selection) && (int)($selection['pudo_id'] ?? 0) === $pudoId) {
            return (string)($selection['name'] ?? '');
        }

        return (string)$this->getPoint($pudoId)?->getName();
    }
}
