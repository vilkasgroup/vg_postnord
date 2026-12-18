<?php

declare(strict_types=1);

namespace Vilkas\Postnord\Client;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

use Exception;
use Psr\Log\LoggerInterface;
use Vilkas\Postnord\Log\LoggerFactory;

class PostnordClient
{
    /** errorType values in the error results of the service point calls */
    public const ERROR_FAULT = 'fault';
    /** a fault saying that PostNord didn't find the postal code; the error is PostNord's explanation text */
    public const ERROR_POSTAL_CODE_NOT_FOUND = 'postalCodeNotFound';
    public const ERROR_CONNECTION = 'connection';
    public const ERROR_OTHER = 'other';

    /**
     * Client for making HTTP requests.
     *
     * @var HttpClient
     */
    protected $httpClient;

    /**
     * API key.
     *
     * @var string
     */
    protected $apikey;

    /**
     * Hostname for HTTP requests.
     *
     * @var string
     */
    protected $host;

    /**
     * Logger (Monolog by default).
     *
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @throws Exception
     */
    public function __construct(string $host, string $apikey)
    {
        if (empty($host) || empty($apikey)) {
            throw new Exception('Missing host or apikey');
        }

        if ('http' !== substr($host, 0, 4)) {
            $host = 'https://' . $host;
        }

        $this->host = $host;
        $this->apikey = $apikey;

        $this->httpClient = HttpClient::create();
        $this->logger = LoggerFactory::create('vg_postnord_client', 'postnord-client.log');
    }

    /**
     * Send a request with the API key
     *
     * PostNord accepts the key as an apikey query parameter or as an apikey header. The header keeps it out of the
     * URL, which Symfony HttpClient includes in its exception messages, and those end up in logs and error messages.
     */
    private function request(string $method, string $url, array $options): ResponseInterface
    {
        $options['headers']['apikey'] = $this->apikey;

        return $this->httpClient->request($method, $url, $options);
    }

    /**
     * Build url with the hostname and endpoint and possible getParameters.
     */
    public function buildUrl(string $endpoint): string
    {
        $template = '{host}{path}';
        $data = [
            '{host}' => $this->host,
            '{path}' => $endpoint,
        ];

        return str_replace(array_keys($data), array_values($data), $template);
    }

    /**
     * Do a request and check that the response is somewhat valid.
     *
     * @param string $method    one of GET POST PUT etc
     * @param string $endpoint  path of the url to call
     * @param array  $options   parameters for HttpClient
     *
     * @return array json_decoded response
     *
     * @throws PostnordConnectionException on network errors
     * @throws Exception|ExceptionInterface
     */
    public function doRequest(string $method, string $endpoint, array $options): array
    {
        $url = $this->buildUrl($endpoint);

        try {
            $response = $this->request($method, $url, $options);
            $status = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            $this->logger->error(
                'Network error occurred while making request',
                ['exception' => $e, 'method' => $method, 'endpoint' => $endpoint]
            );
            // the options can contain customer details, so they are only logged in debug mode
            $this->logger->debug('Failed request options', ['options' => json_encode($options)]);
            throw new PostnordConnectionException($e);
        }

        try {
            // this will throw for all 300-599 and other errors
            $content = $response->getContent();
        } catch (HttpExceptionInterface $e) {
            // reading the error body can fail at the network level too, and the catch below doesn't cover this block
            try {
                $content = $response->getContent(false);
            } catch (TransportExceptionInterface $transportException) {
                $this->logger->error('Network error occurred while getting response content', ['exception' => $transportException]);
                throw new PostnordConnectionException($transportException);
            }

            // for 400 error we can try to dig up a bit better response from the api
            // and throw it as a new exception for controllers to show
            if (Response::HTTP_BAD_REQUEST === $status) {
                $results = json_decode($content, true);
                if (null === $results) {
                    $this->logger->error(
                        'Could not decode JSON response',
                        ['content' => $content]
                    );
                    throw new Exception('Could not decode JSON response');
                }

                if (is_array($results) && array_key_exists('servicePointInformationResponse', $results)) {
                    $servicePointInformationResponse = $results['servicePointInformationResponse'];
                    if (array_key_exists('compositeFault', $servicePointInformationResponse)) {
                        $compositeFaults = $servicePointInformationResponse['compositeFault']['faults'] ?? [];
                        $compositeFaults = is_array($compositeFaults) ? $compositeFaults : [];
                        $msg = '';
                        foreach ($compositeFaults as $compositeFault) {
                            $msg .= $compositeFault['explanationText'] ?? '';
                        }
                        throw new PostnordApiFaultException($msg, $compositeFaults);
                    }
                }
            }

            // try to return the content as is, it probably contains some valid debug data
            $this->logger->error(
                'API request response other than 200',
                ['status' => $status, 'content' => $content, 'exception' => $e]
            );
            // the HTTP status as the code, for error messages that can't include the body
            throw new Exception($content, $status);
        } catch (TransportExceptionInterface $e) {
            $this->logger->error('Network error occurred while getting response content', ['exception' => $e]);
            throw new PostnordConnectionException($e);
        } catch (Exception $e) {
            $this->logger->error('Error getting response content', ['exception' => $e]);
            throw $e;
        }

        // decode the json response
        $results = json_decode($content, true);
        if (null === $results) {
            $this->logger->error(
                'Could not decode JSON response',
                ['content' => $content]
            );
            throw new Exception('Could not decode JSON response');
        }

        return $results;
    }

