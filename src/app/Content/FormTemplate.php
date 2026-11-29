<?php

namespace MM\Meros\App\Content;

use MM\Meros\Contracts\Features\Content\PostType;
use MM\Meros\Contracts\Features\Content\Interfaces\FormHost;
use MM\Meros\Contracts\Features\Content\Concerns\UsesForms;

class FormTemplate extends PostType implements FormHost {
    use UsesForms;

    /**
     * Configures the admin-only form templates. Templates can be created in WP Admin for use by
     * generic forms; templates declared by a post type cannot be deleted while it is registered.
     *
     * @return void
     */
    protected function configure(): void {
        $this->private()->showUi();
        $this->handle('form-template');
        $this->label('Form Template', 'Form Templates');
        $this->menuIcon('dashicons-feedback');
        $this->showInMenu('meros-forms');
        $this->taxonomy(FormTags::class);
        $this->supports(['title', 'editor', 'thumbnail'], false);
        $this->configureFormCapabilities();
        $this->capabilities(array_merge($this->getArg('capabilities'), [
            'delete_post' => 'delete_form_template',
        ]));
        add_filter('map_meta_cap', [$this, 'mapTemplateCapabilities'], 10, 4);
        $this->hasEditableForm()
            ->withActionsEditor()
            ->withFormSettings();

        add_filter('display_post_states', function (array $states, $post): array {
            if (is_object($post) && ($post->post_type ?? null) === $this->getHandle() && $this->isProtectedTemplate($post)) {
                $states['meros_form_template_provider'] = 'Provided by theme';
            }

            return $states;
        }, 10, 2);
    }

    /**
     * Returns whether the given template was declared by a post type that is currently registered.
     *
     * @param object|integer $post The template post (a \WP_Post or compatible object) or its ID.
     *
     * @return boolean
     */
    public function isProtectedTemplate(object|int $post): bool {
        $post = is_object($post) ? $post : get_post($post);
        if (!is_object($post) || ($post->post_type ?? null) !== $this->getHandle() || empty($post->ID)) {
            return false;
        }

        $owner = get_post_meta((int) $post->ID, self::FORM_TEMPLATE_OWNER_META_KEY, true);

        return is_string($owner) && $owner !== '' && post_type_exists($owner);
    }

    /**
     * Resolves template deletion permissions, denying deletion of templates declared by a registered post type.
     *
     * @param array<string> $capabilities The primitive capabilities already required by WordPress.
     * @param string        $capability   The requested meta capability.
     * @param integer       $userId       The user whose permissions are being checked.
     * @param array         $args         Arguments containing the target post ID.
     *
     * @return array<string>
     */
    public function mapTemplateCapabilities(array $capabilities, string $capability, int $userId, array $args): array {
        if (!in_array($capability, ['delete_post', 'delete_form_template'], true)) {
            return $capabilities;
        }

        $post = isset($args[0]) ? get_post((int) $args[0]) : null;
        if (!is_object($post) || ($post->post_type ?? null) !== $this->getHandle()) {
            return $capability === 'delete_form_template' ? ['do_not_allow'] : $capabilities;
        }

        if ($this->isProtectedTemplate($post)) {
            return ['do_not_allow'];
        }

        return array_map(
            fn (string $requiredCapability): string => $requiredCapability === 'delete_form_template'
                ? 'edit_forms'
                : $requiredCapability,
            $capabilities
        );
    }
}
