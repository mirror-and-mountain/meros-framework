<?php

namespace MM\Meros\Contracts\Features\Content;

use Closure;
use Illuminate\Support\Str;
use Illuminate\Support\Collection;

use MM\Meros\App\Models\Post;
use MM\Meros\App\Models\Term;
use MM\Meros\App\Models\PostMeta as PostMetaModel;
use Illuminate\Database\Eloquent\ModelInspector;

use MM\Meros\Contracts\Feature;
use MM\Meros\Contracts\Features\Components\FieldGroup;
use MM\Meros\Contracts\Features\Components\DynamicBlock;

use MM\Meros\Contracts\Features\Makeable;
use MM\Meros\Contracts\Features\Registrable;

use MM\Meros\Contracts\Features\Data\PostMeta;
use MM\Meros\Contracts\Features\Data\PostMetaContainer;

use MM\Meros\Contracts\Features\Concerns\IsMakeable;
use MM\Meros\Contracts\Features\Concerns\IsRegistrable;
use MM\Meros\Contracts\Features\Concerns\IsHookable;

use MM\Meros\Contracts\Features\Concerns\InstantiatesItems;
use MM\Meros\Contracts\Features\Concerns\MakesItems;

use MM\Meros\Facades\Data\PostMetaContainers;
use MM\Meros\Facades\Data\PostMetaDefinitions;

// Here - setup post type options/settings containers.

class PostType extends Feature implements Makeable, Registrable {
    /**
     * The post type's handle (name).
     *
     * @var string
     */
    protected string $handle = '';

    /**
     * The post type's singular label.
     *
     * @var string
     */
    protected string $singularLabel = '';
    
    /**
     * The post type's plural label.
     *
     * @var string
     */
    protected string $pluralLabel = '';

    /**
     * An array of arguments for registering the post type.
     *
     * @var array
     */
    protected array $args = ['supports' => ['title', 'editor']];

    /**
     * The taxonomy features associated with this post type.
     *
     * @var array<Taxonomy>
     */
    private array $taxonomyFeatures = [];

    /**
     * An array of associated post meta containers for this post type.
     *
     * @var array<PostMetaContainer|array>
     */
    protected array $metaContainers = [];

    /**
     * An array of metaBlocks created for this post type
     *
     * @var array<DynamicBlock>
     */
    private array $metaBlocks = [];

    /**
     * An optional render callback called by a 'content' filter if set.
     *
     * @var Closure|null
     */
    protected ?Closure $renderCallback = null;

    /**
     * Whether the post type is a core post type (like 'post' or 'page').
     *
     * @var boolean
     */
    protected bool $isCore = false;

    use IsRegistrable, 
        IsMakeable, 
        IsHookable,
        InstantiatesItems,
        MakesItems;

    // =========================================================================
    // Initialisation
    // =========================================================================

    final protected function init(): void {
        $this->identifier('handle', 'slug');
        $this->setHook('init', [$this, 'register']);
        $this->hook();
    }

    /**
     * Instantiates and configures the post meta containers associated with this post type, if defined as arrays of properties.
     *
     * @return void
     */
    final protected function whenConfigured(): void {
        if ($this->creationMethod === 'made_from_class' && $this->handle === '') {
            $this->handle(Str::slug(class_basename($this)));
            $this->label(class_basename($this));
        }

        $this->associateTaxonomies();
        $this->initMetaContainers();

        if ($this->metaBlocks !== []) {
            $this->configureMetaBlocks();
        }

        // Fire any actions to run once the cpt is configured.
        do_action("meros_after_post_type_configured_{$this->getHandle()}");
    }

    /**
     * Initialises meta containers provided as arrays.
     *
     * @return void
     */
    private function initMetaContainers(): void {
        if (empty($this->metaContainers) || !($this->metaContainers[0] instanceof PostMetaContainer)) {
            return;
        }

        foreach ($this->metaContainers as $index => $properties) {
            if (is_string($properties) && Str::contains($properties, '\\')) {
                $class = $properties;
                $this->metaContainers[$index] = $this->makeItemFrom($class, PostMetaContainer::class);
            }

            else if (is_array($properties) && !empty($properties['name']) ?? '') {
                $name = $properties['name'];
                $properties = $properties['properties'] ?? [];

                if ($this->itemIsRegistered($name, PostMetaContainer::class)) {
                    $this->metaContainers[$index] = $this->makeItemFrom(
                        $name,
                        PostMetaContainer::class,
                        $properties
                    );
                }

                else {
                    $this->metaContainers[$index] = $this->makeItem(
                        PostMetaContainer::class,
                        $properties
                    );
                }

                if ($this->metaContainers[$index] instanceof PostMetaContainer) {
                    $this->metaContainers[$index]->postType($this->handle);
                }
            }
        }
        
    }

