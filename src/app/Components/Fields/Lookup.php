<?php

namespace MM\Meros\App\Components\Fields;

use Illuminate\Support\Collection;
use MM\Meros\Contracts\Features\Integrations\ResolvesLookupOptions;
use MM\Meros\Facades\Integrations;
use MM\Meros\Facades\Support\Ajax;

class Lookup extends Select {
    /**
     * The model for the lookup to query.
     *
     * @var string
     */
    protected string $model = '';

    /**
     * The registered integration used instead of a model.
     *
     * @var string
     */
    protected string $integration = '';

    /**
     * The object for the lookup to query.
     *
     * @var string
     */
    protected string $object = '';

    /**
     * The primary key to use when querying the object.
     *
     * @var string
     */
    protected string $key = '';

    /**
     * The property to label option values by.
     *
     * @var string
     */
    protected string $labelledBy = '';

    /**
     * Query filters.
     *
     * @var array
     */
    protected array $filters = [];

    /**
     * The number of results to return per-request.
     *
     * @var integer
     */
    protected int $limit = 10;

    /**
     * WP's ajax url.
     *
     * @var string|null
     */
    private ?string $ajaxUrl = null;

    /**
     * The ajax nonce used for handling the lookup's query.
     * 
     * @var string|null
     */
    private ?string $ajaxNonce = null;

    /**
     * Hide the lookup contract in the form builder.
     *
     * @var boolean
     */
    protected static bool $showInFormBuilder = false;

    final protected function init(): void {
        parent::init();
        $this->ignoreProps(['ajaxUrl', 'ajaxNonce']);
        $this->setSerializableProperties([
            'object',
            'key',
            'labelledBy',
            'filters',
            'limit',
            'ajaxUrl',
            'ajaxNonce'
        ]);

        $this->setNonPersistableProperties([
            'ajaxUrl',
            'ajaxNonce',
        ]);
    }

    final protected function whenConfigured(): void {
        parent::whenConfigured();
        $defaultValue = $this->getDefaultValue();
        if ((array_key_exists('defaultValue', $this->passedProps) || array_key_exists('default', $this->passedProps))
            && !array_key_exists('allowsMultiple', $this->passedProps)
            && !is_bool($this->passedProps['multiple'] ?? null)
            && !(is_string($defaultValue) && str_starts_with($defaultValue, '{{') && str_ends_with($defaultValue, '}}'))
        ) {
            $this->whenDefaultSet();
        }
        $this->searchable();
        $this->initAjaxLookup();
    }

    /**
     * Initialises the wp ajax action and callback for the lookup field.
     *
     * @return void
     */
    private function initAjaxLookup(): void {
        $this->ajaxUrl = Ajax::getUrl();
        $this->ajaxNonce = Ajax::getActionNonce('meros_handle_lookup_query');

        $this->attribute('data-ajax-url', $this->ajaxUrl);
        $this->attribute('data-ajax-nonce', $this->ajaxNonce);
        $this->attribute('data-origin-name', $this->getOriginalName());
    }

    public function getAjaxUrl(): ?string {
        return $this->ajaxUrl;
    }

    public function getAjaxNonce(): ?string {
        return $this->ajaxNonce;
    }

    /**
     * Resolves options for the lookup field using the given search string.
     *
     * @param string $search
     *
     * @return array
     */
    public function resolve(string $search): array {
        return $this->resolveOptions($search, $this->key);
    }

    protected function resolveOptions(string $search, string $key): array {
        if ($search === '') {
            return [];
        }

        $query = $this->lookupQuery()
            ->where($this->labelledBy, 'LIKE', '%' . $search . '%')
            ->limit($this->limit);
        $options = $this->integration !== ''
            ? $query->get()
            : $query->get([$this->labelledBy, $key]);

        if ($options === null) {
            throw new \RuntimeException('Lookup query failed to retrieve options.');
        }
        if (!$options instanceof Collection) {
            throw new \UnexpectedValueException('Lookup queries must return a collection of options.');
        }

        return $options->mapWithKeys(function ($option) use ($key): array {
            $value = is_array($option) ? ($option[$key] ?? null) : ($option->{$key} ?? null);
            $label = is_array($option)
                ? ($option[$this->labelledBy] ?? null)
                : ($option->{$this->labelledBy} ?? null);

            if ($value === null || $label === null) {
                return [];
            }

            return [(string) $value => $label];
        })->all();
    }

