<?php

namespace MM\Meros\Tests\Unit {

    use MM\Meros\App\Components\Fields\Hidden;
    use MM\Meros\App\Components\Fields\Repeater;
    use MM\Meros\App\Components\Fields\Select;
    use MM\Meros\Contracts\Features\Automation\FlowAction;
    use MM\Meros\Contracts\Features\Components\Form as FormComponent;
    use MM\Meros\Contracts\Features\Content\Concerns\UsesForms;
    use MM\Meros\Contracts\Features\Content\Interfaces\FormHost;
    use MM\Meros\Contracts\Features\Content\PostType;
    use MM\Meros\Facades\Automation\FlowActions;
    use MM\Meros\Facades\Components\Fields;
    use MM\Meros\Facades\Content\PostTypes;
    use MM\Meros\Facades\Framework;
    use MM\Meros\Foundations\Testing\WordPressState;
    use MM\Meros\Testing\FeatureProvider;
    use MM\Meros\Testing\TestCase;

    require_once dirname(__DIR__) . '/Support/WordPressFunctionDoubles.php';

    final class FormTemplateSelectionTest extends TestCase {
        protected function setUp(): void {
            parent::setUp();
            \MM\Meros\Tests\Support\WordPressFunctionDoublesState::$mode = 'forms';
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

        /**
         * Boots both editors under one provider to check option isolation without changing the saved meta key.
         */
        public function test_form_action_editors_only_show_private_actions_to_hosts_that_opt_in(): void {
            $provider = new FeatureProvider($this->directory);
            Framework::swap($provider);
            foreach (['hidden' => Hidden::class, 'repeater' => Repeater::class, 'select' => Select::class] as $alias => $class) {
                Fields::checkout($provider)->register($class, $alias);
            }
            FlowActions::checkout($provider)->register(FlowAction::class, 'public_action');
            FlowActions::checkout($provider)->register(PrivateFormAction::class, 'private_action');

            $standard = PostTypes::checkout($provider)->makeFrom(ActionsEditorHost::class);
            $optedIn = PostTypes::checkout($provider)->makeFrom(PrivateActionsEditorHost::class);
            do_action('meros_framework_booted');

            foreach ([[$standard, ['public_action']], [$optedIn, ['public_action', 'private_action']]] as [$host, $expected]) {
                $container = $host->getMetaContainers()[0];
                $this->assertSame('_meros_form_actions', $container->getName(true));
                $this->assertSame([$host->getHandle()], $container->getPostTypes());

                $repeater = $container->getFields(true)->first();
                $this->assertInstanceOf(Repeater::class, $repeater);
                $select = $repeater->getFields(true)->first();
                $this->assertInstanceOf(Select::class, $select);
                $this->assertSame($expected, array_keys($select->toArray()['options']));
            }
        }
    }

    class PrivateFormAction extends FlowAction {
        /** Requires a host to opt in before the action appears in its editor. */
        public static bool $private = true;
    }

    class ActionsEditorHost extends PostType implements FormHost {
        use UsesForms;

        /** Sets up the default editor, which must not pick up another host's private actions. */
        protected function configure(): void {
            $this->handle('standard-host');
            $this->withActionsEditor();
        }
    }

    class PrivateActionsEditorHost extends PostType implements FormHost {
        use UsesForms;

        /** Opts into a private action while sharing the standard editor's storage key. */
        protected function configure(): void {
            $this->handle('opted-in-host');
            $this->withActionsEditor(['private_action']);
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