    /**
     * Filters 'allowed blocks' to exclude any metaBlocks added to the 
     * post type when the current post type is not this one.
     *
     * @return void
     */
    private function configureMetaBlocks(): void {
        if ($this->metaBlocks === []) {
            return;
        }

        $names = [];
        foreach ($this->metaBlocks as $block) {
            if (!($block instanceof DynamicBlock)) {
                continue;
            }

            $names[] = $block->getName();
        }

        add_filter( 'allowed_block_types_all', function (array|bool $allowedBlocks, \WP_Block_Editor_Context $context) use ($names) {
            if ($context->post instanceof \WP_Post) {
                $post = $context->post;

                if ($post->post_type !== $this->handle) {
                    if (is_array($allowedBlocks)) {
                        return array_values(array_diff($allowedBlocks, $names));
                    }

                    if ($allowedBlocks === true) {
                        $blocks = \WP_Block_Type_Registry::get_instance()->get_all_registered();

                        if (!is_array($blocks)) {
                            return $allowedBlocks;
                        }

                        $blocks = array_keys($blocks);

                        return array_values(array_diff($blocks, $names));
                    }
                }
            }

            return $allowedBlocks;
        }, 20, 2);
    }

    /**
     * Helper to register a meta box for this post type.
     *
     * @param string  $id
     * @param string  $title
     * @param Closure $callback
     * @param string  $context
     * @param string  $priority
     *
     * @return void
     */
    final public function metaBox(string $id, string $title, Closure $callback, string $context = 'advanced', string $priority = 'default'): void {
        add_action("add_meta_boxes_{$this->handle}", function () use ($id, $title, $callback, $context, $priority) {
            add_meta_box($id, $title, $callback, $this->handle, $context, $priority);
        });
    }

    /**
     * Marks the post type as a core post type, which prevents it from being registered by the framework.
     *
     * @param boolean $isCore
     *
     * @return static
     */
    final public function core(bool $isCore = true): static {
        $this->isCore = $isCore;
        return $this;
    }

    // =========================================================================
    // Hooking
    // =========================================================================

    final public function register(): void {
        $this->associateTaxonomies();

        if ($this->isCore || empty($this->handle)) {
            return;
        }

        if (in_array($this->handle, get_post_types())) {
            return;
        }

        register_post_type($this->handle, array_merge($this->args, ['description' => $this->getDescription()]));
        $this->associateTaxonomies();
    }

    /**
     * Sets a render callback for the post type, which will be called when rendering the post content.
     *
     * @param Closure $callback
     *
     * @return static
     */
    final public function render(Closure $callback): static {
        if ($this->renderCallback === null) {
            $this->renderCallback = $callback;
            add_filter('the_content', function (string $content) {
                if (is_singular($this->handle) && $this->renderCallback !== null) {
                    $id = get_the_ID();
                    $model = Post::find($id);
                    return call_user_func($this->renderCallback, $content, $id, $model);
                }

                return $content;
            });
        }

        return $this;
    }

    // =========================================================================
    // Post Meta Association & Data
    // =========================================================================

    /**
     * Associates a post meta container with this post type.
     *
     * @param PostMetaContainer|array $callbackOrProps The post meta container instance or an array of properties to create one.
     *
     * @return PostMetaContainer The associated post meta container instance.
     */
    final public function meta(
        PostMetaContainer|Closure|string $containerOrClosure, 
        Closure|array                    $callbackOrProps = []
    ): PostMetaContainer {
        if (is_string($containerOrClosure)) {
            $classOrAlias = $containerOrClosure;

            // Check if the container has been registered with the PostMetaContainers register
            // If registered, set up the instance, or make a new one if not registered
            $container = $this->itemIsRegistered($classOrAlias, PostMetaContainer::class) 
                ? $this->makeItemFrom(
                    $classOrAlias,
                    PostMetaContainer::class,
                    $callbackOrProps,
                )
                : $this->makeItem(
                    PostMetaContainer::class,
                    $callbackOrProps,
                    ['name' => $classOrAlias]
                );

            if ($container instanceof PostMetaContainer) {
                $container->postType($this->handle);
                $this->metaContainers[] = $container;
            }
        }
    
        // Create a new container instance with the provided closure
        else if ($containerOrClosure instanceof Closure) {
            $closure = $containerOrClosure;
            $container = $this->makeItem(PostMetaContainer::class, $closure);

            if ($container instanceof PostMetaContainer) {
                $container->postType($this->handle);
                $this->metaContainers[] = $container;
            }
        }

        else {
            $container = $containerOrClosure;
            $container->postType($this->handle);
            $this->metaContainers[] = $container;
        }

        return $container;
    }

