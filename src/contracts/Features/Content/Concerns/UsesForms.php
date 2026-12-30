<?php

namespace MM\Meros\Contracts\Features\Content\Concerns;

use Closure;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

use MM\Meros\App\Models\Post;
use MM\Meros\App\Models\FormTemplate;
use MM\Meros\App\Models\FormResponse;

use MM\Meros\App\Content\Form as FormCPT;
use MM\Meros\App\Content\FormTemplate as TemplateCPT;

use MM\Meros\App\Components\Fields\Repeater;

use MM\Meros\Contracts\Features\Data\PostMeta;
use MM\Meros\Contracts\Features\Data\PostMetaContainer;

use MM\Meros\Contracts\Features\Makeable;
use MM\Meros\Contracts\Features\Components\Form as FormComponent;
use MM\Meros\Contracts\Features\Components\Field;
use MM\Meros\Contracts\Features\Components\FieldGroup;
use MM\Meros\Contracts\Features\Content\Interfaces\FormHost;

use MM\Meros\Support\FlowControls;
use MM\Meros\Support\FormActionsRunner;

use MM\Meros\Support\FormBuilder;
use MM\Meros\Support\FormSettingsControls;
use MM\Meros\Support\FormHostSettingsControls;
use MM\Meros\Support\FormTemplateSettingsControls;

use MM\Meros\Facades\Content\PostTypes;
use MM\Meros\Facades\Data\PostMetaDefinitions;
use MM\Meros\Facades\Support\Context;
use MM\Meros\Facades\Support\FormDynamicValues;

trait UsesForms {
    /**
     * The post meta key under which a form's structure is stored.
     */
    public const FORM_STRUCTURE_META_KEY = '_meros_form_structure';

    /**
     * The post meta key under which a form's actions are stored.
     */
    public const FORM_ACTIONS_META_KEY = 'form_actions';

    /**
     * The post meta key under which a form's selected template key is stored.
     */
    public const FORM_TEMPLATE_META_KEY = '_meros_form_template';

    /**
     * The post meta key under which a stored form template records the post type that declared it.
     */
    public const FORM_TEMPLATE_OWNER_META_KEY = '_meros_form_template_owner';

    /**
     * The post meta key under which a stored form template records the name it was declared with.
     */
    public const FORM_TEMPLATE_NAME_META_KEY = '_meros_form_template_name';

    /**
     * Indicates whether the post type has a form type associated with it.
     *
     * @var boolean
     */
    private bool $hasForm = false;

    /**
     * Indicates whether the post type should use a FormBuilder instance for each post.
     *
     * @var boolean
     */
    private bool $usesFormBuilder = false;

    /**
     * The names of all form templates declared by the post type, in declaration order.
     *
     * @var array<int, string>
     */
    private array $formTemplateNames = [];

    /**
     * The configurable form templates declared by the post type, keyed by template name.
     * Values are null until the stored template has been resolved.
     *
     * @var array<string, FormTemplate|null>
     */
    private array $configurableFormTemplates = [];

    /**
     * The template names whose stored FormTemplate has already been looked up.
     *
     * @var array<string, bool>
     */
    private array $storedFormTemplateLookups = [];

    /**
     * Cached lookups of templates created in WP Admin, keyed by template post ID.
     *
     * @var array<int, FormTemplate|null>
     */
    private array $genericFormTemplateLookups = [];

    /**
     * The form component templates declared by the post type, keyed by template name.
     *
     * @var array<string, FormComponent>
     */
    private array $componentFormTemplates = [];

    /**
     * The actions provided alongside each FormComponent template, keyed by template name.
     *
     * @var array<string, array>
     */
    private array $formComponentActions = [];

    /**
     * The settings provided alongside each FormComponent template, keyed by template name.
     *
     * @var array<string, array>
     */
    private array $formComponentSettings = [];

    /**
     * The FormBuilder instance associated with the post type.
     * This is used for managing/editing per-post forms.
     *
     * @var FormBuilder|null
     */
    private ?FormBuilder $formBuilder = null;

    // =========================================================================
    // Abstract Methods
    // =========================================================================

    abstract public function getHandle(string $format = 'default'): string;
    abstract public function getSingularLabel(): string;
    abstract public function fields(FieldGroup|Closure|string $fieldGroupOrClosure, Closure|array $callbackOrProps = []): PostMetaContainer;
    abstract public function capabilities(array $capabilities): static;
    abstract public function getArg(string $key, mixed $default = null): mixed;

    abstract protected function makeItem(string $class, array|Closure $callback = [], array $props = []): Makeable;
    abstract protected function getContainer(string $name, bool $withPrefix = false): ?PostMetaContainer;

    // =========================================================================
    // Form Handling
    // =========================================================================

    /**
     * Applies read-only list access and explicit editing permissions to a form post type.
     *
     * @param bool $allowCreationAndDeletion Whether managers may create and delete posts of this type.
     * @return void
     */
    private function configureFormCapabilities(bool $allowCreationAndDeletion = true): void {
        $mutationCapability = $allowCreationAndDeletion ? 'edit_forms' : 'do_not_allow';
        $this->capabilities(array_merge($this->getArg('capabilities', []), [
            'read' => 'read_forms',
            'read_post' => 'read_forms',
            'read_private_posts' => 'read_forms',
            'edit_posts' => 'read_forms',
            'edit_post' => 'edit_forms',
            'edit_others_posts' => 'edit_forms',
            'edit_private_posts' => 'edit_forms',
            'edit_published_posts' => 'edit_forms',
            'publish_posts' => 'edit_forms',
            'create_posts' => $mutationCapability,
            'delete_post' => $mutationCapability,
            'delete_posts' => $mutationCapability,
            'delete_others_posts' => $mutationCapability,
            'delete_private_posts' => $mutationCapability,
            'delete_published_posts' => $mutationCapability,
        ]));

        // Native lists require edit_posts; explicit meta capabilities keep list readers from editing.
        $this->mapMetaCapabilities(false);

        add_action('current_screen', function ($screen) {
            if ($screen->base !== 'edit' || $screen->post_type !== $this->getHandle()) {
                return;
            }

            add_filter('bulk_actions-' . $screen->id, function (array $actions): array {
                if (!current_user_can('edit_forms')) {
                    unset($actions['edit'], $actions['trash'], $actions['delete']);
                }

                return $actions;
            });
        });
    }

    /**
     * Marks the post type as having an associated form.
     *
     * @return static
     */
    private function hasForm(): static {
        if ($this->hasForm === true) {
            throw new \LogicException('Form has already been associated with this post type.');
        }

        $this->hasForm = true;

        // Remove form capability if no template is associated with the post type.
        add_action("meros_after_post_type_configured_{$this->getHandle()}", function () {
            if ($this->hasForm && $this->formTemplateNames === []) {
                $this->hasForm = false;
            }
        });

        return $this;
    }

    /**
     * Marks the post type as using an editable per-post form.
     *
     * @return static
     */
    private function hasEditableForm(): static {
        if ($this->usesFormBuilder === true) {
            throw new \LogicException('Per-post forms have already been associated with this post type.');
        }

        $this->hasForm         = true;
        $this->usesFormBuilder = true;
        $this->formBuilder     = new FormBuilder($this);

        // Register the form builder once the framework is booted.
        add_action('meros_framework_booted', function() {
            if ($this->hasForm && $this->usesFormBuilder) {
                $this->formBuilder()->register();
            }
        });
        return $this;
    }

