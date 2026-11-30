<?php

namespace MM\Meros\Support;

use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;

use MM\Meros\App\Models\Post;
use MM\Meros\App\Content\Form as FormPostType;
use MM\Meros\App\Content\FormTemplate;
use MM\Meros\Contracts\Features\Components\Form as FormComponent;
use MM\Meros\Contracts\Features\Content\Interfaces\FormHost;
use MM\Meros\Contracts\Features\Content\PostType;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

final class MerosAPIWriter {
    /**
     * Validates a payload before any writes, including current exposure and term membership.
     *
     * @param PostType $type The exposed post type.
     * @param object $payload The decoded JSON object.
     * @param int|null $postId The existing post ID, or null for creation.
     * @return void
     */
    public function validate(PostType $type, object $payload, ?int $postId): void {
        $schemas  = app(MerosAPISchemas::class);
        $metadata = $schemas->metadata($type);
        $allowed  = array_fill_keys(array_keys($schemas->postProperties()), true);
        $settings = [];

        foreach ($metadata as $name => $definition) {
            if ($type instanceof FormHost && $definition['container']->getName() === $schemas->settingsName($type)) {
                if (!($type instanceof FormTemplate) && in_array($name, ['form_template', 'form_template_id'], true)) {
                    continue;
                }

                $settings[$name] = true;
            } else {
                $allowed[$name] = true;
            }
        }

        $allowed['taxonomies'] = true;

        if ($type instanceof FormHost) {
            $allowed['form_structure'] = $allowed['form_settings'] = true;

            if (!($type instanceof FormTemplate)) {
                $allowed['form_template'] = true;
            }
        }

        foreach (get_object_vars($payload) as $name => $value) {
            if (!isset($allowed[$name])) {
                throw ValidationException::withMessages([$name => ['This property is not writable through the Meros API.']]);
            }
        }

        if (isset($payload->form_settings) && is_object($payload->form_settings)) {
            foreach (array_keys(get_object_vars($payload->form_settings)) as $name) {
                if (!isset($settings[$name])) {
                    throw ValidationException::withMessages(['form_settings.' . $name => ['This setting is not exposed through the Meros API.']]);
                }
            }
        }

        $validator = new Validator();
        $validator->setMaxErrors(20);
        $result = $validator->validate($payload, $schemas->load($type));

        if (!$result->isValid()) {
            throw ValidationException::withMessages((new ErrorFormatter())->format($result->error()));
        }

        foreach (get_object_vars($payload->taxonomies ?? (object) []) as $taxonomy => $ids) {
            if (!in_array($taxonomy, $type->getTaxonomyHandles(), true) || !taxonomy_exists($taxonomy)) {
                throw ValidationException::withMessages(['taxonomies.' . $taxonomy => ['This taxonomy is not associated with the post type.']]);
            }

            foreach ($ids as $id) {
                $term = get_term($id, $taxonomy);

                if ($term === null || is_wp_error($term)) {
                    throw ValidationException::withMessages(['taxonomies.' . $taxonomy => ['Every term ID must exist in the specified taxonomy.']]);
                }
            }
        }

        if (($payload->post_parent ?? 0) > 0 && (!get_post($payload->post_parent) || $payload->post_parent === $postId)) {
            throw ValidationException::withMessages(['post_parent' => ['The parent must be an existing, different post.']]);
        }

        if ($type instanceof FormHost) {
            if (property_exists($payload, 'form_template')) {
                if ($postId !== null) {
                    throw ValidationException::withMessages(['form_template' => ['A template can only be selected when creating a post.']]);
                }

                $this->resolveTemplateKey($type, $payload->form_template);
            }

            if (isset($payload->form_structure)) {
                $types = (new FormBuilder($type))->getAvailableFieldTypes();

                $check = function (object $component) use (&$check, $types): void {
                    if (isset($component->type) && !isset($types[$component->type])) {
                        throw ValidationException::withMessages(['form_structure' => ['A field type is no longer available in the form builder. Regenerate the schema.']]);
                    }

                    foreach ($component->fields ?? [] as $field) {
                        $check($field);
                    }

                    foreach ($component->rows ?? [] as $row) {
                        $check($row);
                    }

                    if (isset($component->childGroup)) {
                        $check($component->childGroup);
                    }
                };

                $check($payload->form_structure);
            }

            if ($postId !== null || !property_exists($payload, 'form_template')) {
                $this->validateTemplateSettings($type, $payload, $postId);
            }
        }
    }

