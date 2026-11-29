<?php

namespace MM\Meros\Support;

use Closure;

final class ExternalQuery {
    private array $query;

    /**
     * Creates an independent query for a provider integration.
     *
     * @param string $object
     * @param string|null $recordId
     * @param Closure $read
     * @param Closure $first
     * @param Closure $create
     * @param Closure $update
     * @return void
     */
    public function __construct(
        string $object,
        ?string $recordId,
        private Closure $read,
        private Closure $first,
        private Closure $create,
        private Closure $update
    ) {
        $this->query = ['object' => $object, 'recordId' => $recordId, 'wheres' => [], 'limit' => 200];
    }

    /**
     * Adds a filter to the selected query.
     *
     * @param string $field
     * @param mixed $operator
     * @param mixed $value
     * @return static
     */
    public function where(string $field, mixed $operator, mixed $value = null): static {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        $this->query['wheres'][] = compact('field', 'operator', 'value');
        return $this;
    }

    /**
     * Sets the maximum number of results.
     *
     * @param int $limit
     * @return static
     */
    public function limit(int $limit): static {
        $this->query['limit'] = $limit;
        return $this;
    }

    /**
     * Retrieves the selected data.
     *
     * @param bool|array $collect Return a collection for lists or an object for a single item.
     * @return object|array|null
     */
    public function get(bool|array $collect = true): object|array|null {
        return ($this->read)($this->query, $collect);
    }

    /**
     * Retrieves the first selected item.
     *
     * @param bool $asObject
     * @return object|array|null
     */
    public function first(bool $asObject = true): object|array|null {
        return ($this->first)($this->query, $asObject);
    }

    /**
     * Creates a record for the selected object.
     *
     * @param array $data
     * @return object|null
     */
    public function create(array $data): ?object {
        return ($this->create)($this->query, $data);
    }

    /**
     * Updates the selected record.
     *
     * @param array $data
     * @return bool
     */
    public function update(array $data): bool {
        return ($this->update)($this->query, $data);
    }
}