    /**
     * Checks whether the post type has a configured form of any kind.
     *
     * @return boolean
     */
    public function hasConfiguredForm(): bool {
        return $this->hasForm === true;
    }

    /**
     * Returns whether the template used by the given post is a stored, configurable template.
     *
     * @param integer|null $postId The post whose template should be checked, or null for the post type's default template.
     *
     * @return boolean
     */
    public function hasConfigurableFormTemplate(?int $postId = null): bool {
        return $this->getConfigurableFormTemplate($postId) instanceof FormTemplate;
    }

    /**
     * Returns whether the template used by the given post provides a component form template.
     *
     * @param integer|null $postId The post whose template should be checked, or null for the post type's default template.
     *
     * @return boolean
     */
    public function hasComponentFormTemplate(?int $postId = null): bool {
        return $this->getComponentFormTemplate($postId) instanceof FormComponent;
    }

    /**
     * Returns whether the given post uses a form template.
     *
     * @param integer|null $postId The post whose template should be checked, or null for the post type's default template.
     *
     * @return boolean
     */
    public function hasFormTemplate(?int $postId = null): bool {
        return $this->__resolvePostFormTemplate($postId) !== null;
    }

    /**
     * Returns the form template used by the given post, if any.
     *
     * @param string       $type   The type of form template to retrieve ('default', 'configurable', 'component').
     * @param integer|null $postId The post whose template should be returned, or null for the post type's default template.
     *
     * @return FormTemplate|FormComponent|null
     */
    public function getFormTemplate(string $type = 'default', ?int $postId = null): FormTemplate|FormComponent|null {
        return match ($type) {
            'default'      => $this->getConfigurableFormTemplate($postId) ?? $this->getComponentFormTemplate($postId),
            'configurable' => $this->getConfigurableFormTemplate($postId),
            'component'    => $this->getComponentFormTemplate($postId),
            default        => null,
        };
    }

    /**
     * Returns the stored, configurable form template used by the given post, if any.
     *
     * @param integer|null $postId The post whose template should be returned, or null for the post type's default template.
     *
     * @return FormTemplate|null
     */
    public function getConfigurableFormTemplate(?int $postId = null): ?FormTemplate {
        return $this->__resolvePostFormTemplate($postId)['post'] ?? null;
    }

    /**
     * Returns the component form template used by the given post, if any.
     *
     * @param integer|null $postId The post whose template should be returned, or null for the post type's default template.
     *
     * @return FormComponent|null
     */
    public function getComponentFormTemplate(?int $postId = null): ?FormComponent {
        return $this->__resolvePostFormTemplate($postId)['component'] ?? null;
    }

    /**
     * Returns the names of the form templates declared by the post type, in declaration order.
     *
     * @return array<int, string>
     */
    public function getDeclaredFormTemplateNames(): array {
        return $this->formTemplateNames;
    }

    /**
     * Returns the form templates that a post of this type may start from.
     *
     * Post types that declare templates may only use their declared templates. The generic form
     * post type may otherwise use any published template that does not belong to another post type.
     *
     * @return array<string, string> Template titles keyed by template key.
     */
    public function getAvailableFormTemplates(): array {
        if ($this instanceof TemplateCPT) {
            return [];
        }

        $templates = [];
        foreach ($this->formTemplateNames as $name) {
            $template = $this->__resolveFormTemplate($name);
            if ($template !== null) {
                $templates[$name] = $template['title'];
            }
        }

        if ($this->formTemplateNames !== [] || !($this instanceof FormCPT)) {
            return $templates;
        }

        foreach ($this->__getGenericStoredFormTemplates() as $template) {
            $templates[(string) $template->ID] = $template->post_title !== ''
                ? $template->post_title
                : "Template #{$template->ID}";
        }

        return $templates;
    }

    /**
     * Returns the key of the form template used by the given post.
     *
     * Falls back to the post type's only declared template when the post has no valid selection.
     *
     * @param integer|null $postId The post whose template key should be returned, or null for the post type's default template.
     *
     * @return string|null
     */
    public function getSelectedFormTemplateKey(?int $postId = null): ?string {
        if ($this instanceof TemplateCPT) {
            return null;
        }

        if ($postId !== null && $postId > 0) {
            $key = get_post_meta($postId, self::FORM_TEMPLATE_META_KEY, true);
            if (!is_scalar($key) || (string) $key === '') {
                $key = $this->__getLegacyFormTemplateKey($postId);
            }

            if (is_scalar($key) && (string) $key !== '' && $this->__resolveFormTemplate((string) $key) !== null) {
                return (string) $key;
            }
        }

        return count($this->formTemplateNames) === 1 ? $this->formTemplateNames[0] : null;
    }

    /**
     * Associates the given post with one of the post type's available form templates.
     *
     * The template's actions are copied to the post unless the post already has stored actions.
     *
     * @param integer $postId The post to associate with the template.
     * @param string  $key    The key of the template, as returned by getAvailableFormTemplates().
     *
     * @return boolean Whether the template was associated with the post.
     */
    public function selectFormTemplate(int $postId, string $key): bool {
        if (!array_key_exists($key, $this->getAvailableFormTemplates())) {
            return false;
        }

        update_post_meta($postId, self::FORM_TEMPLATE_META_KEY, $key);
        $this->__copyFormTemplateActions($postId);

        return true;
    }

