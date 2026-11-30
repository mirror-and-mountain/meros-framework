<?php

namespace MM\Meros\Testing;

use InvalidArgumentException;
use MM\Meros\Contracts\Features\FeatureDefinition;
use MM\Meros\Contracts\Providers\FeatureProvider;

/**
 * Adapts a recorded native resource to the shared feature selection/reporting interface.
 */
final class ResourceDefinition implements FeatureDefinition
{
    /**
     * Store the resource's actual owner and registration metadata.
     *
     * @param FeatureProvider $provider Resource owner.
     * @param string $identifier Native resource name.
     * @param array<string, mixed> $details Registration metadata.
     * @return void
     */
    public function __construct(
        private FeatureProvider $provider,
        private string $identifier,
        public readonly array $details,
    ) {
    }

    /**
     * Return the provider that performed registration.
     *
     * @return FeatureProvider
     */
    public function getProvider(): FeatureProvider
    {
        return $this->provider;
    }

    /**
     * Return the native identifier without applying feature handle transformations.
     *
     * @param string $format Retained for the feature interface.
     * @return string
     */
    public function getIdentifier(string $format = 'default'): string
    {
        return $this->identifier;
    }

    /**
     * Set a non-empty display identifier.
     *
     * @param string $identifier Resource identifier.
     * @param bool $returnValue Return the identifier instead of this definition.
     * @return string|static
     */
    public function setIdentifier(string $identifier, bool $returnValue = true): string|static
    {
        if (trim($identifier) === '') {
            throw new InvalidArgumentException('Resource identifier must not be empty.');
        }
        $this->identifier = $identifier;
        return $returnValue ? $identifier : $this;
    }
}