    protected function lookupQuery() {
        if ($this->integration !== '') {
            if ($this->object === '') {
                throw new \LogicException('An integration lookup requires an object.');
            }
            $query = $this->lookupIntegration()->records($this->object);
        } elseif ($this->object !== '') {
            $query = $this->model::{$this->object}();
        } else {
            $query = $this->model::query();
        }

        if ($this->filters !== []) {
            foreach ($this->filters as $filter) {
                $query->where(
                    $filter['field'],
                    $filter['operator'],
                    $filter['value']
                );
            }
        }

        return $query;
    }

    /**
     * Overridden to ensure default values are resolved before rendering the lookup field.
     *
     * @return void
     */
    protected function whenDefaultSet(): void {
        parent::whenDefaultSet();

        $defaultValue = $this->getDefaultValue();
        $this->hydrateDefaultOptions(is_array($defaultValue) ? $defaultValue : [$defaultValue]);
    }

    protected function hydrateDefaultOptions(array $defaultValues): void {
        foreach ($defaultValues as $value) {
            $option = null;

            if ($this->integration !== '' && !empty($value)) {
                if ($this->object === '') {
                    throw new \LogicException('An integration lookup requires an object.');
                }
                $option = $this->lookupIntegration()->find($this->object, (string) $value);
            } elseif ($this->object !== '' && !empty($value)) {
                $option = $this->model::find($this->object, $value);
            } else if (!empty($value)) {
                $option = $this->model::find($value);
            }
            
            if ($option !== null) {
                $key = is_array($option) ? ($option[$this->key] ?? null) : ($option->{$this->key} ?? null);
                $label = is_array($option) ? ($option[$this->labelledBy] ?? null) : ($option->{$this->labelledBy} ?? null);
                if ($key !== null && $label !== null) {
                    $this->options[(string) $key] = $label;
                }
            }
        }
    }

    /**
     * Sets the model to be queried by the lookup.
     *
     * @param string $model
     *
     * @return void
     */
    final public function model(string $model): void {
        $this->model = $model;
        $this->integration = '';
    }

    /**
     * Selects a registered integration as the lookup source.
     *
     * @param string $integration
     * @return void
     */
    final public function integration(string $integration): void {
        $this->integration = $integration;
        $this->model = '';
    }

    /**
     * Resolves the configured integration and checks its lookup capability.
     *
     * @return ResolvesLookupOptions
     */
    private function lookupIntegration(): ResolvesLookupOptions {
        $integration = Integrations::connect($this->integration);
        if (!$integration instanceof ResolvesLookupOptions) {
            throw new \UnexpectedValueException("Integration '{$this->integration}' does not resolve lookup options.");
        }
        return $integration;
    }

    /**
     * Sets the object to be queried by the lookup.
     *
     * @param string $object
     *
     * @return void
     */
    final public function object(string $object): void {
        $this->object = $object;
    }

    /**
     * Sets the primary key of the object to be queried.
     *
     * @param string $key
     *
     * @return void
     */
    final public function key(string $key): void {
        $this->key = $key;
    }

    /**
     * Sets the labelledBy property which is translated into option labels for the lookup field.
     *
     * @param string $label
     *
     * @return void
     */
    final public function labelledBy(string $label): void {
        $this->labelledBy = $label;
    }

    /**
     * Adds 'where' type filters to the lookup query.
     *
     * @param string $field
     * @param string $operator
     * @param mixed  $value
     *
     * @return static
     */
    final public function filter(string $field, string $operator, mixed $value = null): static {
        $args = func_get_args();

        if (count($args) === 2) {
            $value = $operator;
            $operator = '=';
        }

        $this->filters[] = compact('field', 'operator', 'value');
        return $this;
    }

    /**
     * Adds an array of 'where' type filters to the lookup query.
     *
     * @param array $filters
     *
     * @return static
     */
    final public function filters(array $filters): static {
        foreach ($filters as $filter) {
            if (!is_array($filter)) {
                continue;
            }

            if (!array_key_exists('field', $filter) || !is_string($filter['field'])) {
                continue;
            } 

            if (!array_key_exists('operator', $filter) || !is_string($filter['operator'])) {
                continue;
            } 

            if (!array_key_exists('value', $filter) || !is_string($filter['value'])) {
                continue;
            }

            $this->filter($filter['field'], $filter['operator'], $filter['value']);
        }

        return $this;
    }

    final public function getFilters(): array {
        return $this->filters;
    }

    /**
     * Clears the current instances filters array.
     *
     * @return static
     */
    final public function clearFilters(): static {
        $this->filters = [];
        return $this;
    }

    /**
     * Sets the number of records for the query to return in each request.
     *
     * @param integer $limit
     *
     * @return void
     */
    final public function limit(int $limit): void {
        $this->limit = $limit;
    }
}