    /**
     * For internal use only.
     *
     * Retrieves the template key recorded in the host settings of posts saved before
     * template selections were stored separately.
     *
     * @param integer $postId
     *
     * @return string|null
     */
    private function __getLegacyFormTemplateKey(int $postId): ?string {
        if ($this instanceof FormCPT || !($this instanceof FormHost)) {
            return null;
        }

        $settings = get_post_meta($postId, $this->__getFormSettingsMetaKey('host', true), true);
        $key = is_array($settings) ? ($settings['form_template'] ?? null) : null;

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * For internal use only.
     *
     * Resolves the template used by the given post.
     *
     * @param integer|null $postId The post whose template should be resolved, or null for the post type's default template.
     *
     * @return array{key: string, post: FormTemplate|null, component: FormComponent|null, name: string, title: string, description: string, actions: array, settings: array}|null
     */
    private function __resolvePostFormTemplate(?int $postId): ?array {
        $key = $this->getSelectedFormTemplateKey($postId);
        return $key === null ? null : $this->__resolveFormTemplate($key);
    }

    /**
     * For internal use only.
     *
     * Resolves a template key into a description of the template. Declared template names resolve to
     * their stored and/or component templates; for the generic form post type, numeric keys resolve
     * to published templates created in WP Admin.
     *
     * @param string $key
     *
     * @return array{key: string, post: FormTemplate|null, component: FormComponent|null, name: string, title: string, description: string, actions: array, settings: array}|null
     */
    private function __resolveFormTemplate(string $key): ?array {
        if (in_array($key, $this->formTemplateNames, true)) {
            $post = array_key_exists($key, $this->configurableFormTemplates)
                ? $this->__resolveStoredFormTemplate($key)
                : null;
            $component = $this->componentFormTemplates[$key] ?? null;

            if ($post === null && $component === null) {
                return null;
            }

            return [
                'key'         => $key,
                'post'        => $post,
                'component'   => $component,
                'name'        => $post?->post_name ?? $component->getName(),
                'title'       => $post?->post_title ?? ($component->getTitle() ?: Str::title(Str::replace('-', ' ', $key))),
                'description' => $post?->post_content ?? $component->getDescription(),
                'actions'     => $this->formComponentActions[$key] ?? [],
                'settings'    => $this->formComponentSettings[$key] ?? [],
            ];
        }

        if (!($this instanceof FormCPT) || $this->formTemplateNames !== [] || !ctype_digit($key)) {
            return null;
        }

        $post = $this->__findGenericStoredFormTemplate((int) $key);
        if ($post === null) {
            return null;
        }

        return [
            'key'         => $key,
            'post'        => $post,
            'component'   => null,
            'name'        => $post->post_name,
            'title'       => $post->post_title,
            'description' => $post->post_content,
            'actions'     => [],
            'settings'    => [],
        ];
    }

    /**
     * For internal use only.
     *
     * Retrieves the published templates that are not owned by a post type other than this one.
     *
     * @return array<int, FormTemplate>
     */
    private function __getGenericStoredFormTemplates(): array {
        return FormTemplate::where('post_status', 'publish')
            ->whereDoesntHave('meta', function ($query) {
                $query->where('meta_key', self::FORM_TEMPLATE_OWNER_META_KEY)
                    ->whereNotIn('meta_value', ['', $this->getHandle()]);
            })
            ->orderBy('post_title')
            ->get()
            ->all();
    }

    /**
     * For internal use only.
     *
     * Retrieves a published template that is not owned by a post type other than this one.
     *
     * @param integer $templateId
     *
     * @return FormTemplate|null
     */
    private function __findGenericStoredFormTemplate(int $templateId): ?FormTemplate {
        if (!array_key_exists($templateId, $this->genericFormTemplateLookups)) {
            $template = FormTemplate::where('ID', $templateId)
                ->where('post_status', 'publish')
                ->first();
            $owner = $template instanceof FormTemplate
                ? (string) get_post_meta($template->ID, self::FORM_TEMPLATE_OWNER_META_KEY, true)
                : '';

            $this->genericFormTemplateLookups[$templateId] = $template instanceof FormTemplate && in_array($owner, ['', $this->getHandle()], true)
                ? $template
                : null;
        }

        return $this->genericFormTemplateLookups[$templateId];
    }

    // =========================================================================
    // Template Handling
    // =========================================================================

    /**
     * Associates a configurable form template with the post type.
     *
     * A configurable template is stored as a FormTemplate post which can be edited in WP Admin.
     * Post types may declare multiple templates; each must have a unique name.
     *
     * @param string                     $templateName
     * @param FormComponent|Closure|null $componentTemplate
     * @param array                      $actions
     * @param array                      $settings
     *
     * @return static
     */
    private function withConfigurableTemplate(
        string $templateName, 
        FormComponent|Closure|null $componentTemplate = null,
        array $actions = [],
        array $settings = [],
    ): static {
        return $this->__withTemplate($templateName, $componentTemplate, true, $actions, $settings);
    }

    /**
     * Associates a standard FormComponent template with the post type.
     *
     * Post types may declare multiple templates; each must have a unique name.
     *
     * @param string                     $templateName
     * @param FormComponent|Closure|null $componentTemplate
     * @param array                      $actions
     * @param array                      $settings
     *
     * @return static
     */
    private function withTemplate(
        string $templateName, 
        FormComponent|Closure|null $componentTemplate,
        array $actions = [],
        array $settings = [],
    ): static {
        return $this->__withTemplate($templateName, $componentTemplate, false, $actions, $settings);
    }

    /**
     * Internal helper for associating a form template with the post type.
     *
     * @param string                     $templateName
     * @param FormComponent|Closure|null $componentTemplate
     * @param bool                       $isConfigurable
     * @param array                      $actions
     * @param array                      $settings
     *
     * @return static
     */
    private function __withTemplate(
        string $templateName, 
        FormComponent|Closure|null $componentTemplate = null, 
        bool $isConfigurable = false,
        array $actions = [],
        array $settings = [],
    ): static {
        if ($this instanceof TemplateCPT) {
            throw new \LogicException('Cannot associate a form template with a FormTemplate instance.');
        }

        $name = Str::slug($templateName);
        if ($name === '') {
            throw new \InvalidArgumentException('Form template names must contain at least one alphanumeric character.');
        }

        if (in_array($name, $this->formTemplateNames, true)) {
            throw new \LogicException("Form template '{$name}' has already been associated with this post type.");
        }

        if ($componentTemplate instanceof Closure) {
            $componentTemplate = $this->makeItem(FormComponent::class, $componentTemplate);
        }

        $this->formTemplateNames[] = $name;

        if ($componentTemplate instanceof FormComponent) {
            $this->componentFormTemplates[$name] = $componentTemplate;
            $this->formComponentActions[$name]   = $actions;
            $this->formComponentSettings[$name]  = $settings;
        }

        if ($isConfigurable) {
            $this->configurableFormTemplates[$name] = null;

            // Create missing configurable templates only when editing in wp admin.
            if (Context::isEditingPostType($this->getHandle()) || Context::isEditingPostType('form-template')) {
                $this->configurableFormTemplates[$name] = $this->__getStoredFormTemplate(
                    $name,
                    $componentTemplate,
                    $actions,
                    $settings
                );
                $this->storedFormTemplateLookups[$name] = true;
            }
        }

        return $this;
    }

    /**
     * For internal use only.
     * 
     * Retrieves the stored form template declared with the given name.
     * If no stored template exists, it will create one.
     *
     * @param string             $name              The formatted (slug) name of the form template.
     * @param FormComponent|null $componentTemplate The form component template, if any.
     * @param array              $actions           The actions to be associated with the form template.
     * @param array              $settings          The settings to be associated with the form template.
     *
     * @return FormTemplate
     */
    private function __getStoredFormTemplate(
        string $name, 
        ?FormComponent $componentTemplate = null,
        array $actions = [],
        array $settings = []
    ): FormTemplate {
        return $this->__findStoredFormTemplate($name) ?? $this->__makeStoredFormTemplate(
            $name, 
            $componentTemplate, 
            $actions, 
            $settings
        );
    }

    /**
     * For internal use only.
     *
     * Resolves and caches the stored form template declared with the given name.
     *
     * @param string $name The formatted (slug) name of the form template.
     *
     * @return FormTemplate|null
     */
    private function __resolveStoredFormTemplate(string $name): ?FormTemplate {
        if (!($this->storedFormTemplateLookups[$name] ?? false)) {
            $this->configurableFormTemplates[$name] = $this->__findStoredFormTemplate($name);
            $this->storedFormTemplateLookups[$name] = true;
        }

        return $this->configurableFormTemplates[$name] ?? null;
    }

    /**
     * For internal use only.
     *
     * Finds the published template that this post type declared with the given name.
     *
     * @param string $name The formatted (slug) name of the form template.
     *
     * @return FormTemplate|null
     */
    private function __findStoredFormTemplate(string $name): ?FormTemplate {
        $template = FormTemplate::where('post_status', 'publish')
            ->whereHas('meta', function ($query) {
                $query->where('meta_key', self::FORM_TEMPLATE_OWNER_META_KEY)
                    ->where('meta_value', $this->getHandle());
            })
            ->whereHas('meta', function ($query) use ($name) {
                $query->where('meta_key', self::FORM_TEMPLATE_NAME_META_KEY)
                    ->where('meta_value', $name);
            })
            ->orderBy('ID')
            ->first();

        if ($template instanceof FormTemplate) {
            return $template;
        }

        // Templates provisioned before ownership was recorded are claimed by the declaring post type.
        $template = FormTemplate::where('post_name', $name)
            ->where('post_status', 'publish')
            ->whereDoesntHave('meta', function ($query) {
                $query->where('meta_key', self::FORM_TEMPLATE_OWNER_META_KEY);
            })
            ->orderBy('ID')
            ->first();

        if (!($template instanceof FormTemplate)) {
            return null;
        }

        $this->__claimStoredFormTemplate($template->ID, $name);
        return $template;
    }

    /**
     * For internal use only.
     *
     * Records this post type as the owner of a stored form template.
     *
     * @param integer $templateId The ID of the stored form template.
     * @param string  $name       The formatted (slug) name the template was declared with.
     *
     * @return void
     */
    private function __claimStoredFormTemplate(int $templateId, string $name): void {
        update_post_meta($templateId, self::FORM_TEMPLATE_OWNER_META_KEY, $this->getHandle());
        update_post_meta($templateId, self::FORM_TEMPLATE_NAME_META_KEY, $name);
    }

    /**
     * For internal use only.
     * 
     * Creates and stores a form template as a Post owned by this post type.
     *
     * @param string             $formattedName     The formatted (slug) name of the form template.
     * @param FormComponent|null $componentTemplate The form component template to use for creating the form template.
     * @param array              $actions           The actions to be associated with the form template.
     * @param array              $settings          The settings to be associated with the form template.
     *
     * @return FormTemplate
     */
    private function __makeStoredFormTemplate(
        string $formattedName, 
        ?FormComponent $componentTemplate = null,
        array $actions = [],
        array $settings = []
    ): FormTemplate {
        if (!($componentTemplate instanceof FormComponent)) {
            $templateTitle = Str::title(Str::replace('-', ' ', $formattedName));
            $templateDescription = '';
        } else {
            $templateTitle  = $componentTemplate->getTitle() ?: Str::title(Str::replace('-', ' ', $formattedName));
            $templateDescription = $componentTemplate->getDescription();

            foreach ($componentTemplate->getFields() as $field) {
                $field->templateField();
            }
        }

        $time = current_time('mysql');
        $gmtTime = current_time('mysql', 1);

        $storedTemplate = FormTemplate::create([
            'post_name'         => wp_unique_post_slug($formattedName, 0, 'publish', 'form-template', 0),
            'post_title'        => $templateTitle,
            'post_content'      => $templateDescription,
            'post_status'       => 'publish',
            'post_date'         => $time,
            'post_date_gmt'     => $gmtTime,
            'post_modified'     => $time,
            'post_modified_gmt' => $gmtTime
        ]);

        $this->__claimStoredFormTemplate($storedTemplate->ID, $formattedName);

        if ($componentTemplate instanceof FormComponent) {
            $structure = $componentTemplate->serialize('storage');
            update_post_meta($storedTemplate->ID, self::FORM_STRUCTURE_META_KEY, $structure);
        }

        if (!empty($actions)) {
            update_post_meta($storedTemplate->ID, self::FORM_ACTIONS_META_KEY, $actions);
        }

        if (!empty($settings)) {
            update_post_meta($storedTemplate->ID, $this->__getFormSettingsMetaKey('template', true), $settings);
        }

        return $storedTemplate;
    }

    // =========================================================================
    // Actions Handling
    // =========================================================================

    /**
     * Initialises the form actions editor.
     * 
     * @param array $privateFlowActions The list of private flow actions to include in the editor.
     *
     * @return static
     */
    private function withActionsEditor(array $privateFlowActions = []): static {
        add_action('meros_framework_booted', function () use ($privateFlowActions) {
            $this->__configureFormActionsControls($privateFlowActions);
        });

        return $this;
    }

    /**
     * For internal use only.
     * Configures the meta box used to create form actions.
     *
     * Uses the host-specific field group ID for registration without changing
     * the existing form actions meta key.
     *
     * @param array $privateFlowActions The list of private flow actions to include in the editor.
     *
     * @return void
     */
    private function __configureFormActionsControls(array $privateFlowActions = []): void {
        $controls = new FlowControls($this, [], $privateFlowActions)->getControls();
        $container = $this->fields($controls, ['registryId' => $controls->getId()]);

        if ($this instanceof TemplateCPT) {
            return;
        }

        add_action('add_meta_boxes_' . $this->getHandle(), function ($post) use ($container) {
            if ($post instanceof \WP_Post) {
                $this->__prepareFormActionsMetaBox($post, $container);
            }
        }, 20);

        // Runs after the actions container has saved its submitted value.
        add_action('save_post_' . $this->getHandle(), function ($postId) use ($container) {
            $this->__saveFormActions((int) $postId, $container);
        }, 20);
    }

    /**
     * For internal use only.
     *
     * Prepares the form actions meta box for the given post. When the post's template locks its
     * actions, the editor is replaced with a read-only list of the template's actions. Otherwise,
     * a post without stored actions starts with a copy of its template's actions.
     *
     * @param \WP_Post          $post      The post being edited.
     * @param PostMetaContainer $container The container used to edit form actions.
     *
     * @return void
     */
    private function __prepareFormActionsMetaBox(\WP_Post $post, PostMetaContainer $container): void {
        if (!$this->hasFormTemplate($post->ID)) {
            return;
        }

        if ($this->areFormActionsLocked($post->ID)) {
            foreach (['normal', 'advanced', 'side'] as $context) {
                remove_meta_box($container->getName(true) . '_meta_box', $this->getHandle(), $context);
            }

            add_meta_box(
                '_meros_form_actions_locked_meta_box',
                'Form Actions',
                function () use ($post) {
                    echo $this->__renderLockedFormActions($post->ID);
                },
                $this->getHandle(),
                'advanced'
            );
            return;
        }

        if ($this->__hasStoredFormActions($post->ID)) {
            return;
        }

        $item = $container->getItems(true)->first(function ($item) {
            return $item instanceof PostMeta && $item->getName() === self::FORM_ACTIONS_META_KEY;
        });

        if ($item instanceof PostMeta) {
            $stored = $this->__toStoredFormActions($this->getFormTemplateActions(false, $post->ID), $post->ID);
            $item->default($stored[self::FORM_ACTIONS_META_KEY]);
        }
    }

    /**
     * For internal use only.
     *
     * Keeps the stored actions of a post consistent with its template after it is saved. Locked
     * actions are replaced with a copy of the template's actions; otherwise an actions editor
     * submitted without rows is stored as an explicit empty list so that it does not fall back
     * to the template's actions.
     *
     * @param integer           $postId    The ID of the saved post.
     * @param PostMetaContainer $container The container used to edit form actions.
     *
     * @return void
     */
    private function __saveFormActions(int $postId, PostMetaContainer $container): void {
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($postId)) {
            return;
        }

        if ($this->areFormActionsLocked($postId)) {
            $this->__copyFormTemplateActions($postId, true);
            return;
        }

        $name = $container->getName(true);
        $nonce = $_POST[$name . '_meta_box_nonce_field'] ?? null;

        if (!is_string($nonce) ||
            !$this->hasFormTemplate($postId) ||
            !wp_verify_nonce($nonce, $name . '_meta_box_nonce') ||
            !current_user_can('edit_post', $postId) ||
            array_key_exists($name, $_POST)
        ) {
            return;
        }

        update_post_meta($postId, $name, [self::FORM_ACTIONS_META_KEY => []]);
        delete_post_meta($postId, self::FORM_ACTIONS_META_KEY);
    }