    /**
     * Error result for the service point calls, which return errors instead of throwing
     *
     * Only PostNord's own explanation of a rejected request (e.g. "Invalid postal code") is passed on, because it
     * helps shoppers. Anything else can be a raw response body (an HTML error page, internals), so it is replaced
     * with a generic message that only includes the HTTP status, as a hint for admins (e.g. 403 for a wrong API key;
     * the storefront shows its own message instead); the details are logged by the caller. errorType tells callers
     * which one it is. A fault for an unknown postal code gets its own errorType, so that the storefront can show
     * its own translated message for it.
     */
    private function servicePointError(Exception $e): array
    {
        if ($e instanceof PostnordApiFaultException) {
            $type = $e->isPostalCodeNotFound() ? self::ERROR_POSTAL_CODE_NOT_FOUND : self::ERROR_FAULT;

            return ['error' => $e->getMessage(), 'errorType' => $type];
        }
        if ($e instanceof PostnordConnectionException) {
            return ['error' => $e->getMessage(), 'errorType' => self::ERROR_CONNECTION];
        }

        $status = $e->getCode();
        if (is_int($status) && $status >= 400 && $status < 600) {
            return [
                'error' => sprintf('PostNord returned an error (HTTP %d). Please try again later.', $status),
                'errorType' => self::ERROR_OTHER,
            ];
        }

        return ['error' => 'PostNord returned an error. Please try again later.', 'errorType' => self::ERROR_OTHER];
    }

    /**
     * Get service points by address.
     *
     * https://guides.atdeveloper.postnord.com/#747cfedf-fa97-4145-8a3e-5031c38416f9
     *
     * @throws Exception|ExceptionInterface
     */
    public function getServicePointsByAddress(array $parameters, $service_codes = []): array
    {
        $defaults = [
            'returnType'            => 'json',
            'context'               => 'optionalservicepoint',
            'responseFilter'        => 'public', // probably something that we always want
            'typeId'                => '', // "type of the service point" or service code, see module configuration page
            'numberOfServicePoints' => 100, // let's try to keep this high enough by default
            'srId'                  => 'EPSG:4326', // https://en.wikipedia.org/wiki/World_Geodetic_System
        ];
        $options['query'] = array_replace($defaults, $parameters);
        $options['timeout'] = 7;

        try {
            $response = $this->doRequest('GET', '/rest/businesslocation/v5/servicepoints/nearest/byaddress', $options);
        } catch (Exception $e) {
            $this->logger->error('Error getting Service Point', ['exception' => $e]);

            return $this->servicePointError($e);
        }

        if (!array_key_exists('servicePointInformationResponse', $response)) {
            throw new Exception('servicePointInformationResponse missing from response');
        }

        // filter out 'Outdoor' lockers if 'M7' (Not to outdoor parcel locker) is selected
        if (in_array('M7', $service_codes)) {
            $service_points = &$response['servicePointInformationResponse']['servicePoints'];
            // renumbered, so that it stays a list in JSON
            $service_points = array_values(array_filter($service_points ?? [], function ($element) {
                return ($element['type']['boxType']['located'] ?? null) !== 'Outdoor';
            }));
        }

        return $response['servicePointInformationResponse'];
    }

