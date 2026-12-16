<?php

namespace Vilkas\Postnord\Service;

use Address;
use Carrier;
use Cart;
use Configuration;
use Country;
use Customer;
use Db;
use Exception;
use Order;
use OrderCarrier;
use PrestaShop\PrestaShop\Adapter\LegacyContext;
use PrestaShopException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Vilkas\Postnord\Client\PostnordClient;
use Vilkas\Postnord\Entity\VgPostnordBooking;
use Vilkas\Postnord\Entity\VgPostnordCartData;

class VgPostnordBookingService
{
    /** @var EntityManagerInterface */
    private $entityManager;

    /** @var TranslatorInterface */
    private $translator;

    /** @var LegacyContext */
    private $context;

    /** @var PostnordClient */
    private $client;

    /** @var array<int, true> orders whose label lock this request holds */
    private $heldLocks = [];

    public function __construct(EntityManagerInterface $entityManager, TranslatorInterface $translator, LegacyContext $context)
    {
        $this->entityManager = $entityManager;
        $this->translator    = $translator;
        $this->context       = $context;

        $this->client = new PostnordClient(
            Configuration::get('VG_POSTNORD_HOST'),
            Configuration::get('VG_POSTNORD_APIKEY')
        );
    }

    /**
     * Create a new 'blank' booking entity
     *
     * Grabs service point from cart data if it exists
     *
     * @throws Exception
     */
    public function createBlankBooking(int $id_order): VgPostnordBooking
    {
        $cartDataRepository = $this->entityManager->getRepository(VgPostnordCartData::class);
        $bookingRepository  = $this->entityManager->getRepository(VgPostnordBooking::class);

        $booking = new VgPostnordBooking();
        $order   = new Order($id_order);
        $carrier = new Carrier($order->id_carrier);

        // grab mandatory additional services from carrier settings
        $carrier_settings = json_decode(Configuration::get("VG_POSTNORD_CARRIER_SETTINGS"), true);
        $additional_service_codes = [];

        if (
            array_key_exists($carrier->id_reference, $carrier_settings)
        ) {
            $carrier_config = $carrier_settings[$carrier->id_reference];
            $additional_service_codes = \Vg_postnord::getCombinedServiceCodesForConfig($carrier_config);
        }
        $additional_service_codes = implode(",", $additional_service_codes);

        /** @var VgPostnordBooking $previousBooking */
        $previousBooking = $bookingRepository->findOneBy(["id_order" => $id_order], ["id" => "DESC"]);

        /** @var VgPostnordCartData $cartData */
        $cartData = $cartDataRepository->findOneBy(["id_order" => $id_order]);
        if ($cartData) {
            $booking
                ->setCartData($cartData)
                ->setServicepointid($cartData->getServicePointId())
                ->setServicePointData($cartData->getServicePointData())
            ;
        } else {
            // if cart data doesn't exist, copy service point & data from previous shipment (if exists)
            if ($previousBooking) {
                $booking
                    ->setServicepointid($previousBooking->getServicePointId())
                    ->setServicePointData($previousBooking->getServicePointData())
                ;
            }
        }

        if ($previousBooking) {
            $booking
                ->setParcelData($previousBooking->getParcelData())
                ->setCustomsDeclaration($previousBooking->hasCustomsDeclaration())
                ->setCustomsDeclarationData($previousBooking->getCustomsDeclarationData())
                ->setDetailedDescription($previousBooking->getDetailedDescription())
            ;
        } else {
            $booking->setParcelData($this->_generateDefaultParcelData());
        }

        $booking
            ->setIdOrder($id_order)
            ->setAdditionalServices($additional_service_codes)
        ;

        $this->entityManager->persist($booking);
        $this->entityManager->flush();

        return $booking;
    }

