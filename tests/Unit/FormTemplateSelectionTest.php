<?php

namespace MM\Meros\Tests\Unit {

    use MM\Meros\Contracts\Features\Components\Form as FormComponent;
    use MM\Meros\Contracts\Features\Content\Concerns\UsesForms;
    use MM\Meros\Contracts\Features\Content\Interfaces\FormHost;
    use MM\Meros\Contracts\Features\Content\PostType;
    use MM\Meros\Facades\Content\PostTypes;
    use MM\Meros\Foundations\Testing\WordPressState;
    use MM\Meros\Testing\FeatureProvider;
    use MM\Meros\Testing\TestCase;

    final class FormTemplateSelectionTest extends TestCase {
        protected function setUp(): void {
            parent::setUp();
            WordPressState::$hooks = [];
            FormTemplateSelectionState::$meta = [];
        }

        public function test_post_types_can_declare_and_select_from_multiple_templates(): void {
            $host = PostTypes::checkout(new FeatureProvider($this->directory))->makeFrom(MultiTemplateHost::class);

            $this->assertSame(['contact', 'feedback'], $host->getDeclaredFormTemplateNames());
            $this->assertSame(['contact' => 'Contact us', 'feedback' => 'Feedback'], $host->getAvailableFormTemplates());
            $this->assertNull($host->getSelectedFormTemplateKey(5));
            $this->assertFalse($host->hasFormTemplate(5));

            $this->assertFalse($host->selectFormTemplate(5, 'unknown'));
            $this->assertTrue($host->selectFormTemplate(5, 'feedback'));
            $this->assertSame('feedback', $host->getSelectedFormTemplateKey(5));
            $this->assertSame('Feedback', $host->getFormTemplateTitle(5));
            $this->assertSame(['allow_add_components' => false], $host->getFormTemplateSettings(false, 5));
        }

        public function test_reset_removes_stored_form_data_and_template_selection(): void {
            $host = PostTypes::checkout(new FeatureProvider($this->directory))->makeFrom(MultiTemplateHost::class);
            $host->selectFormTemplate(5, 'contact');
            FormTemplateSelectionState::$meta[5]['_meros_form_structure'] = ['rows' => []];
            FormTemplateSelectionState::$meta[5]['_meros_form_host_settings'] = ['submit_button_text' => 'Send'];
            FormTemplateSelectionState::$meta[5]['form_actions'] = [];
            FormTemplateSelectionState::$meta[5]['unrelated'] = 'kept';

            $this->assertTrue($host->hasStoredFormData(5));
            $host->resetForm(5);

            $this->assertFalse($host->hasStoredFormData(5));
            $this->assertSame(['unrelated' => 'kept'], FormTemplateSelectionState::$meta[5]);
            $this->assertNull($host->getSelectedFormTemplateKey(5));
        }

        public function test_a_single_declared_template_is_used_by_default(): void {
            $host = PostTypes::checkout(new FeatureProvider($this->directory))->makeFrom(SingleTemplateHost::class);

            $this->assertSame('contact', $host->getSelectedFormTemplateKey(5));
            $this->assertSame('Contact us', $host->getFormTemplateTitle(5));
        }

        public function test_template_names_must_be_unique(): void {
            $this->expectException(\LogicException::class);
            PostTypes::checkout(new FeatureProvider($this->directory))->makeFrom(DuplicateTemplateHost::class);
        }

        public function test_selecting_a_template_copies_its_actions_to_the_post(): void {
            $host = PostTypes::checkout(new FeatureProvider($this->directory))->makeFrom(ActionsTemplateHost::class);

            $this->assertTrue($host->selectFormTemplate(5, 'editable'));

            $this->assertSame([
                'form_actions' => [[
                    'action'           => 'send-email',
                    'action_unique_id' => 'send-email_0',
                    'post_id'          => '5',
                    '__form_data'      => '{"action_label":"Notify"}',
                ]],
            ], FormTemplateSelectionState::$meta[5]['_meros_form_actions']);
        }