    /**
     * For internal use only.
     *
     * Renders the read-only list of actions inherited from a template that locks its actions.
     *
     * @param integer $postId The post whose template actions should be listed.
     *
     * @return string
     */
    private function __renderLockedFormActions(int $postId): string {
        $title = $this->getFormTemplateTitle($postId);
        $html = '<div class="meros-meta-box"><p>' . esc_html(sprintf(
            'These actions are managed by the "%s" form template and cannot be changed for this form.',
            $title !== '' ? $title : $this->getFormTemplateName($postId)
        )) . '</p>';

        $actions = $this->getFormTemplateActions(false, $postId);
        if ($actions === []) {
            return $html . '<p><em>' . esc_html('The template does not define any actions.') . '</em></p></div>';
        }

        $html .= '<ol>';
        foreach ($actions as $action) {
            $name = is_array($action) && is_string($action['action'] ?? null) ? $action['action'] : '';
            $label = is_array($action) && is_string($action['action_label'] ?? null) && $action['action_label'] !== ''
                ? $action['action_label']
                : $name;

            $html .= '<li><strong>' . esc_html($label) . '</strong>';
            if ($name !== '' && $name !== $label) {
                $html .= ' <code>' . esc_html($name) . '</code>';
            }
            $html .= '</li>';
        }

        return $html . '</ol></div>';
    }