    /**
     * Persists a validated partial payload using WordPress APIs on its database connection.
     *
     * @param PostType $type The post type.
     * @param object $payload The validated JSON object.
     * @param int|null $postId The existing ID, or null to create a draft.
     * @return int The saved post ID.
     */
    public function save(PostType $type, object $payload, ?int $postId): int {
        global $wpdb;

        $creating = $postId === null;
        $schemas = app(MerosAPISchemas::class);
        $values = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $post = array_intersect_key($values, $schemas->postProperties());

        if ($postId === null) {
            $post['post_type'] = $type->getHandle();
            $post['post_status'] ??= 'draft';
        } else {
            $post['ID'] = $postId;
        }

        if ($wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('Could not start the API write transaction.');
        }

        try {
            $saved = $postId === null ? wp_insert_post(wp_slash($post), true) : wp_update_post(wp_slash($post), true);

            if (is_wp_error($saved)) {
                throw ValidationException::withMessages(['post' => $saved->get_error_messages()]);
            }

            if (!$saved) {
                throw new \RuntimeException('WordPress did not save the post.');
            }

            $postId = (int) $saved;
            $templateSettings = [];
            $usesTemplate = false;

            if ($type instanceof FormHost && !($type instanceof FormTemplate)) {
                if ($creating) {
                    $key = isset($values['form_template'])
                        ? $this->resolveTemplateKey($type, $values['form_template'])
                        : (count($type->getDeclaredFormTemplateNames()) === 1 ? $type->getDeclaredFormTemplateNames()[0] : null);

                    if ($key !== null && (!$type->selectFormTemplate($postId, $key) || (string) get_post_meta($postId, '_meros_form_template', true) !== $key)) {
                        throw new \RuntimeException('WordPress could not save the selected form template.');
                    }
                }

                $usesTemplate = $type->hasFormTemplate($postId);
                $templateSettings = $type->getFormTemplateSettings(true, $postId);
                $this->validateTemplateSettings($type, $payload, $postId);

                if ($usesTemplate) {
                    $changes = [];

                    foreach ([
                        'post_title' => ['allow_edit_form_title', $type->getFormTemplateTitle($postId)],
                        'post_content' => ['allow_edit_form_description', $type->getFormTemplateDescription($postId)],
                    ] as $property => [$permission, $templateValue]) {
                        if (!filter_var($templateSettings[$permission] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                            if (array_key_exists($property, $values) && $values[$property] !== $templateValue) {
                                throw ValidationException::withMessages([$property => ['This property is locked by the template.']]);
                            }

                            if ($creating) {
                                $changes[$property] = $templateValue;
                            }
                        }
                    }

                    if ($changes !== []) {
                        $updated = wp_update_post(wp_slash(['ID' => $postId] + $changes), true);

                        if (!$updated || is_wp_error($updated)) {
                            throw new \RuntimeException('WordPress could not apply the locked template properties.');
                        }
                    }
                }
            }

            $containers = [];
            $metadata = $schemas->metadata($type);

            if ($type instanceof FormHost && array_key_exists('form_settings', $values)) {
                foreach ($metadata as $name => $definition) {
                    $container = $definition['container'];

                    if ($container->getName() !== $schemas->settingsName($type)) {
                        continue;
                    }

                    if (!($type instanceof FormTemplate) && in_array($name, ['form_template', 'form_template_id'], true)) {
                        continue;
                    }

                    $key = $container->getName(true);
                    $containers[$key] ??= $container->value($postId, true);

                    if (!$this->isFormSettingLocked($name, $templateSettings)) {
                        $containers[$key][$name] = $container->getItemDefault($name);
                    }
                }
            }

            foreach ($metadata as $name => $definition) {
                if ($type instanceof FormHost && $name === 'form_actions') {
                    continue;
                }

                $container = $definition['container'];
                $isSettings = $type instanceof FormHost && $container->getName() === $schemas->settingsName($type);
                $source = $isSettings ? ($values['form_settings'] ?? []) : $values;

                if (!array_key_exists($name, $source)) {
                    continue;
                }

                $key = $container->getName(true);
                $containers[$key] ??= $container->value($postId, true);
                $containers[$key][$name] = $source[$name];
            }

            foreach ($containers as $key => $value) {
                $this->saveMeta($postId, $key, $value);
            }

            if ($type instanceof FormHost && array_key_exists('form_actions', $values)) {
                $this->saveMeta($postId, '_meros_form_actions', $type->getFormActionsStorageValue($values['form_actions'], $postId));
                delete_post_meta($postId, 'form_actions');
                delete_post_meta($postId, '__meros_form_actions');
            }

            if ($type instanceof FormHost && (array_key_exists('form_structure', $values) || ($creating && $usesTemplate))) {
                $rows = isset($values['form_structure']) ? $this->normaliseFormRows($type, $values['form_structure']) : [];

                if ($usesTemplate) {
                    $templateRows = $type->getFormTemplateStructure(true, $postId)['rows'] ?? [];
                    $existingRows = $creating ? $templateRows : ($type->getFormStructure($postId, true)['rows'] ?? $templateRows);
                    $rows = (new MerosAPITemplateStructure($templateRows, $existingRows, $templateSettings, $type->getProvider()))->merge($existingRows, $rows);
                }

                $storedPost = get_post($postId);

                if (!is_object($storedPost)) {
                    throw new \RuntimeException('WordPress could not reload the saved form post.');
                }

                // Laravel may use a different connection and cannot see this uncommitted post.
                $model = new Post();
                $model->setRawAttributes((array) $storedPost, true);

                try {
                    $structure = (new FormBuilder($type))->makeFormInstance($model, $rows, useStoredRows: false)->serialize('storage');
                } catch (\InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['form_structure' => [$exception->getMessage()]]);
                }

                $this->saveMeta($postId, $type->getFormStructureMetaKey(), $structure);
                delete_post_meta($postId, '__meros_form_structure');
            }

            foreach ($values['taxonomies'] ?? [] as $taxonomy => $ids) {
                $result = wp_set_object_terms($postId, $ids, $taxonomy, false);

                if (is_wp_error($result)) {
                    throw new \RuntimeException('WordPress could not save taxonomy assignments.');
                }
            }

            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('Could not commit the API write transaction.');
            }
        } catch (\Throwable $exception) {
            if ($wpdb->query('ROLLBACK') === false) {
                Log::channel('meros-api')->error('Meros API write transaction rollback failed.');
            }

            if ($postId !== null) {
                clean_post_cache($postId);
                clean_object_term_cache($postId, $type->getHandle());
            }

            throw $exception;
        }