    /**
     * Get the nearest service point by address, for assigning one when none was chosen
     *
     * @return array the service point; an empty array if PostNord found none; or an error (see servicePointError())
     *
     * @throws Exception|ExceptionInterface
     */
    public function getNearestServicePoint(array $parameters, $service_codes = []): array
    {
        $response = $this->getServicePointsByAddress($parameters, $service_codes);
        if (isset($response['error'])) {
            return $response;
        }

        $servicePoint = $response['servicePoints'][0] ?? null;

        return is_array($servicePoint) && !empty($servicePoint['servicePointId']) ? $servicePoint : [];
    }

    /**
     * Get service point information by id
     *
     * Like the search, returns an error (see servicePointError()) instead of throwing, also when PostNord doesn't
     * know the id
     *
     * @throws ExceptionInterface
     */
    public function getServicePointById(array $parameters): array
    {
        $defaults = [
            'returnType'     => 'json',
            'responseFilter' => 'public'
        ];
        $options['query'] = array_replace($defaults, $parameters);

        try {
            $response = $this->doRequest('GET', '/rest/businesslocation/v5/servicepoints/ids', $options);
        } catch (Exception $e) {
            $this->logger->error('Error getting Service Point', ['exception' => $e]);

            return $this->servicePointError($e);
        }

        if (!array_key_exists('servicePointInformationResponse', $response)) {
            $this->logger->error('servicePointInformationResponse missing from response', ['ids' => $parameters['ids'] ?? null]);

            return ['error' => 'PostNord returned an error. Please try again later.', 'errorType' => self::ERROR_OTHER];
        }

        $servicePoint = $response['servicePointInformationResponse']['servicePoints'][0] ?? null;
        if (empty($servicePoint)) {
            return [
                'error' => sprintf('PostNord has no service point with the id %s.', $parameters['ids'] ?? ''),
                'errorType' => self::ERROR_FAULT,
            ];
        }

        return $servicePoint;
    }

    /**
     * Get basic service codes.
     *
     * https://guides.atdeveloper.postnord.com/#0c2721e2-3aa8-4bbb-bf39-049721601c01
     *
     * @throws Exception|ExceptionInterface
     */
    public function getBasicServiceCodes(): array
    {
        $options = [];

        try {
            $response = $this->doRequest('GET', '/rest/shipment/v3/edi/servicecodes', $options);
        } catch (Exception $e) {
            $this->logger->error('Error get Basic Service Codes', ['exception' => $e]);
            throw $e;
        }

        /*
         * Filter out some service codes from the response:
         * - InNight (48)
         * - InNight Reverse (49)
         * - Retail Delivery (59)
         * - PostNord Part Loads (85)
         * - Domestic Road (99)
         */
        $filtered_service_codes = ["48", "49", "59", "85", "99"];
        foreach ($response["data"] as &$datum) {
            $datum["serviceCodeDetails"] = array_filter($datum["serviceCodeDetails"], function($element) use ($filtered_service_codes) {
                return !in_array($element["serviceCode"], $filtered_service_codes);
            });
        }
        unset($datum);

        return $response;
    }

    /**
     * Helper for BasicServiceCodes that fetches only the services for one issuerCountry.
     *
     * @throws ExceptionInterface
     */
    public function getBasicServiceCodesFilterByIssuerCountryCode(string $countryCode): array
    {
        $rawData = $this->getBasicServiceCodes();
        $all = $rawData['data'];

        foreach ($all as $oneIssuer) {
            if ($oneIssuer['issuerCountryCode'] == $countryCode) {
                return $oneIssuer['serviceCodeDetails'];
            }
        }

        return [];
    }