    /**
     * Returns whether the template used by the given post prevents the post from overriding its actions.
     *
     * Templates lock their actions when their 'allow_actions_overrides' setting is disabled. Posts using
     * such a template always run the template's actions.
     *
     * @param integer|null $postId The post whose template should be checked, or null for the post type's default template.
     *
     * @return boolean
     */
    public function areFormActionsLocked(?int $postId = null): bool {
        if ($this instanceof TemplateCPT || $this->__resolvePostFormTemplate($postId) === null) {
            return false;
        }

        $allowed = $this->getFormTemplateSettings(false, $postId)['allow_actions_overrides'] ?? null;
        if ($allowed === null) {
            return false;
        }

        return filter_var($allowed, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false;
    }

    /**
     * For internal use only.
     *
     * Returns whether the given post has stored form actions, including an explicit empty list.
     *
     * @param integer $postId
     *
     * @return boolean
     */
    private function __hasStoredFormActions(int $postId): bool {
        return metadata_exists('post', $postId, '_meros_' . self::FORM_ACTIONS_META_KEY) ||
            metadata_exists('post', $postId, self::FORM_ACTIONS_META_KEY);
    }

    /**
     * For internal use only.
     *
     * Copies the actions of the template used by the given post into the post's stored actions.
     *
     * @param integer $postId    The post to copy the actions to.
     * @param boolean $overwrite Whether to replace actions already stored on the post.
     *
     * @return boolean Whether the actions were copied.
     */
    private function __copyFormTemplateActions(int $postId, bool $overwrite = false): bool {
        if ($this instanceof TemplateCPT || $this->__resolvePostFormTemplate($postId) === null) {
            return false;
        }

        if (!$overwrite && $this->__hasStoredFormActions($postId)) {
            return false;
        }

        $actions = $this->getFormTemplateActions(true, $postId);
        if ($actions === [] && !$overwrite) {
            return false;
        }

        update_post_meta(
            $postId,
            '_meros_' . self::FORM_ACTIONS_META_KEY,
            wp_slash($this->__toStoredFormActions($actions, $postId))
        );
        delete_post_meta($postId, self::FORM_ACTIONS_META_KEY);

        return true;
    }

    /**
     * For internal use only.
     *
     * Converts parsed form actions into the format stored by the form actions editor, so that
     * copied actions can be edited by the post they are copied to.
     *
     * @param array   $actions The parsed actions, as returned by getFormActions().
     * @param integer $postId  The post the actions will be stored on.
     *
     * @return array{form_actions: array<int, array>}
     */
    private function __toStoredFormActions(array $actions, int $postId): array {
        $rows = [];

        foreach (array_values($actions) as $index => $action) {
            if (!is_array($action) || !is_string($action['action'] ?? null) || $action['action'] === '') {
                continue;
            }

            $uniqueId = $action['action_unique_id'] ?? null;
            $formData = $action;
            unset($formData['action'], $formData['action_unique_id'], $formData['post_id'], $formData['__form_data']);

            $rows[] = [
                'action'           => $action['action'],
                'action_unique_id' => is_string($uniqueId) && $uniqueId !== '' ? $uniqueId : $action['action'] . '_' . $index,
                'post_id'          => (string) $postId,
                '__form_data'      => wp_json_encode($formData),
            ];
        }

        return [self::FORM_ACTIONS_META_KEY => $rows];
    }

    /**
     * Converts normalized API actions into the actions editor's storage format.
     *
     * @param array $actions The normalized action configurations.
     * @param int $postId The owning post ID.
     * @return array
     */
    public function getFormActionsStorageValue(array $actions, int $postId): array {
        return $this->__toStoredFormActions($actions, $postId);
    }

    // =========================================================================
    // Form Settings
    // =========================================================================

    /**
     * Initialises the form settings editor.
     *
     * @return static
     */
    private function withFormSettings(): static {
        add_action('meros_framework_booted', function () {
            $this->__configureFormSettingsControls();
        });

        return $this;
    }

    /**
     * For internal use only.
     * Configures the meta box used to display form settings.
     *
     * @return void
     */
    private function __configureFormSettingsControls(): void {
        if ($this instanceof FormCPT) {
            $controls = new FormSettingsControls()->getControls()->getId();
            $this->fields($controls);
            return;
        }

        if ($this instanceof TemplateCPT) {
            $controls = new FormTemplateSettingsControls()->getControls()->getId();
            $this->fields($controls);
            return;
        }

        $postId = $this->__getContextPostId();
        $templateSettings = $this->hasFormTemplate($postId) ? array_merge($this->getFormTemplateSettings(false, $postId), [
            'template_name' => $this->getFormTemplateName($postId),
            'template_title' => $this->getFormTemplateTitle($postId),
            'template_description' => $this->getFormTemplateDescription($postId)
        ]) : [];

        $controls = new FormHostSettingsControls($templateSettings)->getControls()->getId();
        $this->fields($controls);

        $template = $this->getConfigurableFormTemplate($postId);
        if ($template instanceof FormTemplate) {
            $container = $this->getContainer('form_host_settings');
            if ($container instanceof PostMetaContainer) {
                $formTemplateName = $container->getItems(true)->firstWhere(function (PostMeta $item) {
                    return $item->getName() === 'form_template';
                });

                if ($formTemplateName instanceof PostMeta) {
                    $formTemplateName->default($this->getSelectedFormTemplateKey($postId));
                }

                $formTemplateId = $container->getItems(true)->firstWhere(function (PostMeta $item) {
                    return $item->getName() === 'form_template_id';
                });

                if ($formTemplateId instanceof PostMeta) {
                    $formTemplateId->default($template->ID);
                }
            }
        }
            
    }

    /**
     * For internal use only.
     *
     * Returns the ID of the post of this type being edited or saved in WP Admin, if any.
     * Used to resolve the per-post template when configuring settings controls at boot.
     *
     * @return integer|null
     */
    private function __getContextPostId(): ?int {
        $postId = filter_var(Context::params()['post'] ?? $_POST['post_ID'] ?? null, FILTER_VALIDATE_INT);

        return is_int($postId) && $postId > 0 && get_post_type($postId) === $this->getHandle()
            ? $postId
            : null;
    }

    // =========================================================================
    // Form Data
    // =========================================================================

    /**
     * Includes form metadata under normalized keys, honoring API visibility.
     *
     * @param integer|null $postId
     * @param boolean      $refresh
     * @param boolean      $excludeSensitive Exclude metadata hidden from the Meros API.
     *
     * @return array
     */
    public function inspect(?int $postId = null, bool $refresh = false, bool $excludeSensitive = false): array {
        $data = parent::inspect($postId, $refresh, $excludeSensitive);

        $settingsName = $this->__getFormSettingsMetaKey();
        foreach (['form_structure', 'form_actions', 'form_settings'] as $name) {
            $containerName = $name === 'form_settings' ? $settingsName : $name;
            $keys = array_values(array_unique([
                '_meros_' . $containerName,
                '__meros_' . $containerName,
                '_meros_' . $name,
                '__meros_' . $name,
                $containerName,
                $name,
            ]));
            $value = $this->__inspectFormMeta($containerName, $keys, $data, $postId, $refresh, $excludeSensitive);
            foreach ($keys as $key) {
                unset($data[$key]);
            }
            if ($value !== null) {
                $data[$name] = $name === 'form_actions' ? $this->__parseFormActions($value) : $value;
            }
        }

        return $data;
    }

    /**
     * Reads known form metadata, including storage aliases outside meta containers.
     *
     * @param string $containerName The associated container name.
     * @param array<string> $keys Storage aliases in precedence order.
     * @param array $data Previously inspected post data.
     * @param int|null $postId The post ID, or null for defaults.
     * @param bool $refresh Whether to refresh cached container values.
     * @param bool $excludeSensitive Whether to filter declared sensitive fields.
     * @return array|null
     */
    private function __inspectFormMeta(string $containerName, array $keys, array $data, ?int $postId, bool $refresh, bool $excludeSensitive): ?array {
        $container = $this->getContainer($containerName);
        $value = null;
        foreach ($keys as $key) {
            if ($postId !== null && metadata_exists('post', $postId, $key)) {
                $value = get_post_meta($postId, $key, true);
                break;
            }
            if (array_key_exists($key, $data)) {
                $value = $data[$key];
                break;
            }
        }
        if ($value === null && $container instanceof PostMetaContainer) {
            $value = $postId === null ? $container->getDefault() : $container->value($postId, $refresh);
        }
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $value = unserialize($value, ['allowed_classes' => false]);
        }
        if (!is_array($value)) {
            throw new \UnexpectedValueException("Invalid stored form metadata: {$containerName}.");
        }
        if ($containerName === 'form_actions' && !array_key_exists('form_actions', $value)) {
            $value = ['form_actions' => $value];
        }
        if ($excludeSensitive && $container instanceof PostMetaContainer) {
            $names = [];
            foreach (PostMetaDefinitions::checkout($container->getProvider())->forMerosRest($container) as $item) {
                $names[$item->getName()] = true;
            }
            $value = array_intersect_key($value, $names);
        }
        return $value;
    }

