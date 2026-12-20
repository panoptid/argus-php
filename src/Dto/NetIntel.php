<?php

declare(strict_types=1);

namespace Panoptid\Argus\Dto;

/**
 * Result of GET /v1/netintel/{ip}: geolocation, autonomous system and network type.
 *
 * Every section is optional. A private or loopback address yields an object with
 * nothing but the address and the "private_ip" degraded signal.
 */
final class NetIntel
{
    public const SIGNAL_PRIVATE_IP = 'private_ip';

    private string $ip;

    private ?string $countryIso = null;

    private ?string $city = null;

    private ?float $latitude = null;

    private ?float $longitude = null;

    private ?int $asn = null;

    private ?string $organization = null;

    private ?string $registeredCountry = null;

    private ?string $netTypeKind = null;

    private bool $tor = false;

    private bool $cloud = false;

    private ?string $cloudProvider = null;

    private ?string $peeringType = null;

    /**
     * @var list<string>
     */
    private array $degradedSignals = [];

    /**
     * @var array<mixed>
     */
    private array $raw;

    /**
     * @param array<mixed> $raw
     */
    private function __construct(string $ip, array $raw)
    {
        $this->ip = $ip;
        $this->raw = $raw;
    }

    /**
     * Builds the object from a decoded 200 response. Malformed fields are ignored.
     *
     * @param array<mixed> $body
     */
    public static function fromResponse(array $body): self
    {
        $ip = $body['ip'] ?? '';
        $self = new self(is_string($ip) ? $ip : '', $body);

        $geo = $body['geo'] ?? null;
        if (is_array($geo)) {
            $self->countryIso = self::strOrNull($geo['country_iso'] ?? null);
            $self->city = self::strOrNull($geo['city'] ?? null);
            $self->latitude = self::floatOrNull($geo['latitude'] ?? null);
            $self->longitude = self::floatOrNull($geo['longitude'] ?? null);
        }

        $network = $body['network'] ?? null;
        if (is_array($network)) {
            $asn = $network['asn'] ?? null;
            $self->asn = is_int($asn) ? $asn : null;
            $self->organization = self::strOrNull($network['organization'] ?? null);
            $self->registeredCountry = self::strOrNull($network['registered_country'] ?? null);
        }

        $netType = $body['net_type'] ?? null;
        if (is_array($netType)) {
            $self->netTypeKind = self::strOrNull($netType['kind'] ?? null);
            $self->tor = ($netType['is_tor'] ?? false) === true;
            $self->cloud = ($netType['is_cloud'] ?? false) === true;
            $self->cloudProvider = self::strOrNull($netType['cloud_provider'] ?? null);
            $self->peeringType = self::strOrNull($netType['peering_type'] ?? null);
        }

        $signals = $body['degraded_signals'] ?? null;
        if (is_array($signals)) {
            foreach ($signals as $signal) {
                if (is_string($signal)) {
                    $self->degradedSignals[] = $signal;
                }
            }
        }

        return $self;
    }

    public function getIp(): string
    {
        return $this->ip;
    }

    /**
     * ISO 3166-1 alpha-2 country the address is located in.
     */
    public function getCountryIso(): ?string
    {
        return $this->countryIso;
    }

    public function getCity(): ?string
    {
        return $this->city;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    /**
     * Autonomous system number. 0 means the range is not routed on the public internet.
     */
    public function getAsn(): ?int
    {
        return $this->asn;
    }

    public function getOrganization(): ?string
    {
        return $this->organization;
    }

    /**
     * Country the autonomous system is registered in. It may differ from getCountryIso().
     */
    public function getRegisteredCountry(): ?string
    {
        return $this->registeredCountry;
    }

    /**
     * "hosting", "residential", "mobile", "vpn", "corp", "edu" or "unknown".
     */
    public function getNetTypeKind(): ?string
    {
        return $this->netTypeKind;
    }

    public function isTor(): bool
    {
        return $this->tor;
    }

    public function isCloud(): bool
    {
        return $this->cloud;
    }

    public function getCloudProvider(): ?string
    {
        return $this->cloudProvider;
    }

    public function getPeeringType(): ?string
    {
        return $this->peeringType;
    }

    /**
     * Signals Argus could not compute, for example "private_ip" or "geo_stale".
     *
     * @return list<string>
     */
    public function getDegradedSignals(): array
    {
        return $this->degradedSignals;
    }

    public function isPrivateIp(): bool
    {
        return in_array(self::SIGNAL_PRIVATE_IP, $this->degradedSignals, true);
    }

    /**
     * The decoded response body exactly as Argus sent it.
     *
     * @return array<mixed>
     */
    public function toArray(): array
    {
        return $this->raw;
    }

    /**
     * @param mixed $value
     */
    private static function strOrNull($value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param mixed $value
     */
    private static function floatOrNull($value): ?float
    {
        return is_int($value) || is_float($value) ? (float) $value : null;
    }
}
