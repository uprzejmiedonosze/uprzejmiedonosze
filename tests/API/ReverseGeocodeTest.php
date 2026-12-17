<?php

namespace UprzejmieDonosze\Tests\API;

require_once __DIR__ . '/../../export/inc/handlers/SessionApiHandler.php'; // loads API.php → Geolocation.php (plain require there; never require_once it separately)

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Issue #164: web and MCP share the MapBox-first + Nominatim reverse geocoder. */
class ReverseGeocodeTest extends TestCase
{
    private const KEY = '53.4300,14.5500';

    protected function tearDown(): void
    {
        \cache\delete(\cache\Type::Nominatim, self::KEY);
        \cache\delete(\cache\Type::MapBox, self::KEY);
        parent::tearDown();
    }

    private function seedCaches(): void
    {
        // Nominatim knows the street/city but no house number.
        \cache\geo\set(\cache\Type::Nominatim, self::KEY, [
            'address' => [
                'country_code' => 'pl',
                'road' => 'Mazurska',
                'city' => 'Szczecin',
                'state' => 'województwo zachodniopomorskie',
                'postcode' => '70-000',
                'suburb' => 'Śródmieście',
            ],
        ]);
        // MapBox knows the house number (and a postcode).
        \cache\geo\set(\cache\Type::MapBox, self::KEY, [
            'address' => [
                'address' => 'Mazurska 43, Szczecin',
                'city' => 'Szczecin',
                'voivodeship' => 'zachodniopomorskie',
                'postcode' => '70-001',
            ],
        ]);
    }

    public function testMapBoxHouseNumberWinsWhileNominatimKeepsAdminFields(): void
    {
        $this->seedCaches();

        $result = \geo\reverseGeocode(53.43, 14.55);
        $address = $result['address'];

        self::assertSame('Mazurska 43, Szczecin', $address['address']);
        self::assertSame('Szczecin', $address['city']);
        self::assertSame('zachodniopomorskie', $address['voivodeship']);
        self::assertSame('70-001', $address['postcode']);
        // Gmina/powiat/district still come from Nominatim, and units are resolved.
        self::assertSame('Śródmieście', $address['district']);
        self::assertSame('gmina Szczecin', $address['county']);
        self::assertSame('powiat Szczecin', $address['municipality']);
        self::assertSame('zgloszenia@sm.szczecin.pl', $result['sm']->email);
    }

    public function testMissingMapBoxFieldsFallBackToNominatim(): void
    {
        \cache\geo\set(\cache\Type::Nominatim, self::KEY, [
            'address' => [
                'country_code' => 'pl',
                'road' => 'Mazurska',
                'house_number' => '43',
                'city' => 'Szczecin',
                'state' => 'województwo zachodniopomorskie',
            ],
        ]);
        \cache\geo\set(\cache\Type::MapBox, self::KEY, ['address' => ['address' => '', 'city' => '']]);

        $address = \geo\reverseGeocode(53.43, 14.55)['address'];

        self::assertSame('Mazurska 43, Szczecin', $address['address']);
        self::assertSame('Szczecin', $address['city']);
    }

    public function testWebNominatimEndpointReturnsMergedAddress(): void
    {
        $this->seedCaches();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'http://localhost/api/geo/53.43,14.55/n');

        $response = (new \SessionApiHandler())->Nominatim($request, new Response(), [
            'lat' => '53.43',
            'lng' => '14.55',
        ]);
        $body = json_decode((string) $response->getBody(), true);

        self::assertSame('Mazurska 43, Szczecin', $body['address']['address']);
        self::assertSame('zgloszenia@sm.szczecin.pl', $body['sm']['email']);
    }
}
