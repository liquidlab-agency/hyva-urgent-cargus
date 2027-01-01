<?php

/**
 * Copyright © - LiquidLab Agency - All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Liquidlab\HyvaCargus\Test\Unit;

use Hyva\Checkout\Model\Magewire\Component\EvaluationResultFactory;
use Liquidlab\HyvaCargus\Magewire\PudoPoint;
use Magento\Checkout\Model\Session as SessionCheckout;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address as QuoteAddress;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address as OrderAddress;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use Urgent\Base\Api\CountyRepositoryInterface;
use Urgent\Base\Api\Data\CountyInterface;
use Urgent\CargusShipGo\Api\Data\PudoInterface;
use Urgent\CargusShipGo\Api\PudoRepositoryInterface;
use Urgent\CargusShipGo\Model\PudoRepository;

/**
 * Walks a checkout through the component and through the observers the module registers.
 */
class CheckoutAddressTest extends TestCase
{
    private const PICKUP = 'cargus_shipandgo_cargus_shipandgo';
    private const COURIER = 'flatrate_flatrate';
    private const POINT_ID = 7;

    private const OWN = [
        'company' => 'Own Company',
        'street' => 'Home Street 1',
        'city' => 'Hometown',
        'postcode' => '654321',
    ];
    private const POINT = [
        'company' => 'Parcel Point 7',
        'street' => 'Parcel Street, Nr. 5',
        'city' => 'Lockertown',
        'postcode' => '123456',
    ];
    private const EMPTY = ['company' => '', 'street' => '', 'city' => '', 'postcode' => ''];
    private const LOCKER_REGION_ID = 20;

    private SessionCheckout $session;
    private QuoteAddress $address;
    private Quote $quote;
    private CartRepositoryInterface $quoteRepository;
    private PudoRepositoryInterface $pudoRepository;
    private CountyRepositoryInterface $countyRepository;
    private ?PudoPoint $component = null;
    private ?string $pointAddress = 'Lockertown, Parcel Street, Nr. 5, 123456';

    protected function setUp(): void
    {
        $this->address = new class extends QuoteAddress {
            public function __construct()
            {
            }

            public function getRegion()
            {
                // Core looks the name up in the database.
                return $this->getData('region');
            }
        };
        $this->address->addData(
            self::OWN + ['address_type' => 'shipping', 'country_id' => 'RO', 'region_id' => 10, 'region' => 'County']
        );

        $this->quote = new class extends Quote {
            public QuoteAddress $address;

            public function __construct()
            {
            }

            public function getShippingAddress()
            {
                return $this->address;
            }

            public function getAllShippingAddresses()
            {
                return [$this->address];
            }
        };
        $this->quote->address = $this->address;
        $this->session = new class extends SessionCheckout {
            public Quote $quote;
            private array $values = [];

            public function __construct()
            {
            }

            public function getQuote()
            {
                return $this->quote;
            }

            public function getData($key = '', $clear = false)
            {
                return $this->values[$key] ?? null;
            }

            public function setData($key, $value): void
            {
                $this->values[$key] = $value;
            }

            public function unsetData($key): void
            {
                unset($this->values[$key]);
            }
        };
        $this->session->quote = $this->quote;
        $this->quoteRepository = $this->createStub(CartRepositoryInterface::class);
        // Magento saves a changed address with the cart, even when the cart's own columns are unchanged.
        $this->quoteRepository->method('save')->willReturnCallback(function (): void {
            $this->dispatch('sales_quote_address_save_before', ['quote_address' => $this->address]);
        });

        // The concrete class: the base module's interface does not declare getByPudoId.
        $this->pudoRepository = $this->createStub(PudoRepository::class);
        $this->pudoRepository->method('getByPudoId')->willReturnCallback(function (int $id): PudoInterface {
            if ($id !== self::POINT_ID) {
                throw new NoSuchEntityException(__('Unknown point'));
            }
            $point = $this->createConfiguredStub(PudoInterface::class, [
                'getPudoId' => self::POINT_ID,
                'getName' => self::POINT['company'],
                'getAddress' => $this->pointAddress,
                'getCounty' => 'Locker County',
                'getCity' => self::POINT['city'],
                'getStreetName' => 'Parcel Street',
                'getStreetNo' => 'Nr. 5',
                'getPostalCode' => self::POINT['postcode'],
            ]);
            return $point;
        });

        $this->countyRepository = $this->createStub(CountyRepositoryInterface::class);
        $this->countyRepository->method('getByName')->willReturnCallback(function (string $name): CountyInterface {
            if ($name !== 'Locker County') {
                throw new NoSuchEntityException(__('Unknown county'));
            }
            $county = ['getName' => $name, 'getRegionId' => self::LOCKER_REGION_ID];
            return $this->createConfiguredStub(CountyInterface::class, $county);
        });
    }