    /**
     * Run $callback while holding the order's label lock, so that only one request at a time picks, creates or
     * sends a booking for the order. Another request holding it, such as a second employee's, makes this fail at
     * once instead of waiting and then creating another shipment.
     *
     * Requests of one browser session already run one at a time, because of PrestaShop's session lock.
     *
     * @return mixed what $callback returns
     *
     * @throws Exception if the lock is held by another request
     */
    public function withOrderLock(int $id_order, callable $callback)
    {
        if (isset($this->heldLocks[$id_order])) {
            return $callback();
        }

        $db = Db::getInstance();
        $lock = $db->escape("vg_postnord_" . md5(_DB_NAME_ . _DB_PREFIX_) . "_order_" . $id_order);
        // not from PrestaShop's SQL cache
        if (!$db->getValue("SELECT GET_LOCK('" . $lock . "', 0)", false)) {
            $msg = $this->translator->trans("A label is already being fetched for this order. Wait a moment, then reload the order page.", [], "Modules.Vgpostnord.Service");
            throw new Exception($msg);
        }

        $this->heldLocks[$id_order] = true;
        try {
            return $callback();
        } finally {
            unset($this->heldLocks[$id_order]);
            try {
                $db->getValue("SELECT RELEASE_LOCK('" . $lock . "')", false);
            } catch (\Throwable $e) {
                // MySQL releases it when the connection closes; keep the exception that may be on its way out
            }
        }
    }

    /**
     * Send the booking to PostNord and save its label, unless that has already been done
     *
     * @throws Exception
     * @throws PrestaShopException
     * @throws ExceptionInterface
     */
    public function sendBookingAndGenerateLabel(VgPostnordBooking $booking): VgPostnordBooking
    {
        return $this->withOrderLock((int) $booking->getIdOrder(), function () use ($booking) {
            // another request may have sent the booking after this one loaded it
            $this->entityManager->refresh($booking);
            if ($booking->isFinalized() && $booking->hasLabel()) {
                return $booking;
            }
            if ($booking->getIdBookingExternal()) {
                $msg = $this->translator->trans("This booking was already sent to PostNord (booking id %id%), but its label couldn't be saved. To avoid a second shipment it can't be sent again: check the shipment with PostNord and, if needed, create a new booking.", ["%id%" => $booking->getIdBookingExternal()], "Modules.Vgpostnord.Service");
                throw new Exception($msg);
            }

            return $this->_sendBooking($booking);
        });
    }