        clean_post_cache($postId);
        return $postId;
    }

    /**
     * Converts direct fields to rows using the form component's automatic layout.
     *
     * @param FormHost $type The form host providing the component context.
     * @param array $container The form or field group definition.
     * @return array The normalized rows, retaining the supplied field properties.
     */
    private function normaliseFormRows(FormHost $type, array $container): array {
        if (array_key_exists('fields', $container)) {
            $fields = $container['fields'];

            $form = FormComponent::__make($type->getProvider(), function (FormComponent $form) use ($fields): void {
                foreach ($fields as $field) {
                    $form->field($field['type'], ['name' => $field['name']]);
                }
            });

            $rows = [];
            $offset = 0;

            foreach ($form->getRows() as $row) {
                $count = count($row->getFields());

                if ($count > 0) {
                    $rows[] = ['fields' => array_slice($fields, $offset, $count), '__api_smart_row' => true];
                    $offset += $count;
                }
            }

            return $rows;
        }

        $rows = $container['rows'] ?? [];

        foreach ($rows as &$row) {
            if (isset($row['childGroup'])) {
                $row['childGroup']['rows'] = $this->normaliseFormRows($type, $row['childGroup']);
                unset($row['childGroup']['fields']);
            }
        }

        return $rows;
    }

    /**
     * Resolves a declared template key or a compatible generic template's post slug.
     *
     * @param FormHost $type The form host.
     * @param string $name The supplied template name.
     * @return string The internal template selection key.
     */
    private function resolveTemplateKey(FormHost $type, string $name): string {
        $templates = $type->getAvailableFormTemplates();

        if ($type instanceof FormPostType && $type->getDeclaredFormTemplateNames() === []) {
            foreach (array_keys($templates) as $key) {
                $post = get_post((int) $key);

                if (is_object($post) && $post->post_name === $name) {
                    return (string) $key;
                }
            }
        } elseif (array_key_exists($name, $templates)) {
            return $name;
        }

        throw ValidationException::withMessages(['form_template' => ['The requested template is not available for this post type.']]);
    }

    /**
     * Validates template action and settings permissions for the selected post.
     *
     * @param FormHost $type The form host.
     * @param object $payload The validated request.
     * @param int|null $postId The post using the template.
     * @return void
     */
    private function validateTemplateSettings(FormHost $type, object $payload, ?int $postId): void {
        if (property_exists($payload, 'form_actions') && $type->areFormActionsLocked($postId)) {
            throw ValidationException::withMessages(['form_actions' => ['The template does not allow action overrides.']]);
        }

        $settings = $type->getFormTemplateSettings(true, $postId);

        foreach (array_keys(get_object_vars($payload->form_settings ?? (object) [])) as $name) {
            if ($this->isFormSettingLocked($name, $settings)) {
                throw ValidationException::withMessages(['form_settings.' . $name => ['This setting is locked by the template.']]);
            }
        }
    }

    /**
     * Determines whether a form setting is controlled by its template.
     *
     * @param string $name The form setting name.
     * @param array $settings The template settings.
     * @return bool
     */
    private function isFormSettingLocked(string $name, array $settings): bool {
        if (in_array($name, ['submit_button_text', 'success_message'], true)) {
            $permission = 'allow_edit_' . $name;

            return array_key_exists($permission, $settings) && !filter_var($settings[$permission], FILTER_VALIDATE_BOOLEAN);
        }

        return in_array($name, ['display_as_pages', 'show_success_on_new_page', 'show_submit_another_response'], true)
            && filter_var($settings['lock_' . $name] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Writes metadata while distinguishing an unchanged value from a failed write.
     *
     * @param int $postId The post ID.
     * @param string $key The canonical storage key.
     * @param array $value The metadata value.
     * @return void
     */
    private function saveMeta(int $postId, string $key, array $value): void {
        $post = get_post($postId);

        if (!is_object($post)) {
            throw new \RuntimeException('WordPress could not reload the post for metadata sanitization.');
        }

        $value = sanitize_meta($key, $value, 'post', $post->post_type);

        if (!is_array($value)) {
            throw new \UnexpectedValueException('A form or metadata container sanitizer returned an invalid value.');
        }

        if (update_post_meta($postId, $key, wp_slash($value)) === false && get_post_meta($postId, $key, true) !== $value) {
            throw new \RuntimeException('WordPress could not save post metadata.');
        }
    }
}
