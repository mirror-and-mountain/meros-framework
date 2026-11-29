<?php

namespace MM\Meros\Contracts\Features\Integrations\Interfaces;

use MM\Meros\Support\ExternalQuery;

/**
 * An integration capable of querying and writing external records.
 */
interface ExternalRecords {
    /**
     * Selects available remote objects.
     *
     * @return ExternalQuery
     */
    public function objects(): ExternalQuery;

    /**
     * Selects configured queryable objects.
     *
     * @return ExternalQuery
     */
    public function queryableObjects(): ExternalQuery;

    /**
     * Selects remote object metadata.
     *
     * @param string $name
     * @return ExternalQuery
     */
    public function object(string $name): ExternalQuery;

    /**
     * Selects a configured queryable object.
     *
     * @param string $objectName
     * @return ExternalQuery
     */
    public function queryableObject(string $objectName): ExternalQuery;

    /**
     * Selects cached fields for an object.
     *
     * @param string $objectName
     * @return ExternalQuery
     */
    public function objectFields(string $objectName): ExternalQuery;

    /**
     * Selects one record.
     *
     * @param string $object
     * @param string $recordId
     * @return ExternalQuery
     */
    public function record(string $object, string $recordId): ExternalQuery;

    /**
     * Selects records of an object type.
     *
     * @param string $object
     * @return ExternalQuery
     */
    public function records(string $object): ExternalQuery;

    /**
     * Finds a record or object metadata.
     *
     * @param string $object
     * @param string $recordId
     * @return object|null
     */
    public function find(string $object, string $recordId): ?object;

    /**
     * Returns configured object names.
     *
     * @return array<string, string>
     */
    public function getQueryableObjectsList(): array;
}