    /**
     * Get additional service codes.
     *
     * https://guides.atdeveloper.postnord.com/#ee279552-541c-4220-a843-ccdda8a048f7
     *
     * @throws Exception|ExceptionInterface
     */
    public function getAdditionalServiceCodes(): array
    {
        $options = [];

        try {
            $response = $this->doRequest('GET', '/rest/shipment/v3/edi/adnlservicecodes', $options);
        } catch (Exception $e) {
            $this->logger->error('Error getting Additional Service', ['exception' => $e]);
            throw $e;
        }

        return $response;
    }

    /**
     * Get Valid Combinations of Service Codes.
     *
     * https://guides.atdeveloper.postnord.com/#479cf9ca-4763-42e5-91ac-ab24812343b4
     *
     * @throws Exception|ExceptionInterface
     */
    public function getValidCombinationsOfServiceCodes(): array
    {
        $options = [];

        try {
            $response = $this->doRequest(
                'GET',
                '/rest/shipment/v3/edi/servicecodes/adnlservicecodes/combinations',
                $options
            );
        } catch (Exception $e) {
            $this->logger->error('Error getting Service Code Combination', ['exception' => $e]);
            throw $e;
        }

        return $response;
    }

    /**
     * Just for testing, seems to error out on their side atm.
     *
     * https://guides.atdeveloper.postnord.com/#cb2ac083-992b-4a3b-aaec-01ab50ea5654
     *
     * @throws Exception|ExceptionInterface with error message from PostNord
     */
    public function getSurchargeHealthCheck(): array
    {
        $options = [];

        try {
            $response = $this->doRequest('GET', '/rest/location/v1/surcharge/manage/health', $options);
        } catch (Exception $e) {
            $this->logger->error('Error getting Surcharge Health Check', ['exception' => $e]);
            throw $e;
        }

        return $response;
    }

    /**
     * Validate a customer number (Party ID) against the PostNord API.
     *
     * Unlike the other endpoints this one responds with a 200 and a plain
     * text body of either "VALID" or "INVALID" (not JSON), so it bypasses
     * doRequest() and reads the raw response instead.
     *
     * https://guide.developer.postnord.com/#398cb751-436a-49fb-b48d-a86db51c5ad6
     *
     * @return bool true only when the API reports the number as VALID
     *
     * @throws ExceptionInterface on network/transport errors
     */
    public function validateCustomerNumber(string $customerNumber, string $countryCode): bool
    {
        $options = [
            'query' => [
                'customerNumber' => $customerNumber,
                'countryCode' => $countryCode,
            ],
            'timeout' => 7,
        ];
        $url = $this->buildUrl('/rest/shipment/v1/validate/customernumber');

        try {
            $response = $this->request('GET', $url, $options);
            $content = $response->getContent();
        } catch (ExceptionInterface $e) {
            $this->logger->error('Error validating customer number', ['exception' => $e->getMessage()]);
            throw $e;
        }

        // The endpoint returns a plain text "VALID"/"INVALID" body despite its
        // application/json content-type. If PostNord fixes that to a proper
        // JSON string (e.g. "VALID"), json_decode unwraps it; otherwise we fall
        // back to the raw text.
        $decoded = json_decode($content);
        $status = is_string($decoded) ? $decoded : $content;

        return 0 === strcasecmp('VALID', trim($status));
    }