    /**
     * Associates a field group with this post type, converting it into a post meta container and adding it to the post type's meta containers.
     *
     * @param FieldGroup|Closure|string $fieldGroupOrClosure
     * @param array                     $callbackOrProps
     *
     * @return PostMetaContainer
     */
    final public function fields(FieldGroup|Closure|string $fieldGroupOrClosure, Closure|array $callbackOrProps = []): PostMetaContainer {
        $fieldGroup = null;

        // See if a container has already been created for this field group.
        if (is_string($fieldGroupOrClosure)) {
            $classOrAlias = $fieldGroupOrClosure;

            $alias = Str::contains($classOrAlias, '\\') 
                ? Str::slug(class_basename($classOrAlias)) 
                : $classOrAlias;

            $containerName = '_meros_' . Str::replace('-', '_', $alias);
            $container = PostMetaContainers::all()->firstWhere(function (PostMetaContainer $container) use ($containerName) {
                return $container->getName(true) === $containerName;
            });

            // Add this post type to the existing container and return it
            if ($container !== null && $container instanceof PostMetaContainer) {
                $container->postType($this->handle);
                $this->metaContainers[] = $container;
                return $container;
            }

            // If no existing container was found, setup the field group
            $fieldGroup = $this->getItem($classOrAlias, FieldGroup::class) ??
                $this->makeItemFrom(
                    $classOrAlias,
                    FieldGroup::class,
                    $callbackOrProps
                );
        }

        // Create a new field group from the provided closure
        else if ($fieldGroupOrClosure instanceof Closure) {
            $closure = $fieldGroupOrClosure;
            $fieldGroup = $this->makeItem(FieldGroup::class, $closure);
        }

        else {
            $fieldGroup = $fieldGroupOrClosure;
        }

        if ($fieldGroup === null || !($fieldGroup instanceof FieldGroup)) {
            throw new \InvalidArgumentException('The provided field group is not a valid FieldGroup instance or could not be resolved.');
        }

        // Convert the field group into a post meta container and associate it with this post type
        $container = $this->convertFieldGroupToMeta($fieldGroup);

        if ($container instanceof PostMetaContainer) {
            $this->metaContainers[] = $container;
        } else {
            throw new \RuntimeException('Failed to convert the provided FieldGroup into a PostMetaContainer.');
        }

        return $container;
    }

    /**
     * Converts a FieldGroup instance into a PostMetaContainer and associates it with this post type.
     *
     * @param FieldGroup $fieldGroup The FieldGroup instance to convert.
     *
     * @return PostMetaContainer|null The converted PostMetaContainer, or null if conversion failed.
     */
    private function convertFieldGroupToMeta(FieldGroup $fieldGroup): ?PostMetaContainer {
        $id     = $fieldGroup->getId();
        $name   = $fieldGroup->getName();
        $title  = $fieldGroup->getTitle();
        $fields = $fieldGroup->getFields();

        if (empty($fields)) {
            return null;
        }

        $containerName = $name !== '' ? $name : Str::replace('-', '_', $id);
        $container = $this->makeItem(
            PostMetaContainer::class,
            [
                'name'        => $containerName,
                'label'       => $title,
                'description' => $fieldGroup->getDescription()
            ]
        );

        if (!($container instanceof PostMetaContainer)) {
            return null;
        }

        $container->postType($this->handle);
        $container->fieldGroup($id);

        foreach ($fields as $field) {
            $type    = $field->getDataType();
            $name    = $field->getName();
            $default = $field->getDefaultValue();
            $description = $field->getDescription();

            $container->add(function ($item) use ($type, $name, $default, $description, $field) {
                if ($type === 'array.scalar') {
                    $type = 'array';
                }

                if ($type === 'array.object') {
                    $type = 'object';
                }

                $item->{$type}($name);
                $item->description($description);

                if ($default !== null) {
                    $item->default($default);
                }

                $item->__addExistingField($field);
            });   
        }

        return $container;
    }

    /**
     * Attempts to retrieve a meta container by its name, optionally considering the prefix.
     *
     * @param string  $name
     * @param boolean $withPrefix
     *
     * @return PostMetaContainer|null
     */
    protected function getContainer(string $name, bool $withPrefix = false): ?PostMetaContainer {
        return collect($this->metaContainers)
            ->firstWhere(function (PostMetaContainer $container) use ($name, $withPrefix) {
                return $container->getName($withPrefix) === $name;
            });
    }

    /**
     * Retrieves the fields associated with the post type, if any exist.
     *
     * @param boolean $collect
     *
     * @return Collection|array|null
     */
    final public function getFields(bool $collect = false): Collection|array|null {
        if ($this->metaContainers === []) {
            return null;
        }

        $fields = [];

        foreach ($this->metaContainers as $container) {
            if ($container instanceof PostMetaContainer) {
                $name = $container->getName();
                $fields[$name] = $container->getFields();
            }
        }

        return empty($fields) ? null : ($collect ? collect($fields) : $fields);
    }