    public function testPickingAPointKeepsTheCustomersAddressOnTheCart(): void
    {
        $this->pickPoint();

        $this->assertSame(self::OWN, $this->addressFields($this->address));
        $this->assertSame(self::POINT_ID, (int) $this->address->getPudoId());
    }

    public function testSwitchingToACourierLeavesNoPointOnTheCart(): void
    {
        $this->pickPoint();
        $this->chooseMethod(self::COURIER);

        $this->assertSame(self::OWN, $this->addressFields($this->address));
        $this->assertNull($this->address->getPudoId());
    }

    public function testCourierOrderAfterAPointGoesToTheCustomer(): void
    {
        $this->pickPoint();
        $this->chooseMethod(self::COURIER);
        $order = $this->placeOrder();

        $this->assertSame(self::OWN, $this->addressFields($order));
        $this->assertNull($order->getData('pudo_id'));
    }

    public function testPickupOrderGoesToThePoint(): void
    {
        $this->pickPoint();
        $order = $this->placeOrder();

        $this->assertSame(self::POINT, $this->addressFields($order));
        $this->assertSame(self::POINT_ID, (int) $order->getData('pudo_id'));
        $this->assertSame(self::LOCKER_REGION_ID, $order->getData('region_id'));
        $this->assertSame('Locker County', $order->getData('region'));
        $this->assertSame(10, $this->address->getData('region_id'));
    }

    public function testSelectionSurvivesSwitchingBackAndForth(): void
    {
        $this->pickPoint();
        $this->chooseMethod(self::COURIER);
        $this->chooseMethod(self::PICKUP);
        $this->component()->evaluateCompletion($this->createStub(EvaluationResultFactory::class));

        $this->assertSame(self::OWN, $this->addressFields($this->address));
        $this->assertSame(self::POINT_ID, (int) $this->address->getPudoId());
        $this->assertSame(self::POINT, $this->addressFields($this->placeOrder()));
    }

    public function testSelectionSurvivesAPageReload(): void
    {
        $this->pickPoint();
        $this->component = null;

        $this->assertSame((string) self::POINT_ID, $this->component()->pudoId);
        $this->assertSame(self::POINT, $this->addressFields($this->placeOrder()));
    }

    public function testAddressEditedAfterPickingAPointIsKept(): void
    {
        $edited = ['company' => '', 'street' => 'New Street 2', 'city' => 'Newtown', 'postcode' => '111111'];
        $this->pickPoint();
        $this->address->addData($edited);
        $this->quoteRepository->save($this->quote);
        $this->chooseMethod(self::COURIER);

        $this->assertSame($edited, $this->addressFields($this->address));
    }

    public function testClearingThePointRemovesItFromTheCart(): void
    {
        $this->pickPoint();
        $this->component()->clearPudoPoint();

        $this->assertSame(self::OWN, $this->addressFields($this->address));
        $this->assertNull($this->address->getPudoId());
        $this->assertSame(self::OWN, $this->addressFields($this->placeOrder()));
    }

    public function testCartReturnedFromAnUnpaidOrderStillHasTheCustomersAddress(): void
    {
        $this->pickPoint();
        $this->placeOrder();
        $this->chooseMethod(self::COURIER);

        $this->assertSame(self::OWN, $this->addressFields($this->address));
    }

    public function testCartSavedByAnOlderVersionGetsTheStoredAddressBack(): void
    {
        $this->leaveCartAsAnOlderVersionDid();
        $this->session->setData('original_shipping_address', ['street' => ['Home Street 1']] + self::OWN);
        $this->chooseMethod(self::COURIER);

        $this->assertSame(self::OWN, $this->addressFields($this->address));
        $this->assertNull($this->address->getPudoId());
    }

    public function testCartSavedByAnOlderVersionWithNothingStoredIsEmptied(): void
    {
        $this->leaveCartAsAnOlderVersionDid();
        $this->chooseMethod(self::COURIER);

        $this->assertSame(self::EMPTY, $this->addressFields($this->address));
        // The base module falls back to the customer's name on the AWB only when the company is null.
        $this->assertNull($this->address->getCompany());
        $this->assertSame('County', $this->address->getRegion());
        $this->assertNull($this->address->getPudoId());
    }

    public function testPointChosenInAnotherCheckoutIsLeftToThatCheckout(): void
    {
        $this->address->setShippingMethod(self::PICKUP);
        $this->address->setPudoId(self::POINT_ID);
        $order = $this->placeOrder();

        $this->assertSame(self::OWN, $this->addressFields($order));
    }

    public function testSelectionThatDiffersFromTheCartIsNotWrittenOnTheOrder(): void
    {
        $this->pickPoint();
        $this->address->setPudoId(9);
        $order = $this->placeOrder();

        $this->assertSame(self::OWN, $this->addressFields($order));
        $this->assertSame(9, (int) $order->getData('pudo_id'));
    }