    /**
     * Create booking with given info
     * return PDF label if $labelInfo is provided
     * can return ZPL as well, it's not that different
     * Check the testCreateBooking for the correct data format.
     *
     * @param string $customerEmail   Customer's email address
     * @param object $customerAddress Prestashop address object (customer address)
     * @param array  $order           Information about an order
     * @param array  $shopAddress     Merchant address, in module settings
     * @param array  $returnAddress   Return address, defaults to shopAddress if empty
     * @param string $country         Customer's country
     * @param array  $labelInfo       Label printout format (Paper size, number, etc.) from PostNord
     * @param array  $pickupAddress   Information about a pickup point, comes from PostNord
     *
     * @return array PostNord booking confirmation with/without PDF label
     *
     * @throws Exception
     * @throws ExceptionInterface with error message from PostNord
     */
    public function createBooking(
        string $customerEmail,
        object $customerAddress,
        array $order,
        array $shopAddress,
        array $returnAddress = [],
        string $country = 'FI',
        array $labelInfo = [],
        array $pickupAddress = []
    ): array {
        $options['query'] = $labelInfo;
        $options['json'] = $this->generateBooking(
            $customerEmail,
            $customerAddress,
            $order,
            $shopAddress,
            $returnAddress,
            $country,
            $pickupAddress
        );

        try {
            $this->logger->debug('Create booking with:' . PHP_EOL . json_encode($options, JSON_PRETTY_PRINT));
            if (empty($labelInfo)) {
                $response = $this->doRequest('POST', '/rest/shipment/v3/edi', $options);
            } else {
                $response = $this->doRequest('POST', '/rest/shipment/v3/edi/labels/pdf', $options);
            }
            if (isset(
                $response['labelPrintout'][0]['printout']['data']
            )) {
                // remove label data from response for logging purpose
                $responseWithoutBase64 = $response;
                foreach ($responseWithoutBase64['labelPrintout'] as &$labelPrintout) {
                    $labelPrintout['printout']['data'] = "<snip>";
                }
                unset($labelPrintout);
                $this->logger->debug('Booking created with data:' . PHP_EOL . json_encode($responseWithoutBase64, JSON_PRETTY_PRINT));
            } else {
                $this->logger->debug('Booking created with data:' . PHP_EOL . json_encode($response, JSON_PRETTY_PRINT));
            }
        } catch (Exception $e) {
            $this->logger->error('Error create booking', ["exception" => $e]);
            throw $e;
        }

        return $response;
    }

    /**
     * @param string $labelId id of the label or item, they use the same id (not the id of the booking)
     * @param array $labelInfo label printout format (Paper size, number, etc.) from PostNord
     *
     * @return array PDF label from PostNord
     *
     * @throws Exception|ExceptionInterface
     */
    public function getPDFLabelFromId(string $labelId, array $labelInfo): array
    {
        $options['query'] = $labelInfo;
        $options['json'] = [['id' => $labelId]];
        try {
            $this->logger->debug('Get label with:' . PHP_EOL . json_encode($options, JSON_PRETTY_PRINT));
            $response = $this->doRequest('POST', '/rest/shipment/v3/labels/ids/pdf', $options);
            if (isset(
                $response['labelPrintout'][0]['printout']['data']
            )) {
                // remove base64 pdf before logging
                $responseWithoutBase64 = $response;
                unset($responseWithoutBase64['labelPrintout'][0]['printout']['data']);
                $this->logger->debug('Label fetching returned:' . PHP_EOL . json_encode($responseWithoutBase64, JSON_PRETTY_PRINT));
            }
        } catch (Exception $e) {
            $this->logger->error('Error getting label', ['exception' => $e]);
            throw $e;
        }

        return $response;
    }

    /**
     * @param string $itemId id of the label or item, they use the same id (not the id of the booking)
     * @param array $labelInfo label printout format (Paper size, number, etc.) from PostNord
     *
     * @return array PDF label from PostNord
     *
     * @throws Exception|ExceptionInterface
     */
    public function getReturnPDFLabelFromId(string $itemId, array $labelInfo): array
    {
        $options['query'] = $labelInfo;
        $options['json'] = [['return' => ['id' => $itemId]]];
        try {
            $this->logger->debug('Get return label with:' . PHP_EOL . json_encode($options, JSON_PRETTY_PRINT));
            $response = $this->doRequest('POST', '/rest/shipment/v3/returns/ids/labels/pdf', $options);
            $responseWithoutBase64 = $response;
            foreach ($responseWithoutBase64['labelPrintout'] as &$printout) {
                $printout['printout']['data'] = '<snip>';
            }
            $this->logger->debug('Return label fetching returned:' . PHP_EOL . json_encode($responseWithoutBase64, JSON_PRETTY_PRINT));
        } catch (Exception $e) {
            $this->logger->error('Error getting label', ['exception' => $e]);
            throw $e;
        }

        return $response;
    }