    /**
     * Helper for FormBuilder to retrieve the meta key for the form structure.
     *
     * @return string
     */
    public function getFormStructureMetaKey(): string {
        return self::FORM_STRUCTURE_META_KEY;
    }

    /**
     * Retrieves the form structure for the given post ID, or the default template's structure if no post ID is provided.
     *
     * @param integer|null $postId
     * @param boolean      $refresh
     *
     * @return array
     */
    public function getFormStructure(?int $postId = null, bool $refresh = false): array {
        if ($postId !== null) {
            $data = $this->inspect($postId, $refresh);
            if (array_key_exists('form_structure', $data)) {
                return $data['form_structure'];
            }
        }

        return $this->getFormTemplateStructure($refresh, $postId);
    }

    /**
     * Helper to retrieve the form structure from the template used by the given post, if one exists.
     *
     * @param boolean      $refresh
     * @param integer|null $postId The post whose template should be used, or null for the post type's default template.
     *
     * @return array
     */
    public function getFormTemplateStructure(bool $refresh = false, ?int $postId = null): array {
        $template = $this->__resolvePostFormTemplate($postId);
        if ($template === null) {
            return [];
        }

        if ($template['post'] instanceof FormTemplate) {
            $data = $this->inspect($template['post']->ID, $refresh);
            if (array_key_exists('form_structure', $data)) {
                return $data['form_structure'];
            }
        }

        if ($template['component'] instanceof FormComponent) {
            return $template['component']->serialize('storage');
        }

        return [];
    }

    /**
     * Retrieves the form actions for the given post ID, or the default template's actions if no post ID is provided.
     *
     * Posts whose template locks its actions always receive the template's actions.
     *
     * @param integer|null $postId
     * @param boolean      $refresh
     *
     * @return array
     */
    public function getFormActions(?int $postId = null, bool $refresh = false): array {
        if ($postId !== null && !$this->areFormActionsLocked($postId)) {
            $data = $this->inspect($postId, $refresh);
            if (array_key_exists(self::FORM_ACTIONS_META_KEY, $data)) {
                return $data[self::FORM_ACTIONS_META_KEY];
            }
        }

        return $this->getFormTemplateActions($refresh, $postId);
    }

    /**
     * Helper to retrieve the form actions from the template used by the given post, if one exists.
     *
     * @param boolean      $refresh
     * @param integer|null $postId The post whose template should be used, or null for the post type's default template.
     *
     * @return array
     */
    public function getFormTemplateActions(bool $refresh = false, ?int $postId = null): array {
        $template = $this->__resolvePostFormTemplate($postId);
        if ($template === null) {
            return [];
        }

        if ($template['post'] instanceof FormTemplate) {
            $data = $this->inspect($template['post']->ID, $refresh);
            return array_key_exists(self::FORM_ACTIONS_META_KEY, $data) 
                ? $data[self::FORM_ACTIONS_META_KEY]
                : [];
        }

        return $template['actions'];
    }

    /**
     * Parses the form actions into a structured array.
     *
     * @param array|string $actions
     *
     * @return array
     */
    private function __parseFormActions(array|string $actions): array {
        if (is_string($actions)) {
            $actions = unserialize($actions);
        }

        if (!array_key_exists('form_actions', $actions)) {
            return $actions;
        }

        $actions = $actions['form_actions'];

        foreach ($actions as $index => $action) {
            foreach ($action as $property => $value) {
                if ($property === '__form_data') {
                    $value = is_string($value)
                        ? (trim($value) === '' ? [] : json_decode($value, true))
                        : $value;
                    if (!is_array($value)) {
                        throw new \UnexpectedValueException('Invalid configuration for form action: ' . ($action['action'] ?? 'unknown') . '.');
                    }
                    $actions[$index] = array_merge($action, $value);
                    unset($actions[$index]['__form_data']);
                    break;
                }
            }
        }
        return $actions;
    }