    /**
     * @throws Exception
     * @throws PrestaShopException
     * @throws ExceptionInterface
     */
    private function _sendBooking(VgPostnordBooking $booking): VgPostnordBooking
    {
        $order    = new Order($booking->getIdOrder());
        $cart     = new Cart($order->id_cart);
        $customer = new Customer($cart->id_customer);
        $carrier  = new Carrier($order->id_carrier);

        $address_delivery = new Address($order->id_address_delivery);
        $customer_country = new Country($address_delivery->id_country);

        $carrier_settings = json_decode(Configuration::get("VG_POSTNORD_CARRIER_SETTINGS"), true);
        $carrier_config   = $carrier_settings[$carrier->id_reference];
        $service_code     = explode("_", $carrier_config["service_code_consigneecountry"])[0];

        $additional_service_codes = !empty($booking->getAdditionalServices()) ? explode(",", $booking->getAdditionalServices()) : [];

        $items = json_decode($booking->getParcelData(), true) ?? [];
        $totalGrossWeight = 0;
        foreach ($items as &$item) {
            $item["id"] = "0";
            $totalGrossWeight += (float) $item["grossWeight"];
        }
        unset($item);

        $detailedDescription    = json_decode($booking->getDetailedDescription(), true) ?? [];
        $customsDeclarationData = json_decode($booking->getCustomsDeclarationData(), true) ?? [];

        $customsTotalGrossWeight = $customsTotalValue = 0;
        foreach ($detailedDescription as $dd) {
            $customsTotalGrossWeight += (float) $dd["grossWeight"];
            $customsTotalValue       += (float) $dd["value"];
        }

        $order_data = [
            "id"                      => "0", // should we generate this or let PostNord handle?
            "basicServiceCode"        => $service_code,
            "additionalServiceCode"   => $additional_service_codes,
            "numberOfPackages"        => count($items),
            "totalGrossWeight"        => $totalGrossWeight,
            "items"                   => $items,
            "hasCustomsDeclaration"   => $booking->hasCustomsDeclaration(),
            "customsDeclarationData"  => $customsDeclarationData,
            "detailedDescription"     => $detailedDescription,
            "EORINumber"              => Configuration::get("VG_POSTNORD_EORI_NUMBER"),
            "customsTotalGrossWeight" => $customsTotalGrossWeight,
            "customsTotalValue"       => $customsTotalValue,
            "postalCharge"            => (float) $order->total_shipping_tax_incl,
            "orderCurrency"           => \Currency::getIsoCodeById($order->id_currency),
            "reference"               => $order->reference
        ];

        $return_address = json_decode(Configuration::get("VG_POSTNORD_RETURN_ADDRESS"), true);
        $service_point  = \Vg_postnord::decodeServicePointData($booking->getServicePointData());

        $shop_address = json_decode(Configuration::get("VG_POSTNORD_SHOP_ADDRESS"), true);
        $shop_address["shop_party_id"] = Configuration::get("VG_POSTNORD_PARTY_ID");

        $pickup_address = [];
        // add service point data if they are enabled for the carrier
        if ($carrier_config["enable_pickup_point_selection"] === "1") {
            // none if PostNord couldn't assign one when the order arrived without one, or if the order's carrier
            // was changed from one without service points
            if (empty($booking->getServicepointid())) {
                $this->_assignServicePoint($booking, $order, $address_delivery, $carrier_config);
            }
            // no details if PostNord couldn't be reached when the order was placed; details of another point are stale
            if (!$service_point || (string) ($service_point["servicePointId"] ?? "") !== (string) $booking->getServicepointid()) {
                $service_point = $this->_fetchServicePoint($booking, $customer_country->iso_code);
            }
            $pickup_address = [
                "servicePointId" => $booking->getServicepointid(),
                "name" => $service_point["name"],
                "visitingAddress" => $service_point["visitingAddress"]
            ];
        }

        $label_info = [
            "paperSize" => Configuration::get("VG_POSTNORD_LABEL_PAPER_SIZE", null, null, null, "A5")
        ];

        $response = $this->client->createBooking(
            $customer->email,
            $address_delivery,
            $order_data,
            $shop_address,
            $return_address,
            $customer_country->iso_code,
            $label_info,
            $pickup_address
        );

        $bookingResponse = $response["bookingResponse"] ?? [];
        $labelPrintout   = $response["labelPrintout"] ?? [];

        // save PostNord's booking id first: if the rest of the response can't be used, the booking must not be
        // sent again, as that would create another shipment
        if (!empty($bookingResponse["bookingId"])) {
            $booking->setIdBookingExternal($bookingResponse["bookingId"]);
            $this->entityManager->flush();
        }

        try {
            [$tracking_urls, $label_ids, $label_data] = $this->_readLabels($bookingResponse, $labelPrintout);
        } catch (\Throwable $e) {
            if (!$booking->getIdBookingExternal()) {
                throw $e;
            }
            $msg = $this->translator->trans("PostNord received the booking (booking id %id%), but its label couldn't be read (%msg%). To avoid a second shipment, this booking can't be sent again: check the shipment with PostNord and, if needed, create a new booking.", ["%id%" => $booking->getIdBookingExternal(), "%msg%" => $e->getMessage()], "Modules.Vgpostnord.Service");
            throw new Exception($msg, 0, $e);
        }

        $booking
            ->setTrackingUrl(json_encode($tracking_urls, JSON_UNESCAPED_SLASHES))
            ->setIdLabelExternal(json_encode($label_ids))
            ->setLabelData(json_encode($label_data))
            ->setFinalized(new \DateTime())
        ;
        // save now: PostNord has created the shipment, and nothing later in this request is sure to flush
        $this->entityManager->flush();

        // a retry would only show the saved label, so say what is left to do by hand
        try {
            $this->addTrackingCodesToOrderCarrier($order, $label_ids);
            $order->setCurrentState(Configuration::get("PS_OS_SHIPPING"), $this->context->getContext()->employee->id);
        } catch (\Throwable $e) {
            $msg = $this->translator->trans("The shipment was created and its label saved, but adding the tracking number or changing the order status failed: %msg%", ["%msg%" => $e->getMessage()], "Modules.Vgpostnord.Service");
            throw new Exception($msg, 0, $e);
        }

        if (Configuration::get('VG_POSTNORD_FETCH_BOTH')) {
            try {
                $this->getReturnLabel($booking);
            } catch (\Throwable $e) {
                $msg = $this->translator->trans("The shipment was created and its label saved, but fetching the return label failed: %msg%", ["%msg%" => $e->getMessage()], "Modules.Vgpostnord.Service");
                throw new Exception($msg, 0, $e);
            }
        }

        return $booking;
    }