    public function testPointAddressWithoutAPostcodeTakesThePointsPostcode(): void
    {
        $this->pointAddress = 'Lockertown, Parcel Street, Nr. 5';
        $this->pickPoint();

        $this->assertSame(self::POINT, $this->addressFields($this->placeOrder()));
    }

    public function testPointWithoutAFullAddressUsesItsStreetAndCity(): void
    {
        $this->pointAddress = null;
        $this->pickPoint();
        $order = $this->placeOrder();

        $this->assertSame(
            array_replace(self::POINT, ['street' => 'Parcel Street Nr. 5']),
            $this->addressFields($order)
        );
    }

    public function testCustomerWithALostSessionIsAskedToPickThePointAgain(): void
    {
        $this->pickPoint();
        $this->session->unsetData(PudoPoint::CARGUS_PUDO_SESSION_KEY);
        $this->component = null;

        $results = $this->createMock(EvaluationResultFactory::class);
        $results->expects($this->once())->method('createErrorMessageEvent');
        $results->expects($this->never())->method('createSuccess');
        $this->component()->evaluateCompletion($results);

        $this->assertSame(self::POINT_ID, (int) $this->address->getPudoId());
        $this->assertSame(self::POINT_ID, (int) $this->placeOrder()->getData('pudo_id'));
    }

    private function pickPoint(): void
    {
        $this->address->setShippingMethod(self::PICKUP);
        $this->component()->selectPudoPoint((string) self::POINT_ID);
    }

    private function chooseMethod(string $method): void
    {
        $this->address->setShippingMethod($method);
        $this->quoteRepository->save($this->quote);
    }

    private function component(): PudoPoint
    {
        if ($this->component === null) {
            $this->component = $this->build(PudoPoint::class);
            $this->component->mount();
        }

        return $this->component;
    }

    /**
     * What version 1.0.3 saved on the cart when a point was picked.
     */
    private function leaveCartAsAnOlderVersionDid(): void
    {
        $this->address->addData(self::POINT);
        $this->address->setShippingMethod(self::PICKUP);
        $this->address->setPudoId(self::POINT_ID);
    }

    /**
     * The order address is copied from the cart; the base module adds the point id for pickup orders.
     */
    private function placeOrder(): OrderAddress
    {
        $this->dispatch('checkout_submit_before', ['quote' => $this->quote]);

        $orderAddress = new class extends OrderAddress {
            public function __construct()
            {
            }
        };
        $orderAddress->addData($this->addressFields($this->address) + [
            'country_id' => $this->address->getData('country_id'),
            'region_id' => $this->address->getData('region_id'),
            'region' => $this->address->getData('region'),
        ]);
        if ($this->address->getShippingMethod() === self::PICKUP) {
            $orderAddress->setData('pudo_id', $this->address->getPudoId());
        }

        $order = new class extends Order {
            public OrderAddress $address;

            public function __construct()
            {
            }

            public function getShippingAddress()
            {
                return $this->address;
            }
        };
        $order->address = $orderAddress;

        $this->dispatch('sales_model_service_quote_submit_before', ['quote' => $this->quote, 'order' => $order]);

        return $orderAddress;
    }

    private function addressFields(QuoteAddress|OrderAddress $address): array
    {
        return [
            'company' => (string) $address->getCompany(),
            'street' => implode("\n", (array) $address->getStreet()),
            'city' => (string) $address->getCity(),
            'postcode' => (string) $address->getPostcode(),
        ];
    }

    private function dispatch(string $event, array $data): void
    {
        foreach (['etc/events.xml', 'etc/frontend/events.xml'] as $file) {
            $path = dirname(__DIR__, 2) . '/' . $file;
            if (!is_file($path)) {
                continue;
            }
            foreach (simplexml_load_file($path)->xpath("event[@name='$event']/observer") as $observer) {
                $this->build((string) $observer['instance'])->execute(new Observer($data));
            }
        }
    }

    /**
     * Creates a module class from its constructor types, with this checkout's session and repositories.
     */
    private function build(string $class): object
    {
        $services = [
            SessionCheckout::class => $this->session,
            CartRepositoryInterface::class => $this->quoteRepository,
            PudoRepositoryInterface::class => $this->pudoRepository,
            CountyRepositoryInterface::class => $this->countyRepository,
            LoggerInterface::class => new NullLogger(),
        ];

        $arguments = [];
        foreach ((new ReflectionClass($class))->getConstructor()->getParameters() as $parameter) {
            $type = $parameter->getType()->getName();
            $arguments[] = $services[$type]
                ?? (str_starts_with($type, 'Liquidlab\\') ? $this->build($type) : $this->createStub($type));
        }

        return new $class(...$arguments);
    }
}