    /**
     * Retrieves the form settings for the given post ID, or the default template's settings if no post ID is provided.
     *
     * @param integer|null $postId
     * @param boolean      $refresh
     *
     * @return array
     */
    public function getFormSettings(?int $postId = null, bool $refresh = false): array {
        if ($postId === null) {
            return $this->getFormTemplateSettings($refresh);
        }

        $container = null;

        if ($this instanceof TemplateCPT) {
            $container = $this->getContainer('form_template_settings');
        }

        else if ($this instanceof FormCPT) {
            $container = $this->getContainer('form_settings');
        }
        
        else if ($this instanceof FormHost) {
            $container = $this->getContainer('form_host_settings');
        }

        if ($container === null) {
            return [];
        }

        return $container->value($postId, $refresh);
    }

    /**
     * Helper to retrieve the form settings from the template used by the given post, if one exists.
     *
     * @param boolean      $refresh
     * @param integer|null $postId The post whose template should be used, or null for the post type's default template.
     *
     * @return array
     */
    public function getFormTemplateSettings(bool $refresh = false, ?int $postId = null): array {
        $template = $this->__resolvePostFormTemplate($postId);
        if ($template === null) {
            return [];
        }

        if ($template['post'] instanceof FormTemplate) {
            $templateCPT = PostTypes::get('form-template');

            return $templateCPT instanceof TemplateCPT
                ? $templateCPT->getFormSettings($template['post']->ID, $refresh)
                : [];
        }

        return $template['settings'];
    }

    /**
     * Retrieves the name of the form template used by the given post.
     *
     * @param integer|null $postId The post whose template should be used, or null for the post type's default template.
     *
     * @return string
     */
    public function getFormTemplateName(?int $postId = null): string {
        return $this->__resolvePostFormTemplate($postId)['name'] ?? '';
    }

    /**
     * Retrieves the title of the form template used by the given post.
     *
     * @param integer|null $postId The post whose template should be used, or null for the post type's default template.
     *
     * @return string
     */
    public function getFormTemplateTitle(?int $postId = null): string {
        return $this->__resolvePostFormTemplate($postId)['title'] ?? '';
    }

    /**
     * Retrieves the description of the form template used by the given post.
     *
     * @param integer|null $postId The post whose template should be used, or null for the post type's default template.
     *
     * @return string
     */
    public function getFormTemplateDescription(?int $postId = null): string {
        return $this->__resolvePostFormTemplate($postId)['description'] ?? '';
    }

