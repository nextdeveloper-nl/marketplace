<?php

namespace NextDeveloper\Marketplace\Tests\Helpers;

use NextDeveloper\Marketplace\Helpers\DemoBookingUrl;
use PHPUnit\Framework\TestCase;

/**
 * leo4#1584: which "Book a demo" links a product accepts, and the message shown on the field otherwise.
 */
class DemoBookingUrlTest extends TestCase
{
    /**
     * @dataProvider acceptedLinks
     */
    public function test_booking_pages_are_accepted(string $url): void
    {
        $this->assertTrue(DemoBookingUrl::isValid($url));
        $this->assertNull(DemoBookingUrl::problemWith($url));
    }

    public static function acceptedLinks(): array
    {
        return [
            'google calendar' => ['https://calendar.app.google/AbCdEf123'],
            'calendly' => ['https://calendly.com/acme/30min?month=2026-12'],
            'microsoft bookings' => ['https://outlook.office365.com/owa/calendar/Acme@acme.onmicrosoft.com/bookings/'],
            'surrounding spaces' => ['  https://cal.com/acme  '],
            'upper case scheme' => ['HTTPS://calendly.com/acme'],
        ];
    }

    /**
     * @dataProvider emptyLinks
     */
    public function test_an_empty_link_clears_it(mixed $url): void
    {
        $this->assertNull(DemoBookingUrl::problemWith($url));
        $this->assertNull(DemoBookingUrl::normalize($url));
    }

    public static function emptyLinks(): array
    {
        return [[null], [''], ['   ']];
    }

    /**
     * @dataProvider notHttpsLinks
     */
    public function test_other_schemes_are_refused_with_the_https_message(string $url): void
    {
        $this->assertFalse(DemoBookingUrl::isValid($url));
        $this->assertSame(DemoBookingUrl::MESSAGE_NOT_HTTPS, DemoBookingUrl::problemWith($url));
    }

    public static function notHttpsLinks(): array
    {
        return [
            'http' => ['http://calendly.com/acme'],
            'javascript' => ['javascript://calendly.com/%0Aalert(1)'],
            'ftp' => ['ftp://files.acme.com/demo'],
        ];
    }

    /**
     * @dataProvider malformedLinks
     */
    public function test_malformed_links_are_refused(mixed $url): void
    {
        $this->assertSame(DemoBookingUrl::MESSAGE_INVALID, DemoBookingUrl::problemWith($url));
    }

    public static function malformedLinks(): array
    {
        return [
            'no scheme' => ['calendly.com/acme'],
            'javascript without slashes' => ['javascript:alert(1)'],
            'two addresses glued' => ['https://calendly.com/acmehttps://cal.com/acme'],
            'space inside' => ['https://calendly.com/acme demo'],
            'no tld' => ['https://intranet/demo'],
            'localhost' => ['https://localhost/demo'],
            'ip address' => ['https://10.0.0.1/demo'],
            'user info' => ['https://user:pass@calendly.com/acme'],
            'too long' => ['https://calendly.com/'.str_repeat('a', 2048)],
            'not a string' => [['https://calendly.com/acme']],
        ];
    }
}
