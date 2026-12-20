<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Anonymization\Profile;

final class ProfileRegistry
{
    /** @var array<string, AnonymizationProfile> */
    private array $profiles = [];

    /** @param array<string, AnonymizationProfile|array<string, mixed>> $profiles */
    public function __construct(array $profiles = [])
    {
        foreach ($profiles as $name => $profile) {
            if ($name === 'none') {
                throw new \InvalidArgumentException('The profile name "none" is reserved for plain dumps.');
            }
            $this->profiles[$name] = $profile instanceof AnonymizationProfile
                ? $profile
                : AnonymizationProfile::fromConfig((string) $name, $profile);
        }
    }

    public function get(string $name): AnonymizationProfile
    {
        return $this->profiles[$name] ?? throw new \InvalidArgumentException(sprintf('Unknown anonymization profile "%s".', $name));
    }

    public function has(string $name): bool
    {
        return isset($this->profiles[$name]);
    }

    /** @return array<string, AnonymizationProfile> */
    public function all(): array
    {
        return $this->profiles;
    }
}