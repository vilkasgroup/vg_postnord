<?php

declare(strict_types=1);

namespace Tests\Postnord;

use PHPUnit\Framework\TestCase;
use Vilkas\Postnord\Entity\VgPostnordBooking;

class VgPostnordBookingTrackingDataTest extends TestCase
{
    private static function trackingData(array $urls): array
    {
        $booking = new VgPostnordBooking();
        $booking->setTrackingUrl(json_encode($urls));

        return $booking->getTrackingData();
    }

    public function testCodeIsTheIdParameter()
    {
        $this->assertSame([
            ['url' => 'https://attracking.postnord.com/fi/?id=00564300432901635878', 'label' => '00564300432901635878'],
            ['url' => 'https://tracking.postnord.com/fi/?lang=fi&id=123&x=1', 'label' => '123'],
        ], self::trackingData([
            'https://attracking.postnord.com/fi/?id=00564300432901635878',
            'https://tracking.postnord.com/fi/?lang=fi&id=123&x=1',
        ]));
    }

    public function testUrlWithoutIdIsItsOwnCode()
    {
        $this->assertSame(
            [['url' => 'https://tracking.postnord.com/fi/', 'label' => 'https://tracking.postnord.com/fi/']],
            self::trackingData(['https://tracking.postnord.com/fi/', ''])
        );
    }

    public function testNoUrls()
    {
        $this->assertSame([], (new VgPostnordBooking())->getTrackingData());
    }
}