    /**
     * Returns a post of this type's properties using the given ID. If no ID is provided,
     * properties for the post type with their default values will be returned instead.
     * Includes assigned term arrays grouped by associated taxonomy handle under
     * 'taxonomies', with empty lists for unassigned taxonomies or when no ID is provided.
     *
     * @param integer|null $postId
     * @param boolean      $refresh
     * @param boolean      $excludeSensitive Include only metadata exposed to the Meros API.
     *
     * @return array
     */
    public function inspect(?int $postId = null, bool $refresh = false, bool $excludeSensitive = false): array {
        $data = [];
        $post = null;
        $taxonomyHandles = array_values(array_unique(array_merge(
            $this->args['taxonomies'] ?? [],
            array_map(fn (Taxonomy $taxonomy): string => $taxonomy->getHandle(), $this->taxonomyFeatures),
            get_object_taxonomies($this->handle)
        )));

        if (is_int($postId)) {
            $post = Post::with('taxonomies.term')
                ->where('post_type', $this->handle)
                ->where('ID', $postId)
                ->first();

            $data = $post instanceof Post ? $post->toArray() : [];
        } else {
            $data = $this->getDefaultProperties();
        }

        $metaContainerNames = [];
        foreach ($this->metaContainers as $container) {
            if (!($container instanceof PostMetaContainer)) {
                continue;
            }

            $values = $postId !== null
                ? $container->value($postId, $refresh)
                : $container->getDefault();

            if ($excludeSensitive) {
                $visibleNames = [];
                foreach (PostMetaDefinitions::checkout($container->getProvider())->forMerosRest($container) as $item) {
                    if ($item->getName() !== 'post_password') {
                        $visibleNames[$item->getName()] = true;
                    }
                }
                $values = array_intersect_key($values, $visibleNames);
            }

            $data = array_merge($data, $values);

            $metaContainerNames[] = $container->getName(true);
        }

        if ($postId !== null && !$excludeSensitive) {
            $otherMeta = PostMetaModel::where('post_id', $postId)
                ->whereNotIn('meta_key', $metaContainerNames)
                ->get();

            if ($otherMeta !== null && $otherMeta->isNotEmpty()) {
                $formatted = collect($otherMeta->toArray())
                    ->pluck('meta_value', 'meta_key')
                    ->all();

                if (is_array($formatted) && !empty($formatted)) {
                    $data = array_merge($data, $formatted);
                }
            } 
        }

        $data['taxonomies'] = array_fill_keys($taxonomyHandles, []);
        if ($post instanceof Post) {
            foreach ($post->taxonomies as $taxonomy) {
                if (!array_key_exists($taxonomy->taxonomy, $data['taxonomies'])) {
                    continue;
                }

                $term = $taxonomy->term;
                if (!($term instanceof Term)) {
                    throw new \RuntimeException("Taxonomy record '{$taxonomy->getKey()}' references a missing term.");
                }

                $data['taxonomies'][$taxonomy->taxonomy][] = $term->toArray();
            }
        }

        if ($excludeSensitive) {
            unset($data['post_password']);
        }

        return $data;
    }

    /**
     * Returns the post type's properties in a schema format.
     *
     * @return array
     */
    final public function getSchema(): array {
        $data = $this->getDefaultProperties();

        $inferSchema = function (mixed $value) use (&$inferSchema): array {
            if ($value === null) {
                return ['type' => 'null'];
            }

            if (is_array($value)) {
                if ($value === []) {
                    return [
                        'type' => 'array',
                        'items' => [],
                    ];
                }

                if (array_is_list($value)) {
                    $item = reset($value);

                    return [
                        'type' => 'array',
                        'items' => $inferSchema($item),
                    ];
                }

                $properties = [];

                foreach ($value as $key => $item) {
                    $properties[(string) $key] = array_merge(
                        $inferSchema($item),
                        ['default' => $item]
                    );
                }

                return [
                    'type' => 'object',
                    'properties' => $properties,
                ];
            }

            return [
                'type' => match (gettype($value)) {
                    'boolean' => 'boolean',
                    'integer' => 'integer',
                    'double' => 'number',
                    'object' => 'object',
                    default => 'string',
                },
            ];
        };

        $schema = [];

        $schema['title'] = $this->singularLabel !== ''
            ? $this->singularLabel
            : $this->getHandle();

        if ($this->getDescription() !== '') {
            $schema['description'] = $this->getDescription();
        }


        $schema = array_merge($schema, $inferSchema($data));

        foreach ($this->metaContainers as $container) {
            if (!($container instanceof PostMetaContainer)) {
                continue;
            }

            $schema['properties'] = array_merge(
                $schema['properties'],
                $container->getSchema()['schema']['properties'] ?? []
            );
        }

        return $schema;
    }

    /**
     * Returns the default properties for this post type.
     *
     * @return array
     */
    private function getDefaultProperties(): array {
        $inspector  = new ModelInspector(app());
        $attributes = $inspector->inspect(Post::class)->attributes;
        $data       = $attributes->mapWithKeys(function ($attribute) {
            return [$attribute['name'] => $attribute['default']];
        })->all();

        $data['post_type'] = $this->handle;

        return $data;
    }

    // =========================================================================
    // Attribute Setters
    // =========================================================================

    /**
     * Sets the post type's handle.
     *
     * @param string $handle The handle to set.
     * @return static
     */
    final public function handle(string $handle): static {
        return $this->setIdentifier($handle, false);
    }