    /**
     * Read the tracking URLs, parcel ids and label PDFs from PostNord's createBooking response
     *
     * @return array [tracking urls, parcel ids, base64 label PDFs]
     *
     * @throws Exception if a parcel failed or there are no labels
     */
    private function _readLabels(array $bookingResponse, array $labelPrintout): array
    {
        $urls = $bookingResponse["idInformation"][0]["urls"] ?? [];
        $tracking_urls = array_column(array_filter($urls, function ($url) {
            return ($url["type"] ?? null) === "TRACKING";
        }), "url");

        $label_ids = $label_data = [];
        foreach ($labelPrintout as $lp) {
            $item = $lp["itemIds"][0] ?? [];
            // the request may fail while the API still returns 200 OK,
            // so check the status field
            if (($item["status"] ?? null) === "FAIL") {
                if (isset($item["errorResponse"]["message"])) {
                    $msg = $this->translator->trans("createBooking returned status: 'FAIL'. Message: %msg%", ["%msg%" => $item["errorResponse"]["message"]], "Modules.Vgpostnord.Service");
                    throw new Exception($msg);
                }
                $msg = $this->translator->trans("createBooking returned status: 'FAIL'. Could not parse response further. See logs for details.", [], "Modules.Vgpostnord.Service");
                throw new Exception($msg);
            }
            if (empty($item["itemIds"]) || empty($lp["printout"]["data"])) {
                throw new Exception($this->translator->trans("A parcel's id or label is missing from PostNord's response.", [], "Modules.Vgpostnord.Service"));
            }
            $label_ids[]  = $item["itemIds"];
            $label_data[] = $lp["printout"]["data"];
        }

        if (empty($label_data)) {
            throw new Exception($this->translator->trans("PostNord's response has no labels.", [], "Modules.Vgpostnord.Service"));
        }

        return [$tracking_urls, $label_ids, $label_data];
    }

    /**
     * @param VgPostnordBooking $booking
     *
     * @return VgPostnordBooking
     *
     * @throws ExceptionInterface
     */
    public function getReturnLabel(VgPostnordBooking $booking): VgPostnordBooking
    {
        $label_info = [
            "paperSize" => Configuration::get("VG_POSTNORD_LABEL_PAPER_SIZE", null, null, null, "A5")
        ];

        $itemIds = json_decode($booking->getIdLabelExternal(), true);

        foreach ($itemIds as $id) {
            $response = $this->client->getReturnPDFLabelFromId(
                $id,
                $label_info
            );
            $data = array_values(array_filter($response['labelPrintout'] ?? [], function ($element) {
                return ($element['printout']['labelFormat'] ?? null) === 'PDF';
            }));
            if (empty($data[0]['printout']['data'])) {
                throw new Exception($this->translator->trans("PostNord's response has no PDF return label.", [], "Modules.Vgpostnord.Service"));
            }
            $returnLabel[] = $data[0]['printout']['data'];
        }
        if (!empty($returnLabel)) {
            $booking->setReturnLabelData(json_encode($returnLabel));
            $this->entityManager->flush();
        }

        return $booking;
    }

