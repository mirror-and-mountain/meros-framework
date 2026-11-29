<?php

namespace MM\Meros\Contracts\Features\Integrations;

interface ResolvesLookupOptions {
    /**
     * Returns a single record using the given object and record Id, if one exists.
     *
     * @param string $object
     * @param string $recordId
     *
     * @return object|null
     */
    public function find(string $object, string $recordId): object|null;

    /**
     * Retrieves an instance of the implementing object.
     *
     * @return static
     */
    public function getInstance(): static;
}