    /**
     * Sets the post type's handle (alias for handle method).
     *
     * @param string $name The name to set as the handle.
     * @return static
     */
    final public function name(string $name): static {
        return $this->handle($name);
    }

    /**
     * Sets the singular and plural labels for the post type.
     *
     * @param string $singularLabel The singular label for the post type.
     * @param string $pluralLabel   The plural label for the post type. If empty, it will be generated by pluralizing the singular label.
     *
     * @return static
     */
    final public function label(string $singularLabel, string $pluralLabel = ''): static {
        $this->singularLabel = $singularLabel;
        $this->pluralLabel   = $pluralLabel !== '' ? $pluralLabel : Str::plural($singularLabel);

        if (!isset($this->args['labels'])) {
            $this->labels([]); // Initialise default labels if they haven't been set yet
        }

        return $this;
    }

    /**
     * Sets the labels for the post type using an array of label overrides.
     *
     * @param array $labels An associative array of label keys and their corresponding values. 
     *                      Any labels not provided will be generated based on the singular and plural labels.
     * 
     * @return static
     */
    final public function labels(array $labels): static {
        $parsedLabels = [
            'name'                      => $labels['name'] ?? $this->pluralLabel,
            'singular_name'             => $labels['singular_name'] ?? $this->singularLabel,
            'add_new'                   => $labels['add_new'] ?? 'Add ' . $this->singularLabel,
            'add_new_item'              => $labels['add_new_item'] ?? 'Add New ' . $this->singularLabel,
            'edit_item'                 => $labels['edit_item'] ?? 'Edit ' . $this->singularLabel,
            'new_item'                  => $labels['new_item'] ?? 'New ' . $this->singularLabel,
            'view_item'                 => $labels['view_item'] ?? 'View ' . $this->singularLabel,
            'view_items'                => $labels['view_items'] ?? 'View ' . $this->pluralLabel,
            'search_items'              => $labels['search_items'] ?? 'Search ' . $this->pluralLabel,
            'not_found'                 => $labels['not_found'] ?? 'No ' . $this->pluralLabel . ' found',
            'not_found_in_trash'        => $labels['not_found_in_trash'] ?? 'No ' . $this->pluralLabel . ' found in Trash',
            'parent_item_colon'         => $labels['parent_item_colon'] ?? 'Parent ' . $this->singularLabel . ':',
            'all_items'                 => $labels['all_items'] ?? 'All ' . $this->pluralLabel,
            'archives'                  => $labels['archives'] ?? $this->singularLabel . ' Archives',
            'attributes'                => $labels['attributes'] ?? $this->singularLabel . ' Attributes',
            'insert_into_item'          => $labels['insert_into_item'] ?? 'Insert into ' . $this->singularLabel,
            'uploaded_to_this_item'     => $labels['uploaded_to_this_item'] ?? 'Uploaded to this ' . $this->singularLabel,
            'featured_image'            => $labels['featured_image'] ?? 'Featured Image',
            'set_featured_image'        => $labels['set_featured_image'] ?? 'Set featured image',
            'remove_featured_image'     => $labels['remove_featured_image'] ?? 'Remove featured image',
            'use_featured_image'        => $labels['use_featured_image'] ?? 'Use as featured image',
            'menu_name'                 => $labels['menu_name'] ?? $this->pluralLabel,
            'filter_items_list'         => $labels['filter_items_list'] ?? 'Filter ' . $this->pluralLabel . ' list',
            'items_list_navigation'     => $labels['items_list_navigation'] ?? $this->pluralLabel . ' list navigation',
            'items_list'                => $labels['items_list'] ?? $this->pluralLabel . ' list',
            'item_published'            => $labels['item_published'] ?? $this->singularLabel . ' published',
            'item_published_privately'  => $labels['item_published_privately'] ?? $this->singularLabel . ' published privately',
            'item_reverted_to_draft'    => $labels['item_reverted_to_draft'] ?? $this->singularLabel . ' reverted to draft',
            'item_scheduled'            => $labels['item_scheduled'] ?? $this->singularLabel . ' scheduled',
            'item_updated'              => $labels['item_updated'] ?? $this->singularLabel . ' updated',
            'item_trashed'              => $labels['item_trashed'] ?? $this->singularLabel . ' trashed',
            'item_link'                 => $labels['item_link'] ?? 'View ' . $this->singularLabel . ' link',
            'item_link_description'     => $labels['item_link_description'] ?? 'A link to a ' . $this->singularLabel,
        ];

        $this->args['labels'] = $parsedLabels;
        return $this;
    }

    /**
     * Sets the public visibility of the post type.
     *
     * @param bool $isPublic Whether the post type should be publicly visible. Default is true.
     * @return static
     */
    final public function public(bool $isPublic = true): static {
        $this->args['public'] = $isPublic;
        return $this;
    }

