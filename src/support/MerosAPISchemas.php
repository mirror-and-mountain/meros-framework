<?php

namespace MM\Meros\Support;

use Illuminate\Support\Facades\File;
use MM\Meros\App\Components\Fields\Repeater;
use MM\Meros\App\Content\Form as FormPostType;
use MM\Meros\App\Content\FormTemplate;
use MM\Meros\Contracts\Features\Components\Field;
use MM\Meros\Contracts\Features\Components\FieldRow;
use MM\Meros\Contracts\Features\Content\Interfaces\FormHost;
use MM\Meros\Contracts\Features\Content\PostType;
use MM\Meros\Contracts\Features\Data\PostMeta;
use MM\Meros\Contracts\Features\Data\PostMetaContainer;
use MM\Meros\Facades\Components\Fields;
use MM\Meros\Facades\Components\FieldGroups;
use MM\Meros\Facades\Components\Forms;
use MM\Meros\Facades\Data\PostMetaDefinitions;

final class MerosAPISchemas {
    /**
     * Returns an explicit allowlist of writable WordPress post properties.
     *
     * @return array
     */
    public function postProperties(): array {
        $properties = [];

        foreach (['post_title', 'post_content', 'post_excerpt', 'post_name', 'post_password'] as $name) {
            $properties[$name] = ['type' => 'string'];
        }

        $properties['post_status'] = ['enum' => ['draft', 'pending', 'publish', 'private'], 'default' => 'draft'];
        $properties['post_parent'] = ['type' => 'integer', 'minimum' => 0];
        $properties['menu_order'] = ['type' => 'integer'];

        return $properties;
    }

    /**
     * Resolves current metadata definitions independently of cached schemas.
     *
     * @param PostType $type The post type.
     * @return array<string, array{container: PostMetaContainer, item: PostMeta}>
     */
    public function metadata(PostType $type): array {
        $metadata = [];

        foreach ($type->getMetaContainers() as $container) {
            foreach (PostMetaDefinitions::checkout($container->getProvider())->forMerosRest($container) as $item) {
                $name = $item->getName();

                if (isset($this->postProperties()[$name]) || isset($metadata[$name]) || in_array($name, ['ID', 'guid', 'post_type', 'taxonomies', 'form_structure', 'form_settings'], true)) {
                    throw new \LogicException("Ambiguous API metadata name: {$name}.");
                }

                $metadata[$name] = ['container' => $container, 'item' => $item];
            }
        }

        return $metadata;
    }

    /**
     * Returns the settings container's canonical name for a form host.
     *
     * @param PostType $type The form post type.
     * @return string
     */
    public function settingsName(PostType $type): string {
        return $type instanceof FormTemplate ? 'form_template_settings' : ($type instanceof FormPostType ? 'form_settings' : 'form_host_settings');
    }

    /**
     * Generates a complete, self-contained JSON Schema for API writes.
     *
     * @param PostType $type The exposed post type.
     * @return array
     */
    public function generate(PostType $type): array {
        if (!$type->isShownInMerosRest()) {
            throw new \LogicException('This post type is excluded from the Meros API.');
        }

        $properties = $this->postProperties();
        $settings = [];

        foreach ($this->metadata($type) as $name => $definition) {
            $schema = $this->itemSchema($definition['item']);

            if ($type instanceof FormHost && $definition['container']->getName() === $this->settingsName($type)) {
                if (!($type instanceof FormTemplate) && in_array($name, ['form_template', 'form_template_id'], true)) {
                    continue;
                }

                $settings[$name] = $schema;
            } else {
                $properties[$name] = $schema;
            }
        }

        $schema = [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => $type->getLabel() ?: $type->getHandle(),
            'type' => 'object',
            'properties' => $properties,
            'additionalProperties' => false,
        ];

        $taxonomies = [];

        foreach ($type->getTaxonomyHandles() as $handle) {
            $taxonomies[$handle] = ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'uniqueItems' => true];
        }

        $schema['properties']['taxonomies'] = ['type' => 'object', 'properties' => (object) $taxonomies, 'additionalProperties' => false];

        if ($type instanceof FormHost) {
            $schema['properties']['form_settings'] = ['type' => 'object', 'properties' => (object) $settings, 'additionalProperties' => false];
            $schema['properties']['form_structure'] = ['$ref' => '#/$defs/form'];

            if (!($type instanceof FormTemplate)) {
                if (isset($schema['properties']['form_template'])) {
                    throw new \LogicException('Ambiguous API metadata name: form_template.');
                }

                $schema['properties']['form_template'] = ['type' => 'string', 'minLength' => 1];
            }

            $schema['$defs'] = $this->components($type);
        }

