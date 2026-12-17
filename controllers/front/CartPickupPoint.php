<?php

declare(strict_types=1);

use Vilkas\Postnord\Client\PostnordClient;
use Vilkas\Postnord\Entity\VgPostnordCartData;
use Vilkas\Postnord\Repository\VgPostnordCartDataRepository;

class Vg_postnordCartPickupPointModuleFrontController extends ModuleFrontController
{
    /** @var PostnordClient */
    private $client;

    private $issuerCountry;

    /**
     * Handles various actions indicated by $_POST['action'].
     *
     * @throws Exception
     */
    public function initContent()
    {
        $this->ajax = true;
        parent::initContent();

        $host = Configuration::get('VG_POSTNORD_HOST');
        $apikey = Configuration::get('VG_POSTNORD_APIKEY');

        $this->client = new PostnordClient($host, $apikey);
        $this->issuerCountry = Configuration::get('VG_POSTNORD_ISSUER_COUNTRY');
    }

    public function displayAjax()
    {
        $Cart = $this->context->cart;

        $action = Tools::getValue('action');

        // exception messages are not shown to shoppers: they can contain request URLs (with the API key),
        // SQL errors and other internals, so they are only logged
        if ($action === 'search') {
            try {
                $pickupPoints = $this->searchPickupPoints($Cart);
            } catch (Throwable $e) {
                Vg_postnord::getLogger()->error('Error searching for pickup points', ['exception' => $e, 'id_cart' => $Cart->id]);
                $this->renderResponse([
                    'error' => $this->trans('Could not fetch pickup points. Please try again later.', [], 'Modules.Vgpostnord.Shop'),
                ], 500);
            }
            // PostNord's explanations are only in English: an unknown postal code gets a translated message, other
            // explanations are shown as is, and other errors as a translated generic message (the client has logged
            // the details)
            $errorType = $pickupPoints['errorType'] ?? null;
            if (isset($pickupPoints['error']) && $errorType === PostnordClient::ERROR_POSTAL_CODE_NOT_FOUND) {
                $pickupPoints = [
                    'error' => $this->trans('No pickup points found. Check the postal code.', [], 'Modules.Vgpostnord.Shop'),
                ];
            } elseif (isset($pickupPoints['error']) && $errorType !== PostnordClient::ERROR_FAULT) {
                $pickupPoints = [
                    'error' => $this->trans('Could not fetch pickup points. Please try again later.', [], 'Modules.Vgpostnord.Shop'),
                ];
            } elseif (!isset($pickupPoints['error']) && empty($pickupPoints['servicePoints'])) {
                // the postal code is known, but no point suits the carrier (e.g. only outdoor lockers with M7)
                $pickupPoints = [
                    'error' => $this->trans('No pickup points found.', [], 'Modules.Vgpostnord.Shop'),
                ];
            }
            $this->renderResponse($pickupPoints, 200);
        } elseif ($action === 'save') {
            $servicepointid = Tools::getValue('servicePointId');
            // "0" is the placeholder shown while searching
            if (!is_string($servicepointid) || $servicepointid === '' || $servicepointid === '0') {
                $this->renderResponse([
                    'error' => $this->trans('Could not save the pickup point. Please try again.', [], 'Modules.Vgpostnord.Shop'),
                ], 400);
            }
            try {
                $this->savePickupPoint($Cart, $servicepointid);
            } catch (Throwable $e) {
                Vg_postnord::getLogger()->error('Error saving pickup point', ['exception' => $e, 'id_cart' => $Cart->id]);
                $this->renderResponse([
                    'error' => $this->trans('Could not save the pickup point. Please try again.', [], 'Modules.Vgpostnord.Shop'),
                ], 500);
            }
            $this->renderResponse([], 200);
        } else {
            $this->renderResponse(['error' => 'invalid action'], 400);
        }
    }

    /**
     * Search for pickup points with the cart address.
     *
     * Returns results directly from postnord api or an error (with the API key removed)
     *
     * @throws Throwable when fails
     */
    private function searchPickupPoints(Cart $Cart): array
    {
        $id_address = $Cart->id_address_delivery;
        $Address = new Address($id_address);

        $id_carrier_reference = Tools::getValue('carrierIdReference');
        $carrierSettings = $this->module->getCarrierConfiguration($id_carrier_reference);
        $service_codes = Vg_postnord::getCombinedServiceCodesForConfig($carrierSettings);

        $typeId = $carrierSettings['service_codes'];

        $id_country = $Address->id_country;
        $postalCode = Tools::getValue('zipcode');

        $countryIsoCode = Country::getIsoById($id_country);

        $params = [
            'countryCode' => $countryIsoCode,
            'agreementCountry' => $countryIsoCode,
            //'city' => $Address->city,
            'postalCode' => $postalCode,
            //'streetName' => $Address->address1,
            //'streetNumber' => '19',
            'numberOfServicePoints' => 100, // TODO: this should probably be a setting?
            'typeId' => $typeId // "type of the service point" or service code, see module configuration page
        ];

        return $this->client->getServicePointsByAddress($params, $service_codes);
    }

    /**
     * Save the selected pickup point to cart data
     */
    private function savePickupPoint(Cart $Cart, $servicepointid)
    {
        $manager = $this->get('doctrine.orm.entity_manager');
        /** @var VgPostnordCartDataRepository $repo */
        $repo = $manager->getRepository(VgPostnordCartData::class);
        $repo->upsertCartServicePointId($Cart->id, $servicepointid);
    }

    /**
     * render response as json
     */
    private function renderResponse(array $data, int $status_code = 200)
    {
        http_response_code($status_code);
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }
}