    /**
     * Sets the private visibility of the post type.
     *
     * @param bool $isPrivate Whether the post type should be private. Default is true.
     * @return static
     */
    final public function private(bool $isPrivate = true): static {
        $this->args['public'] = !$isPrivate;
        return $this;
    }

    /**
     * Sets whether the post type is hierarchical (like pages) or flat (like posts).
     *
     * @param bool $isHierarchical Whether the post type should be hierarchical. Default is true.
     * @return static
     */
    final public function hierarchical(bool $isHierarchical = true): static {
        $this->args['hierarchical'] = $isHierarchical;
        return $this;
    }

    /**
     * Sets whether the post type should be included in search results.
     *
     * @param bool $isSearchable Whether the post type should be searchable. Default is true.
     * @return static
     */
    final public function searchable(bool $isSearchable = true): static {
        $this->args['exclude_from_search'] = !$isSearchable;
        return $this;
    }

    /**
     * Sets whether the post type should be publicly queryable.
     *
     * @param bool $isQueryable Whether the post type should be publicly queryable. Default is true.
     * @return static
     */
    final public function queryable(bool $isQueryable = true): static {
        $this->args['publicly_queryable'] = $isQueryable;
        return $this;
    }

    /**
     * Sets whether the post type should be shown in the admin UI.
     *
     * @param bool $showUi Whether the post type should be shown in the admin UI. Default is true.
     * @return static
     */
    final public function showUi(bool $showUi = true): static {
        $this->args['show_ui'] = $showUi;
        return $this;
    }

    /**
     * Sets whether the post type should be shown in the admin menu.
     *
     * @param bool|string $showInMenu Whether to show the post type, or the slug of its parent menu. Default is true.
     * @return static
     */
    final public function showInMenu(bool|string $showInMenu = true): static {
        $this->args['show_in_menu'] = $showInMenu;
        return $this;
    }

    /**
     * Sets whether the post type should be shown in navigation menus.
     *
     * @param bool $showInNavMenus Whether the post type should be shown in navigation menus. Default is true.
     * @return static
     */
    final public function showInNavMenus(bool $showInNavMenus = true): static {
        $this->args['show_in_nav_menus'] = $showInNavMenus;
        return $this;
    }

    /**
     * Sets the position of the post type in the admin menu.
     *
     * @param int $position The position in the menu order. Default is 5.
     * @return static
     */
    final public function menuPosition(int $position): static {
        $this->args['menu_position'] = $position;
        return $this;
    }

    /**
     * Sets the icon for the post type in the admin menu.
     *
     * @param string $icon The URL or dashicon class for the menu icon.
     * @return static
     */
    final public function menuIcon(string $icon): static {
        $this->args['menu_icon'] = $icon;
        return $this;
    }

    /**
     * Sets whether the post type should be shown in the admin bar.
     *
     * @param bool $showInAdminBar Whether the post type should be shown in the admin bar. Default is true.
     * @return static
     */
    final public function showInAdminBar(bool $showInAdminBar = true): static {
        $this->args['show_in_admin_bar'] = $showInAdminBar;
        return $this;
    }

    /**
     * Sets whether the post type should be included in the REST API.
     *
     * @param bool|array $showInRest Whether the post type should be included in the REST API. Default is true.
     *                               If an array is provided, it can contain 'rest_base' and 'rest_controller_class' keys.
     * @return static
     */
    final public function showInRest(bool|array $showInRest = true): static {
        if (is_array($showInRest)) {
            $this->args['show_in_rest'] = true;
            $this->args['rest_base'] = $showInRest['rest_base'] ?? $this->handle;
            $this->args['rest_controller_class'] = $showInRest['rest_controller_class'] ?? 'WP_REST_Posts_Controller';
        } else {
            $this->args['show_in_rest'] = $showInRest;
        }

        return $this;
    }

    /**
     * Sets whether the post type should use the block editor (Gutenberg).
     *
     * @param bool $useBlocks Whether to use the block editor. Default is true.
     *
     * @return static
     */
    final public function useBlocks(bool $useBlocks = true): static {
        $this->args['show_in_rest'] = $useBlocks;
        $this->args['supports']     = $useBlocks 
            ? array_merge($this->args['supports'] ?? [], ['editor']) 
            : ($this->args['supports'] ?? []);

        return $this;
    }

    /**
     * Disables the block editor for specific posts of this type, but maintains the ability to create a block template
     * for the CPT in the site editor.
     *
     * @return static
     */
    final public function useBlockTemplate(): static {
        $this->useBlocks();

        add_filter('use_block_editor_for_post', function (bool $useBlockEditor, \WP_Post $post){
            if ($post->post_type === $this->handle) {
                return false;
            }

            return $useBlockEditor;
        }, 10, 2);

        return $this;
    }

