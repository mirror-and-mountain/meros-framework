<?php

namespace MM\Meros\Contracts\Features\Integrations\Concerns;

use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use MM\Meros\App\Components\Fields\Checkbox;
use MM\Meros\App\Components\Fields\Repeater;
use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Support\ExternalQuery;

trait QueriesExternalRecords {
    /**
     * Registers the queryable objects setting.
     *
     * @return void
     */
    final protected function configureQueryableObjects(): void {
        $this->settings()->add('object', function (Setting $setting) {
            $setting->name('queryable_objects');
            $setting->label('Queryable Objects');
            $setting->description('Objects available for reading, creating, and updating through this integration.');
            $setting->onUpdate(function (mixed $value, mixed $oldValue): array {
                if (!is_array($value)) {
                    throw new \InvalidArgumentException('Queryable objects must be an array.');
                }

                foreach ($value as $key => $object) {
                    if (!is_array($object) || !isset($object['object_name'])) {
                        continue;
                    }

                    $nickname = $object['object_nickname'] ?? '';
                    if ($nickname !== '') {
                        $value[$key]['object_nickname'] = $this->normalizeExternalObjectNickname($nickname);
                    }
                    $oldObject = is_array($oldValue) && is_array($oldValue[$key] ?? null) ? $oldValue[$key] : [];
                    $sameObject = ($oldObject['object_name'] ?? null) === $object['object_name'];
                    $fields = $sameObject ? ($oldObject['fields_cache'] ?? []) : [];
                    $refresh = (bool) ($object['object_update_fields'] ?? false) || $fields === [];
                    $value[$key]['object_update_fields'] = false;

                    if ($refresh) {
                        $fields = $this->loadExternalObjectFields($object['object_name']);
                        if ($fields === null) {
                            $fields = $sameObject ? ($oldObject['fields_cache'] ?? []) : [];
                        }
                    }
                    $value[$key]['fields_cache'] = $fields;
                }

                return $value;
            });
            $setting->field('repeater', function (Repeater $repeater) {
                $repeater->label('Queryable Objects');
                $repeater->allowReorder(false);
                $repeater->field('text', [])
                    ->name('object_name')
                    ->description('The exact API name of the object.')
                    ->label('Object Name');
                $repeater->field('text', [])
                    ->name('object_nickname')
                    ->description('An optional nickname for the object.')
                    ->label('Object Nickname');
                $repeater->field('text', [])
                    ->name('object_fields')
                    ->label('Object Fields')
                    ->description('Comma-separated fields allowed in queries and writes. Use "All" to allow all fields.')
                    ->default('All');
                $repeater->field('checkbox', function (Checkbox $checkbox) {
                    $checkbox->name('object_update_fields');
                    $checkbox->label('Update Fields Cache');
                    $checkbox->toggle(true);
                    $checkbox->default(false);
                });
            });
        });
    }

    /**
     * Resolves a fluent object selection by its name or nickname.
     *
     * @param string $method
     * @param array  $args
     *
     * @return ExternalQuery
     */
    public function __call(string $method, array $args = []): ExternalQuery {
        $object = ucfirst(Str::singular($method));
        if (!$this->hasQueryableObject($object)) {
            $this->logError('Method not found', 'Method "' . $method . '" does not exist on ' . static::class . '.');
            throw new \BadMethodCallException('Unknown external object selector "' . $method . '".');
        }

        return $this->externalQuery($object, isset($args[0]) && is_string($args[0]) ? $args[0] : null);
    }

    /**
     * Creates an independent query for a provider-specific or shared target.
     *
     * @param string $object
     * @param string|null $recordId
     * @return ExternalQuery
     */
    protected function externalQuery(string $object, ?string $recordId = null): ExternalQuery {
        return new ExternalQuery(
            $object,
            $recordId,
            fn (array $query, bool|array $collect) => $this->getExternalQueryResults($query, $collect),
            fn (array $query, bool $asObject) => $this->getFirstExternalRecord($query, $asObject),
            fn (array $query, array $data) => $this->createExternalRecord($query, $data),
            fn (array $query, array $data) => $this->updateExternalRecord($query, $data)
        );
    }

    /**
     * Selects the available remote objects.
     *
     * @return ExternalQuery
     */
    public function objects(): ExternalQuery {
        return $this->externalQuery('Object');
    }

