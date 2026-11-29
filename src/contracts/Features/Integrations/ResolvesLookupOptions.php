<?php

namespace MM\Meros\Contracts\Features\Integrations;

use MM\Meros\Support\ExternalQuery;

interface ResolvesLookupOptions {
    /**
     * Selects records to search for lookup options.
     *
     * A query without a record ID must return an Illuminate collection from
     * get(), or null on failure.
     *
     * @param string $object
     * @return ExternalQuery
     */
    public function records(string $object): ExternalQuery;

    /**
     * Returns a single record using the given object and record Id, if one exists.
     *
     * @param string $object
     * @param string $recordId
     *
     * @return object|null
     */
    public function find(string $object, string $recordId): object|null;
}