    /**
     * Sets an array of allowed blocks for the post type when using the block editor.
     *
     * @param array $blocks
     *
     * @return static
     */
    final public function allowedBlocks(array $blocks): static {
        add_filter('allowed_block_types_all', function ($allowedBlocks, $editorContext) use ($blocks) {
            if ($editorContext->post !== null && $editorContext->post->post_type === $this->handle) {
                return $blocks;
            }

            return $allowedBlocks;
        }, 10, 2);

        return $this;
    }

    /**
     * Creates a dynamic block type using the value of meta associated with this post type.
     *
     * @param string       $metaKey
     * @param Closure|null $callback
     *
     * @return static
     */
    final public function metaBlock(string $metaKey, ?Closure $callback = null): static {
        $containers = $this->metaContainers;
        $selectedContainer = null;
        $item = null;

        foreach ($containers as $container) {
            if (!($container instanceof PostMetaContainer)) {
                continue;
            }

            $item = $container->getItems(true)->firstWhere(function ($item) use ($metaKey) {
                return $item->getName() === $metaKey;
            });

            if ($item instanceof PostMeta) {
                $selectedContainer = $container;
                break;
            }
        }

        if ($item === null || $selectedContainer === null) {
            return $this;
        }

        $label = $item->getLabel();
        $block = $this->makeItem(DynamicBlock::class, $callback ?? [], [
            'name'  => $this->handle . '-' . Str::replace('_', '-', $metaKey),
            'title' => $label !== '' ? Str::title($this->handle) . ' ' . $label : Str::title($this->handle) . ' ' . Str::title($metaKey)
        ]);

        if (!($block instanceof DynamicBlock)) {
            return $this;
        }

        add_filter("meros_render_block_args_{$block->getName()}", function (array $args) use ($selectedContainer, $metaKey) {
            if (!isset($args['post_id']) || !is_int($args['post_id'])) {
                return $args;
            }

            $postID = $args['post_id'];

            if ($postID === 0) {
                return $args;
            }

            $containerValue = array_merge(
                $selectedContainer->getDefault(),
                $selectedContainer->value($postID, true)
            );

            $value = $containerValue[$metaKey] ?? null;

            return array_merge($args, [
                'meta_value' => $value
            ]);
        });

        if ($block->hasRenderCallback() === false) {
            $block->renderCallback(function (array $args) {
                $value = '';

                if (isset($args['meta_value'])) {
                    $value = $args['meta_value'];
                }

                return '<p>' . esc_attr($value) . '</p>';
            });
        }

        $this->metaBlocks[] = $block;

        return $this;
    }

    /**
     * Sets the REST API base route for the post type.
     *
     * @param string $restBase
     *
     * @return static
     */
    final public function restBase(string $restBase): static {
        $this->args['rest_base'] = $restBase;
        return $this;
    }

    /**
     * Sets the REST API namespace for the post type.
     *
     * @param string $restNamespace
     *
     * @return static
     */
    final public function restNamespace(string $restNamespace): static {
        $this->args['rest_namespace'] = $restNamespace;
        return $this;
    }

    /**
     * Sets the capability type for the post type, which determines the base capabilities used for permission checks.
     *
     * @param string|array $capabilityType A string or an array of strings representing the capability type(s) for the post type. 
     *                                     If a string is provided, it will be used for both singular and plural capability types. 
     *                                     If an array is provided, it should have 'singular' and 'plural' keys for respective capability types.
     *
     * @return static
     */
    final public function capabilityType(string|array $capabilityType): static {
        $this->args['capability_type'] = $capabilityType;
        return $this;
    }

    /**
     * Sets custom capabilities for the post type, allowing for fine-grained control over permissions.
     *
     * @param array $capabilities An associative array of capability keys and their corresponding values. 
     *                            This allows you to define custom capabilities for actions like editing, deleting, and publishing posts of this type.
     *
     * @return static
     */
    final public function capabilities(array $capabilities): static {
        $this->args['capabilities'] = $capabilities;
        return $this;
    }

    /**
     * Sets whether the post type should map meta capabilities to primitive capabilities.
     *
     * @param bool $mapMetaCaps Whether to map meta capabilities. Default is true.
     *
     * @return static
     */
    final public function mapMetaCapabilities(bool $mapMetaCaps = true): static {
        $this->args['map_meta_cap'] = $mapMetaCaps;
        return $this;
    }

    /**
     * Sets the features that the post type supports, such as title, editor, thumbnail, etc.
     *
     * @param array $supports An array of features that the post type should support. 
     *                        This can include 'title', 'editor', 'thumbnail', 'excerpt', 'comments', and more.
     * 
     * @param bool $merge     Whether to merge the given supports with existing ones/the defaults. Defaults to true.
     *
     * @return static
     */
    final public function supports(array $supports, bool $merge = true): static {
        if ($merge) {
            $this->args['supports'] = array_merge($this->args['supports'], $supports);
        } else {
            $this->args['supports'] = $supports;
        }
        return $this;
    }

    /**
     * Adds a single support to the post type.
     *
     * @param string $support
     *
     * @return static
     */
    final public function support(string $support): static {
        $this->args['supports'][] = $support;
        return $this;
    }