    /**
     * Selects configured queryable objects.
     *
     * @return ExternalQuery
     */
    public function queryableObjects(): ExternalQuery {
        return $this->externalQuery('QueryableObject');
    }

    /**
     * Selects a remote object's metadata.
     *
     * @param string $name
     *
     * @return ExternalQuery
     */
    public function object(string $name): ExternalQuery {
        return $this->externalQuery('Object', ucfirst(Str::singular($name)));
    }

    /**
     * Selects a configured queryable object.
     *
     * @param string $objectName
     *
     * @return ExternalQuery
     */
    public function queryableObject(string $objectName): ExternalQuery {
        return $this->externalQuery('QueryableObject', $objectName);
    }

    /**
     * Selects cached fields for a queryable object.
     *
     * @param string $objectName
     *
     * @return ExternalQuery
     */
    public function objectFields(string $objectName): ExternalQuery {
        return $this->externalQuery('ObjectFields', $objectName);
    }

    /**
     * Selects a single record.
     *
     * @param string $object
     * @param string $recordId
     *
     * @return ExternalQuery
     */
    public function record(string $object, string $recordId): ExternalQuery {
        return $this->externalQuery(ucfirst(Str::singular($object)), $recordId);
    }

    /**
     * Selects records of an object type.
     *
     * @param string $object
     *
     * @return ExternalQuery
     */
    public function records(string $object): ExternalQuery {
        return $this->externalQuery(ucfirst(Str::singular($object)));
    }

    /**
     * Finds a record or a configured object's metadata.
     *
     * @param string $object
     * @param string $recordId
     *
     * @return object|null
     */
    public function find(string $object, string $recordId): ?object {
        if ($object === 'Object') {
            $result = $this->object($recordId)->get();
        } elseif ($object === 'QueryableObject' || $object === 'queryableObjects') {
            $result = $this->getQueryableObject($recordId, true);
        } else {
            $result = $this->record($object, $recordId)->get();
        }

        return is_array($result) ? (object) $result : $result;
    }

    /**
     * Executes the selected query.
     *
     * @param array $query
     * @param bool|array $collect
     *
     * @return object|array|null
     */
    private function getExternalQueryResults(array $query, bool|array $collect): object|array|null {
        $object = $query['object'];
        if ($object === 'QueryableObject' || $object === 'ObjectFields') {
            if (!$this->ready()) {
                $this->logError('Integration not ready', 'The integration is disabled or has no usable connection.');
                return null;
            }

            $collect = is_array($collect) ? true : $collect;
            $name = $query['recordId'];
            if ($object === 'QueryableObject' && $name === null) {
                $objects = $this->getQueryableObjects(true);
                return $collect ? collect($objects) : $objects;
            }
            if (!is_string($name) || $name === '') {
                return null;
            }
            $configured = $this->getQueryableObject($name, true);
            if ($object === 'QueryableObject') {
                return $collect && $configured !== null ? (object) $configured : $configured;
            }
            $fields = $configured['fields_cache'] ?? null;
            return is_array($fields) ? ($collect ? collect($fields) : $fields) : null;
        }
        $result = $this->getExternalRecords($query, $collect);
        if ($result !== null) {
            $single = $query['recordId'] !== null;
            if ($collect === false) {
                if (!is_array($result) || (!$single && (!array_is_list($result) || array_filter($result, fn ($item) => !is_array($item)) !== []))) {
                    throw new \UnexpectedValueException('External record providers must return an array for a single item or a list of arrays when collection is disabled.');
                }
            } elseif (($single && (!is_object($result) || $result instanceof Collection)) || (!$single && !$result instanceof Collection)) {
                throw new \UnexpectedValueException('External record providers must return an object for a single item or a collection for a list.');
            }
        }
        return $result;
    }