    /**
     * Map country code to issuer code
     *
     * Z11 = PostNord Denmark, Z12 = PostNord Sweden, Z13 = PostNord Norway, Z14 = PostNord Finland
     */
    private function getIssuerCode(string $country): string
    {
        switch ($country) {
            case 'NO':
                return 'Z13';
            case 'SE':
                return 'Z12';
            case 'DK':
                return 'Z11';
            case 'FI':
            default:
                return 'Z14';
        }
    }

    /**
     * Generate request body for booking
     *
     * @param string $customerEmail   Customer's email address
     * @param object $customerAddress Prestashop address object (customer address)
     * @param array  $order           Information about an order
     * @param array  $shopAddress     Merchant address, in the setting
     * @param array  $returnAddress   Return address, defaults to shopAddress if empty
     * @param string $country         Customer's country
     * @param array  $pickupAddress   Information about a pickup point, comes from PostNord
     *
     * @return array request body to create booking
     */
    protected function generateBooking(
        string $customerEmail,
        object $customerAddress,
        array $order,
        array $shopAddress,
        array $returnAddress = [],
        string $country = 'FI',
        array $pickupAddress = []
    ): array {
        $datetime = date(DATE_ISO8601);
        foreach (['name', 'street', 'postcode', 'city', 'country'] as $key) {
            $returnAddress["return_{$key}"] = !empty($returnAddress["return_{$key}"]) ? $returnAddress["return_{$key}"] : $shopAddress["shop_{$key}"];
        }
        $body = [
            'messageDate' => $datetime,
            'messageFunction' => 'Instruction',
            'messageId' => uniqid(),
            'application' => [
                'name' => 'vg_postnord',
                'version' => '0.0.2',
                'applicationId' => 1771
            ],
            'updateIndicator' => 'Original', // enum: Original, Update, Deletion
            'shipment' => [
                [
                    'shipmentIdentification' => [
                        'shipmentId' => $order['id'],
                    ],
                    'dateAndTimes' => [
                        'loadingDate' => $datetime,
                    ],
                    'service' => [
                        'basicServiceCode' => $order['basicServiceCode'],
                        'additionalServiceCode' => $order['additionalServiceCode'],
                    ],
                    'numberOfPackages' => [
                        'value' => $order['numberOfPackages'],
                    ],
                    'totalGrossWeight' => [
                        'value' => $order['totalGrossWeight'],
                        'unit' => 'KGM',
                    ],
                    'references' => [
                        [
                            'referenceNo' => $order['reference'],
                            'referenceType' => 'CU',
                        ],
                        [
                            'referenceNo' => $order['reference'],
                            'referenceType' => 'REF',
                        ],
                    ],
                    'parties' => [
                        'consignor' => [
                            'issuerCode' => $this->getIssuerCode($shopAddress['shop_country']),
                            'partyIdentification' => [
                                'partyId' => $shopAddress['shop_party_id'],
                                'partyIdType' => '160',
                            ],
                            'party' => [
                                'nameIdentification' => [
                                    'name' => $shopAddress['shop_name'],
                                ],
                                'address' => [
                                    'streets' => [$shopAddress['shop_street']],
                                    'postalCode' => $shopAddress['shop_postcode'],
                                    'city' => $shopAddress['shop_city'],
                                    'countryCode' => $shopAddress['shop_country'],
                                ],
                                'contact' => [
                                    'phoneNo' => $shopAddress['shop_phone'],
                                    'smsNo' => $shopAddress['shop_phone'],
                                ]
                            ],
                        ],
                        'returnParty' => [
                            'party' => [
                                'nameIdentification' => [
                                    'name' => $returnAddress['return_name'],
                                ],
                                'address' => [
                                    'streets' => [$returnAddress['return_street']],
                                    'postalCode' => $returnAddress['return_postcode'],
                                    'city' => $returnAddress['return_city'],
                                    'countryCode' => $returnAddress['return_country'],
                                ],
                            ],
                        ],
                        'consignee' => [
                            'issuerCode' => $this->getIssuerCode($country),
                            'party' => [
                                'nameIdentification' => [
                                    'name' => "{$customerAddress->firstname} {$customerAddress->lastname}",
                                ],
                                'address' => [
                                    'streets' => ["{$customerAddress->address1} {$customerAddress->address2}"],
                                    'postalCode' => $customerAddress->postcode,
                                    'city' => $customerAddress->city,
                                    'countryCode' => $country,
                                ],
                                'contact' => [
                                    'contactName' => "{$customerAddress->firstname} {$customerAddress->lastname}",
                                    'emailAddress' => $customerEmail,
                                    'phoneNo' => $customerAddress->phone,
                                    'smsNo' => $customerAddress->phone,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        if (!empty($pickupAddress)) {
            $body['shipment'][0]['parties']['deliveryParty'] = [
                'partyIdentification' => [
                    'partyId' => $pickupAddress['servicePointId'],
                    'partyIdType' => '156',
                ],
                'party' => [
                    'nameIdentification' => [
                        'name' => $pickupAddress['name'],
                    ],
                    'address' => [
                        'streets' => [
                            "{$pickupAddress['visitingAddress']['streetName']} {$pickupAddress['visitingAddress']['streetNumber']}",
                        ],
                        'postalCode' => $pickupAddress['visitingAddress']['postalCode'],
                        'city' => $pickupAddress['visitingAddress']['city'],
                        'countryCode' => $pickupAddress['visitingAddress']['countryCode'],
                    ],
                ],
            ];
        }

        foreach ($order["items"] as $item) {
            $goodsItem = [
                'packageTypeCode' => 'PC',
                'items' => [
                    [
                        'itemIdentification' => [
                            'itemId' => $item['id'],
                            'itemIdType' => 'SSCC', // SSCC for Nordic and DPD to other countries
                        ],
                    ],
                ],
            ];

            if (!empty($item['height']) && !empty($item['width']) && !empty($item['length'])) {
                $goodsItem['items'][0]['dimensions'] = [
                    'height' => [
                        'value' => (float) $item['height'],
                        'unit' => 'CMT',
                    ],
                    'width' => [
                        'value' => (float) $item['width'],
                        'unit' => 'CMT',
                    ],
                    'length' => [
                        'value' => (float) $item['length'],
                        'unit' => 'CMT',
                    ],
                ];
            }
            if (!empty($item['grossWeight'])) {
                $goodsItem['items'][0]['grossWeight'] = [
                    'value' => $item['grossWeight'],
                    'unit' => 'KGM',
                ];
            }

            $body['shipment'][0]['goodsItem'][] = $goodsItem;
        }

        if ($order['hasCustomsDeclaration']) {
            $detailedDescription = $commercialItems = [];
            foreach ($order['detailedDescription'] as $dd) {
                $detailedDescription[] = [
                    'content' => $dd['content'],
                    'quantity' => [
                        'value' => $dd['quantity'],
                    ],
                    'grossWeight' => [
                        'value' => $dd['grossWeight'],
                        'unit' => 'KGM',
                    ],
                    'value' => [
                        'amount' => $dd['value'],
                        'currency' => $order['customsDeclarationData']['currency'],
                    ],
                ];
                $commercialItems[] = [
                    'hsTariffNumber' => $dd['tariffNumber'],
                    'countryCode' => $dd['countryCode'],
                ];
            }

            $customsDeclaration = [
                'EORIorPersonalIdNumber' => $order['EORINumber'],
                'detailedDescription' => $detailedDescription,
                'commercialItems' => $commercialItems,
                'totalGrossWeight' => [
                    'value' => $order['customsTotalGrossWeight'],
                    'unit' => 'KGM',
                ],
                'totalValue' => [
                    'amount' => $order['customsTotalValue'],
                    'currency' => $order['customsDeclarationData']['currency'],
                ],
                'postalCharges' => [
                    'amount' => $order['postalCharge'],
                    'currency' => $order['orderCurrency'],
                ],
            ];

            if ($order['customsDeclarationData']['categoryOfItem']) {
                $customsDeclaration['categoryOfItem'] = [
                    'categoryType' => [
                        $order['customsDeclarationData']['categoryOfItem'],
                    ],
                    'explanation' => $order['customsDeclarationData']['categoryExplanation'] ?? '',
                ];
            }

            $body['shipment'][0]['customsDeclarationCN23'] = $customsDeclaration;
        }

        return $body;
    }
}