    /**
     * Removes a support from the post type.
     *
     * @param string $support
     *
     * @return static
     */
    final public function removeSupport(string $support): static {
        if (array_key_exists($support, $this->args['supports'])) {
            unset($this->args['supports'][$support]);
        }

        return $this;
    }

    /**
     * Sets the taxonomies associated with the post type, allowing for categorization and tagging.
     *
     * @param array $taxonomies
     *
     * @return static
     */
    final public function taxonomies(array $taxonomies): static {
        $this->args['taxonomies'] = $taxonomies;
        return $this;
    }

    /**
     * Associates a taxonomy feature class/alias or makes one using a callback.
     *
     * @param string|Closure $taxonomyOrClosure
     * @return Taxonomy The associated taxonomy feature.
     * @throws \InvalidArgumentException If the taxonomy cannot be resolved.
     */
    final public function taxonomy(string|Closure $taxonomyOrClosure): Taxonomy {
        $taxonomy = is_string($taxonomyOrClosure)
            ? $this->makeItemFrom($taxonomyOrClosure, Taxonomy::class)
            : $this->makeItem(Taxonomy::class, $taxonomyOrClosure);

        if (!($taxonomy instanceof Taxonomy)) {
            throw new \InvalidArgumentException('The provided taxonomy could not be resolved to a Taxonomy feature.');
        }

        if (!in_array($taxonomy, $this->taxonomyFeatures, true)) {
            $this->taxonomyFeatures[] = $taxonomy;
        }

        $this->associateTaxonomies();
        return $taxonomy;
    }

    /**
     * Associates taxonomy features once the post type's handle has been configured.
     *
     * @return void
     */
    private function associateTaxonomies(): void {
        if ($this->handle === '') {
            return;
        }

        foreach ($this->taxonomyFeatures as $taxonomy) {
            $taxonomy->postType($this->handle);
        }
    }

    /**
     * Sets the rewrite rules for the post type, allowing for custom URL structures.
     *
     * @param array|boolean $rewrite
     *
     * @return static
     */
    final public function rewrite(array|bool $rewrite): static {
        $this->args['rewrite'] = $rewrite;
        return $this;
    }

    /**
     * Sets whether the post type should have an archive page, and optionally specifies the archive slug.
     *
     * @param boolean $hasArchive
     *
     * @return static
     */
    final public function hasArchive(bool|string $hasArchive = true): static {
        $this->args['has_archive'] = $hasArchive;
        return $this;
    }

    /**
     * Sets whether the post type should be available for export in the WordPress export tool.
     *
     * @param bool $exportable
     *
     * @return static
     */
    final public function exportable(bool $exportable = true): static {
        $this->args['can_export'] = $exportable;
        return $this;
    }

    /**
     * Sets whether the post type should be deleted when its associated user is deleted.
     *
     * @param bool $deleteWithUser
     *
     * @return static
     */
    final public function deleteWithUser(bool $deleteWithUser = true): static {
        $this->args['delete_with_user'] = $deleteWithUser;
        return $this;
    }

    /**
     * Sets a custom template for the post type, which can be used to define a default block structure when creating new posts of this type.
     *
     * @param array $template An array of block definitions that represent the default content structure for new posts of this type. 
     *                        Each block definition should include a 'blockName' key for the block type and an optional 'attrs' key for block attributes.
     *
     * @return static
     */
    final public function template(array $template): static {
        $this->args['template'] = $template;
        return $this;
    }

    /**
     * Sets the template lock mode for the post type, which controls how the block template can be modified by users.
     *
     * @param string|bool $templateLock A string indicating the template lock mode ('all', 'insert', 'remove') or a boolean (true for 'all', false for no lock).
     *
     * @return static
     */
    final public function templateLock(string|bool $templateLock): static {
        $this->args['template_lock'] = $templateLock;
        return $this;
    }

    // =========================================================================
    // Getters
    // =========================================================================

    /**
     * Retrieves the post type's handle.
     * 
     * @param string $format The format in which to retrieve the handle. Default is 'default'.
     *
     * @return string
     */
    final public function getHandle(string $format = 'default'): string {
        return $this->getIdentifier($format);
    }

    /**
     * Returnst he post type's singular label.
     *
     * @return string
     */
    final public function getSingularLabel(): string {
        return $this->singularLabel;
    }

    /**
     * Retrieves the post type's arguments array.
     *
     * @return array
     */
    final public function getArgs(): array {
        return $this->args;
    }

    /**
     * Retrieves a specific argument value from the post type's arguments array.
     *
     * @param string $key The key of the argument to retrieve.
     * @param mixed  $default The default value to return if the key does not exist.
     *
     * @return mixed
     */
    final public function getArg(string $key, mixed $default = null): mixed {
        return $this->args[$key] ?? $default;
    }

    /**
     * Checks if the post type is marked as a core post type.
     *
     * @return bool
     */
    final public function isCore(): bool {
        return $this->isCore;
    }
}