    /**
     * Reads and normalizes configured queryable objects.
     *
     * @param bool $refresh
     *
     * @return array
     */
    protected function getQueryableObjects(bool $refresh = false): array {
        $stored = $this->settings('queryable_objects', $refresh);
        $stored = is_array($stored) ? $stored : [];

        $objects = [];
        foreach ($stored as $value) {
            if (!is_array($value) || !is_string($value['object_name'] ?? null) || $value['object_name'] === '') {
                continue;
            }
            $name = $value['object_name'];
            $nickname = $value['object_nickname'] ?? '';
            $fields = $value['object_fields'] ?? '';
            if ($fields === '') {
                $fields = $this->defaultExternalObjectFields();
            } elseif ($fields !== 'All') {
                $fields = array_map('ltrim', explode(',', $fields));
                foreach ($this->requiredExternalObjectFields() as $required) {
                    if (!in_array($required, $fields, true)) {
                        $fields[] = $required;
                    }
                }
            }
            $objects[$name] = [
                'name' => $name,
                'label' => $nickname === '' ? $name : $nickname,
                'nickname' => $this->normalizeExternalObjectNickname($nickname),
                'fields' => is_array($fields) ? implode(',', $fields) : $fields,
                'fields_cache' => $value['fields_cache'] ?? [],
            ];
        }

        $objects['Object'] = ['name' => 'Object', 'nickname' => '', 'fields' => 'All'];
        return $objects;
    }

    /**
     * Returns configured object names for selection fields.
     *
     * @return array<string, string>
     */
    public function getQueryableObjectsList(): array {
        $objects = $this->getQueryableObjects();
        unset($objects['Object']);
        return array_combine(array_keys($objects), array_keys($objects));
    }

    /**
     * Resolves a configured object by name or nickname.
     *
     * @param string $objectName
     * @param bool   $refresh
     *
     * @return array|null
     */
    protected function getQueryableObject(string $objectName, bool $refresh = false): ?array {
        $objects = $this->getQueryableObjects($refresh);
        if (array_key_exists($objectName, $objects)) {
            return $objects[$objectName];
        }
        $nickname = $this->normalizeExternalObjectNickname($objectName);
        foreach ($objects as $object) {
            if ($nickname !== '' && ($object['nickname'] ?? '') === $nickname) {
                return $object;
            }
        }
        return null;
    }

    /**
     * Checks whether an object can be selected.
     *
     * @param string $objectName
     *
     * @return bool
     */
    protected function hasQueryableObject(string $objectName): bool {
        return $this->getQueryableObject($objectName) !== null;
    }

    /**
     * Normalizes an object nickname for fluent method selection.
     *
     * @param string $nickname
     *
     * @return string
     */
    private function normalizeExternalObjectNickname(string $nickname): string {
        return Str::snake(Str::camel(Str::replace('-', '_', $nickname)));
    }

    /**
     * Returns fields used when none are specified.
     *
     * @return array<string>
     */
    protected function defaultExternalObjectFields(): array {
        return [];
    }

    /**
     * Returns fields that must be included in explicit field lists.
     *
     * @return array<string>
     */
    protected function requiredExternalObjectFields(): array {
        return [];
    }

    /**
     * Retrieves field metadata for a remote object, or null on failure.
     *
     * @param string $objectName
     *
     * @return array|null
     */
    abstract protected function loadExternalObjectFields(string $objectName): ?array;

    /**
     * Executes a provider-specific read. A false $collect returns an associative
     * array for one item or a list of associative arrays; otherwise return an
     * object for one item or a collection for a list. Return null on failure.
     *
     * @param array $query
     * @param bool|array $collect
     * @return object|array|null
     */
    abstract protected function getExternalRecords(array $query, bool|array $collect): object|array|null;

    /**
     * Retrieves the first provider-specific record.
     *
     * @param array $query
     * @param bool $asObject
     * @return object|array|null
     */
    protected function getFirstExternalRecord(array $query, bool $asObject): object|array|null {
        $result = $this->getExternalQueryResults($query, false);
        if (!is_array($result) || $result === []) {
            return null;
        }
        $multiple = $query['recordId'] === null || $query['object'] === 'ObjectFields';
        $record = $multiple ? reset($result) : $result;
        if (!is_array($record)) {
            return null;
        }
        return $asObject ? (object) $record : $record;
    }

    /**
     * Creates a provider-specific record.
     *
     * @param array $query
     * @param array $data
     * @return object|null
     */
    abstract protected function createExternalRecord(array $query, array $data): ?object;

    /**
     * Updates a provider-specific record.
     *
     * @param array $query
     * @param array $data
     * @return bool
     */
    abstract protected function updateExternalRecord(array $query, array $data): bool;
}