        public function test_selecting_a_template_keeps_existing_post_actions(): void {
            $host = PostTypes::checkout(new FeatureProvider($this->directory))->makeFrom(ActionsTemplateHost::class);
            FormTemplateSelectionState::$meta[5]['_meros_form_actions'] = ['form_actions' => []];

            $host->selectFormTemplate(5, 'editable');

            $this->assertSame(['form_actions' => []], FormTemplateSelectionState::$meta[5]['_meros_form_actions']);
        }

        public function test_templates_that_disallow_overrides_lock_post_actions(): void {
            $host = PostTypes::checkout(new FeatureProvider($this->directory))->makeFrom(ActionsTemplateHost::class);
            $host->selectFormTemplate(5, 'editable');
            $host->selectFormTemplate(6, 'locked');
            FormTemplateSelectionState::$meta[6]['_meros_form_actions'] = ['form_actions' => [['action' => 'custom']]];

            $this->assertFalse($host->areFormActionsLocked(5));
            $this->assertTrue($host->areFormActionsLocked(6));
            $this->assertSame([['action' => 'create-lead', 'action_label' => 'Lead']], $host->getFormActions(6));
        }
    }

    class ActionsTemplateHost extends PostType implements FormHost {
        use UsesForms;

        protected function configure(): void {
            $this->handle('actions-template-host');
            $this->hasForm()
                ->withTemplate('Editable', fn (FormComponent $form) => $form, [
                    ['action' => 'send-email', 'action_label' => 'Notify'],
                ])
                ->withTemplate('Locked', fn (FormComponent $form) => $form, [
                    ['action' => 'create-lead', 'action_label' => 'Lead'],
                ], ['allow_actions_overrides' => false]);
        }
    }

    class MultiTemplateHost extends PostType implements FormHost {
        use UsesForms;

        protected function configure(): void {
            $this->handle('multi-template-host');
            $this->hasForm()
                ->withTemplate('Contact', fn (FormComponent $form) => $form->title('Contact us'))
                ->withTemplate('Feedback', fn (FormComponent $form) => $form->title('Feedback'), [], ['allow_add_components' => false]);
        }
    }

    class SingleTemplateHost extends PostType implements FormHost {
        use UsesForms;

        protected function configure(): void {
            $this->handle('single-template-host');
            $this->hasForm()->withTemplate('Contact', fn (FormComponent $form) => $form->title('Contact us'));
        }
    }

    class DuplicateTemplateHost extends PostType implements FormHost {
        use UsesForms;

        protected function configure(): void {
            $this->handle('duplicate-template-host');
            $this->hasForm()
                ->withTemplate('Contact', fn (FormComponent $form) => $form)
                ->withTemplate('contact', fn (FormComponent $form) => $form);
        }
    }

    final class FormTemplateSelectionState {
        public static array $meta = [];
    }
}

namespace MM\Meros\Contracts\Features\Content\Concerns {
    use MM\Meros\Tests\Unit\FormTemplateSelectionState;

    function get_post_meta(int $postId, string $key = '', bool $single = false): mixed {
        return FormTemplateSelectionState::$meta[$postId][$key] ?? '';
    }

    function update_post_meta(int $postId, string $key, mixed $value): bool {
        FormTemplateSelectionState::$meta[$postId][$key] = $value;
        return true;
    }

    function delete_post_meta(int $postId, string $key): bool {
        unset(FormTemplateSelectionState::$meta[$postId][$key]);
        return true;
    }

    function metadata_exists(string $type, int $postId, string $key): bool {
        return array_key_exists($key, FormTemplateSelectionState::$meta[$postId] ?? []);
    }

    if (!function_exists(__NAMESPACE__ . '\wp_slash')) {
        function wp_slash(mixed $value): mixed { return $value; }
    }
    if (!function_exists(__NAMESPACE__ . '\wp_json_encode')) {
        function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }
    }
}

namespace MM\Meros\Support {
    if (!function_exists(__NAMESPACE__ . '\admin_url')) {
        function admin_url(string $path): string { return 'https://meros.test/wp-admin/' . $path; }
    }
    if (!function_exists(__NAMESPACE__ . '\is_user_logged_in')) {
        function is_user_logged_in(): bool { return false; }
    }
}