    /**
     * Returns whether the given post has stored form data (structure, settings, actions or a template selection).
     *
     * @param integer $postId
     *
     * @return boolean
     */
    public function hasStoredFormData(int $postId): bool {
        foreach ($this->__getStoredFormDataMetaKeys() as $key) {
            if (metadata_exists('post', $postId, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resets the given post's form to its default state by removing its stored structure,
     * settings, actions and template selection.
     *
     * @param integer $postId
     *
     * @return void
     */
    public function resetForm(int $postId): void {
        foreach ($this->__getStoredFormDataMetaKeys() as $key) {
            delete_post_meta($postId, $key);
        }
    }

    /**
     * For internal use only.
     *
     * Returns the meta keys under which a post's form data is stored.
     *
     * @return array<int, string>
     */
    private function __getStoredFormDataMetaKeys(): array {
        return [
            self::FORM_STRUCTURE_META_KEY,
            self::FORM_ACTIONS_META_KEY,
            '_meros_' . self::FORM_ACTIONS_META_KEY,
            $this->__getFormSettingsMetaKey('default', true),
            self::FORM_TEMPLATE_META_KEY,
        ];
    }

    /**
     * Parses form settings into an array.
     *
     * @param string|array $settings
     *
     * @return array
     */
    private function __parseFormSettings(string|array $settings): array {
        if (is_string($settings)) {
            return unserialize($settings);
        }

        return is_array($settings) ? $settings : [];
    }

    /**
     * For internal use only.
     * Returns the meta key used to store the form settings for the current post type.
     * 
     * @param string $type The type of form settings key to retrieve (default, actions, settings).
     *
     * @return string
     */
    private function __getFormSettingsMetaKey(string $type = 'default', bool $withPrefix = false): string {
        if ($type === 'template' || ($type === 'default' && $this instanceof TemplateCPT)) {
            return $withPrefix ? '_meros_form_template_settings' : 'form_template_settings';
        }

        if ($type === 'form' || ($type === 'default' && $this instanceof FormCPT)) {
            return $withPrefix ? '_meros_form_settings' : 'form_settings';
        }

        if ($type === 'host' || ($type === 'default' && $this instanceof FormHost)) {
            return $withPrefix ? '_meros_form_host_settings' : 'form_host_settings';
        }

        throw new \InvalidArgumentException("Invalid form settings type: {$type}");
    }

    // =========================================================================
    // Form Builder
    // =========================================================================

    /**
     * Internal helper to retrieve the post type's FormBuilder instance.
     *
     * @return FormBuilder
     */
    private function formBuilder(): FormBuilder {
        if (!($this->formBuilder instanceof FormBuilder)) {
            $this->formBuilder = new FormBuilder($this);
        }

        return $this->formBuilder;
    }

    /**
     * Creates a Form instance using the form's structure.
     *
     * @param Post|int $post
     * @param array    $rows
     * @param array    $availableFields
     * @param boolean  $hideSubmitButton
     *
     * @return FormComponent
     */
    public function getFormInstance(Post|int $post, array $rows = [], array $availableFields = [], bool $hideSubmitButton = false): FormComponent {
        if (is_int($post)) {
            $post = Post::find($post);
        }

        if (!($post instanceof Post)) {
            throw new \InvalidArgumentException('Invalid post provided.');
        }

        return $this->formBuilder()->makeFormInstance($post, $rows, $availableFields, $hideSubmitButton);
    }

    // =========================================================================
    // Submission Handling
    // =========================================================================

    /**
     * Logs an error message related to form submission.
     *
     * @param string $message
     *
     * @return void
     */
    private function logSubmissionError(string $message): void {
        Log::channel('meros-flows')->error($message);
    }

    /**
     * Handles the submission of a form, storing the response and executing associated actions.
     *
     * @param integer      $id
     * @param array|string $data
     * @param array        $hiddenFields Field names reported hidden by the browser.
     *
     * @return array
     */
    public function handleSubmission(int $id, array|string $data, array $hiddenFields = []): array {
        $form = Post::find($id);

        if ($form === null) {
            return [
                'message' => 'Unable to locate form: Null Form Model.',
                'type'    => 'error'
            ];
        }

        $instance = $this->getFormInstance($form);
        if (!($instance instanceof FormComponent)) {
            $this->logSubmissionError('Failed to create form instance. Form ID: ' . $id);
            return [
                'message' => 'An error occurred while processing the form.',
                'type'    => 'error'
            ];
        }

        if (is_string($data)) {
            $data = json_decode(stripslashes($data), true);
        }

        try {
            $payload = $instance->buildSubmissionPayload($data, $hiddenFields);
        } catch (ValidationException $exception) {
            return ['message' => $exception->getMessage(), 'type' => 'error'];
        }

        $actions = $this->getFormActions($id);
        $storedResponseId = $this->storeFormResponse($id, $payload);
        if ($storedResponseId === false) {
            $this->logSubmissionError('Failed to store form response. Form ID: ' . $id);
            return [
                'message' => 'Failed to store form response.',
                'type'    => 'error'
            ];
        }

        $flowRunner = new FormActionsRunner($id, $storedResponseId, $actions, $payload);
        $result = $flowRunner->run();
        $completedActions = $flowRunner->getCompletedActions();

        $this->updateFormResponse(
            $storedResponseId, 
            $completedActions, 
            $result === false ? 'error' : 'success'
        );
    
        if ($result === false && !$flowRunner->getErrorAsSuccess()) {
            $this->logSubmissionError('Form submission error: ' . $flowRunner->getLastError());
            return [
                'message' => $flowRunner->getLastError(),
                'type'    => 'error'
            ];
        }

        $actionMessage = $flowRunner->getSuccessMessage();
        $message = $actionMessage
            ? wp_kses_post($actionMessage)
            : $this->parseFormSuccessMessage($instance->getSuccessMessage(), $payload['data']);

        return [
            'message' => $message,
            'type'    => 'success'
        ];
    }

    /**
     * Parses the form success message and replaces dynamic value placeholders with their resolved values.
     *
     * @param string $message
     * @param array  $fields
     *
     * @return string
     */
    private function parseFormSuccessMessage(string $message, array $fields): string {
        $submitted = [];
        foreach ($fields as $name => $entry) {
            if (isset($entry['field_type']) && $entry['field_type'] !== 'password') {
                $submitted[$name] = [
                    'type' => \MM\Meros\Support\FormDynamicValues::typeOf($entry['user_value']),
                    'value' => $entry['user_value'],
                ];
            }
        }

        $addSubmittedValues = static fn (array $values): array => ['submitted_fields' => $submitted] + $values;
        add_filter('meros_dynamic_form_values', $addSubmittedValues, PHP_INT_MAX);
        try {
            return FormDynamicValues::parseHtml($message);
        } finally {
            remove_filter('meros_dynamic_form_values', $addSubmittedValues, PHP_INT_MAX);
        }
    }

    /**
     * Stores a form response in the database.
     *
     * @param integer $formId
     * @param array   $responseData
     *
     * @return integer|false
     */
    private function storeFormResponse(int $formId, array $responseData): int|false {
        $response = FormResponse::create([
            'form_id'  => $formId,
            'response' => $responseData,
            'status'   => 'processing'
        ]);

        if (!($response instanceof FormResponse)) {
            return false;
        }

        return $response->id;
    }

    /**
     * Updates a form response in the database.
     *
     * @param integer $responseId
     * @param array   $completedActions
     * @param string  $status
     *
     * @return boolean
     */
    private function updateFormResponse(int $responseId, array $completedActions, string $status): bool {
        $response = FormResponse::find($responseId);
        if (!($response instanceof FormResponse)) {
            return false;
        }

        $response->status = $status;
        $response->completed_actions = $completedActions;
        return $response->save();
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Helper to retrieve a form's stored fields array.
     *
     * @param integer $postId
     * @param array   $config
     *
     * @return array|null
     */
    public function getStoredFields(int $postId, array $config = []): ?array {
        $form = Post::find($postId);

        if ($form === null) {
            return null;
        }

        $structure = $this->getFormStructure($postId);

        if ($structure === null) {
            return null;
        }

        $rows = $structure['rows'] ?? [];

        if ($rows === []) {
            return null;
        }

        $instance = $this->getFormInstance($form, $rows);

        if ($instance instanceof FormComponent) {
            $fields = $instance->getFields(true);

            $listType = is_string($config['list_type'] ?? null) && in_array($config['list_type'], ['options', 'with_type', 'full', 'template'])
                ? $config['list_type']
                : 'simple';

            $appendLabel  = $config['append_label'] ?? '';
            $prependLabel = $config['prepend_label'] ?? '';

            if (in_array($listType, ['simple', 'with_type', 'template'])) {
                $arr = [];
                
                foreach ($fields as $field) {
                    if (!($field instanceof Field)) {
                        continue;
                    }

                    $name  = $field->getName();
                    $label = '';

                    if ($prependLabel !== '') {
                        $label = $prependLabel;
                    }

                    $label .= $field->getLabel();

                    if ($appendLabel !== '') {
                        $label .= ' ' . $appendLabel;
                    }

                    if ($listType === 'simple') {
                        $arr[$name] = $label;
                    
                    } else if ($listType === 'template') {
                        $arr[$name] = $this->formatTemplateField($field, $label);
                    } else {
                        $arr[$name] = [
                            'name'      => $name,
                            'label'     => $label,
                            'data_type' => $field->getDataType(),
                            'type'      => $field->getType()
                        ];
                    }
                }

                return $arr;
            } else {
                return $fields->toArray();
            }
        }

        return null;
    }

    /**
     * Retrieves the template fields for the given post, either from the
     * configurable form template or the component form template it uses.
     *
     * @param integer|null $postId The post whose template should be used, or null for the post type's default template.
     *
     * @return array|null
     */
    public function getTemplateFields(?int $postId = null): ?array {
        $template = $this->__resolvePostFormTemplate($postId);
        if ($template === null) {
            return null;
        }

        if ($template['post'] instanceof FormTemplate) {
            return $this->getStoredFields(
                $template['post']->ID,
                [
                    'list_type' => 'template'
                ]
            );
        }

        if ($template['component'] instanceof FormComponent) {
            $fields = [];
            foreach ($template['component']->getFields() as $field) {
                $fields[$field->getName()] = $this->formatTemplateField($field, $field->getLabel());
            }
            return $fields;
        }

        return null;
    }

    /**
     * Formats a template field into an array structure suitable for use in forms.
     *
     * @param Field  $field
     * @param string $label
     *
     * @return array
     */
    private function formatTemplateField(Field $field, string $label): array {
        return [
            'name'        => $field->getName(),
            'label'       => $label,
            'description' => $field->getDescription(),
            'default'     => $field->getDefaultValue(),
            'locked'      => $field->isLocked(),
            ...$field->serialize('storage')
        ];
    }

    /**
     * Helper to locate a particular field from a form using its ID. Used by frontend ajax requests.
     *
     * @param Post        $post
     * @param string      $name
     * @param string      $originalName
     * @param string|null $fieldClass
     *
     * @return Field|null
     */
    public function findField(
        Post $post,
        string $name,
        string $originalName = '',
        ?string $fieldClass = null
    ): ?Field {
        $postId = $post->ID ?? 0;
        $structure = $this->getFormStructure($postId);

        if (!($post instanceof Post) || $structure === null) {
            return null;
        }

        $form = $this->getFormInstance($post, $structure['rows'] ?? []);
        $form = apply_filters("meros_render_form_{$postId}", $form);

        if (!($form instanceof FormComponent)) {
            return null;
        }

        $fields = [];
        foreach ($form->getFields(true) as $field) {
            if (!($field instanceof Field)) {
                continue;
            }

            $fields[] = $field;

            if ($field instanceof Repeater) {
                foreach ($field->getFields(true) as $repeaterField) {
                    if ($repeaterField instanceof Field) {
                        $fields[] = $repeaterField;
                    }
                }
            }
        }

        foreach (array_unique(array_filter([$name, $originalName])) as $candidateName) {
            foreach ($fields as $field) {
                if (
                    $field->getName() === $candidateName &&
                    ($fieldClass === null || $field instanceof $fieldClass)
                ) {
                    return $field;
                }
            }
        }

        return null;
    }
}