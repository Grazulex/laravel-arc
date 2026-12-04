<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dtos;

/**
 * Hand-written DTO without constructor, used to test dto:definition-from-class.
 */
final class LegacyAddressData
{
    public static string $country = 'BE';

    public string $street;

    public string $city;

    public ?string $zip = null;

    private string $internal = '';
}