        return $schema;
    }

    /**
     * Describes the stored value of a metadata item, not its editor configuration.
     *
     * @param PostMeta $item The metadata definition.
     * @return array
     */
    private function itemSchema(PostMeta $item): array {
        if ($item->getName() === 'form_actions') {
            return ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['action' => ['type' => 'string', 'minLength' => 1]], 'required' => ['action']]];
        }

        return $this->valueSchema($item->getDataType(), $item->getNestedDataType(), $item->getField());
    }

    /**
     * Describes scalar values and recursively defined repeater rows.
     *
     * @param string $type The declared data type.
     * @param string $nested The declared array item type.
     * @param Field|null $field The associated editor field.
     * @return array
     */
    private function valueSchema(string $type, string $nested = '', ?Field $field = null): array {
        $schema = ['type' => str_starts_with($type, 'array') ? 'array' : $type];

        if ($schema['type'] === 'array' && $nested !== '') {
            $schema['items'] = ['type' => $nested];
        }

        if ($field instanceof Repeater) {
            $properties = [];
            $required = [];

            foreach ($field->getFields(true) as $child) {
                $parts = explode('.', $child->getDataType(), 2);
                $nestedType = ($parts[1] ?? '') === 'scalar' ? 'string' : ($parts[1] ?? '');
                $properties[$child->getName()] = $this->valueSchema($parts[0], $nestedType, $child);

                if ($child->isRequired()) {
                    $required[] = $child->getName();
                }
            }

            $schema['items'] = ['type' => 'object', 'properties' => (object) $properties, 'additionalProperties' => false];

            if ($required !== []) {
                $schema['items']['required'] = $required;
            }
        }

        return $schema;
    }

    /**
     * Composes reusable schemas for all registered field types and nested containers.
     *
     * @param PostType $type The form host providing component context.
     * @return array
     */
    private function components(PostType $type): array {
        $provider = $type->getProvider();

        $definitions = [
            'form' => Forms::checkout($provider)->make()->getStorageSchema(),
            'group' => FieldGroups::checkout($provider)->make()->getStorageSchema(),
            'row' => FieldRow::make($provider)->getStorageSchema(),
        ];

        foreach (['form', 'group'] as $container) {
            $definitions[$container]['properties']['fields'] = ['type' => 'array', 'items' => ['$ref' => '#/$defs/field']];
            unset($definitions[$container]['required']);
            $definitions[$container]['oneOf'] = [['required' => ['rows']], ['required' => ['fields']]];
        }

        $alternatives = [];

        foreach (Fields::getRegisteredFeatures() as $registered) {
            $class = $registered['class'];
            $field = Fields::checkout($registered['provider'])->makeFrom($class);
            $key = 'field-' . $registered['alias'];
            $definitions[$key] = $field->getStorageSchema();
            $alternatives[] = ['$ref' => '#/$defs/' . $key];
        }

        $definitions['field'] = $alternatives === [] ? false : ['anyOf' => $alternatives];

        return $definitions;
    }

    /**
     * Returns the cache file path, rejecting invalid handles.
     *
     * @param PostType $type The post type.
     * @return string
     */
    public function path(PostType $type): string {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $type->getHandle())) {
            throw new \LogicException('Invalid post type handle for schema caching.');
        }

        return app()->storagePath('framework/cache/meros-api/schemas/' . $type->getHandle() . '.json');
    }

    /**
     * Regenerates and atomically publishes the cached schema.
     *
     * @param PostType $type The post type.
     * @return string The published file path.
     */
    public function publish(PostType $type): string {
        $path = $this->path($type);
        $schema = $this->generate($type);

        File::ensureDirectoryExists(dirname($path));
        File::replace($path, json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * Loads the cached schema, generating it on first use.
     *
     * @param PostType $type The post type.
     * @return object
     */
    public function load(PostType $type): object {
        $path = $this->path($type);

        if (!File::exists($path)) {
            $this->publish($type);
        }

        $schema = json_decode(File::get($path), false, 512, JSON_THROW_ON_ERROR);

        if (!is_object($schema) || ($schema->{'$schema'} ?? null) !== 'https://json-schema.org/draft/2020-12/schema') {
            throw new \UnexpectedValueException('Invalid cached Meros API schema. Regenerate it with WP-CLI.');
        }

        return $schema;
    }
}