    /**
     * Give a booking without a service point the one chosen for the order's cart, or else the one nearest to the
     * delivery address, as the order gets when it arrives without one. The order's cart data gets it too, as the
     * order pages show the service point from there.
     *
     * The details are fetched by the caller, as for a booking whose saved details are missing.
     *
     * @throws Exception if PostNord returns an error or finds no service point
     * @throws ExceptionInterface
     */
    private function _assignServicePoint(VgPostnordBooking $booking, Order $order, Address $address, array $carrier_config): void
    {
        $repository = $this->entityManager->getRepository(VgPostnordCartData::class);
        // a row of the cart that isn't linked to an order holds the shopper's choice, if linking it failed
        $cartData = $booking->getCartData()
            ?: $repository->findOneBy(["id_order" => (int) $order->id])
            ?: $repository->findOneBy(["id_cart" => (int) $order->id_cart, "id_order" => null]);

        if ($cartData && $cartData->getServicePointId()) {
            $servicePointId = (string) $cartData->getServicePointId();
        } else {
            $servicePoint = \Vg_postnord::getNearestServicePointForAddress($this->client, $address, $carrier_config);
            if (isset($servicePoint["error"])) {
                $msg = $this->translator->trans("The order has no pickup point, and getting the one nearest to the delivery address from PostNord failed: %msg%", ["%msg%" => $servicePoint["error"]], "Modules.Vgpostnord.Service");
                throw new Exception($msg);
            }
            if (empty($servicePoint["servicePointId"])) {
                $msg = $this->translator->trans("The order has no pickup point, and PostNord found none near the delivery address. Check the delivery address.", [], "Modules.Vgpostnord.Service");
                throw new Exception($msg);
            }
            $servicePointId = (string) $servicePoint["servicePointId"];
        }

        if (!$cartData) {
            $cartData = (new VgPostnordCartData())->setIdCart((int) $order->id_cart);
            $this->entityManager->persist($cartData);
        }
        $cartData
            ->setIdOrder((int) $order->id)
            ->setServicePointId($servicePointId)
        ;

        $booking
            ->setServicepointid($servicePointId)
            ->setCartData($cartData)
        ;
        $this->entityManager->flush();
    }

    /**
     * Get the booking's service point details from PostNord and save them to the booking, and to its cart data if
     * that has none, which the shopper's order page shows
     *
     * @throws Exception if PostNord returns an error
     */
    private function _fetchServicePoint(VgPostnordBooking $booking, string $countryCode): array
    {
        $service_point = $this->client->getServicePointById([
            "countryCode" => $countryCode,
            "ids"         => $booking->getServicepointid()
        ]);
        if (isset($service_point["error"])) {
            $msg = $this->translator->trans("Could not get the service point's details from PostNord: %msg%", ["%msg%" => $service_point["error"]], "Modules.Vgpostnord.Service");
            throw new Exception($msg);
        }

        $booking->setServicePointData(json_encode($service_point));
        $cartData = $booking->getCartData();
        if (
            $cartData
            && $cartData->getServicePointId() === $booking->getServicepointid()
            && !\Vg_postnord::decodeServicePointData($cartData->getServicePointData())
        ) {
            $cartData->setServicePointData(json_encode($service_point));
        }
        $this->entityManager->flush();

        return $service_point;
    }

    private function _generateDefaultParcelData(): string
    {
        return json_encode(
            [
                [
                    "grossWeight" => null,
                    "height"      => null,
                    "width"       => null,
                    "length"      => null
                ]
            ]
        );
    }

    /**
     * Set the order's tracking number to the first parcel code of the new booking, replacing any earlier one
     *
     * The field holds one code: PrestaShop puts it in the carrier's tracking URL, and it is 64 characters long.
     * Every parcel's code stays in the booking and is listed on the order page.
     *
     * @throws PrestaShopException
     */
    private function addTrackingCodesToOrderCarrier(Order $order, array $tracking_codes)
    {
        if (empty($tracking_codes)) {
            return;
        }

        $orderCarrier = new OrderCarrier($order->getIdOrderCarrier());
        $orderCarrier->tracking_number = (string) reset($tracking_codes);
        $orderCarrier->save();
    }
}
