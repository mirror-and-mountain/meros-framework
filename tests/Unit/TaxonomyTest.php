<?php

namespace MM\Meros\Tests\Unit {

    use MM\Meros\Contracts\Features\Content\PostType;
    use MM\Meros\Contracts\Features\Content\Taxonomy;
    use MM\Meros\App\Content\Form;
    use MM\Meros\App\Content\FormTags;
    use MM\Meros\App\Content\FormTemplate;
    use MM\Meros\Facades\Content\PostTypes;
    use MM\Meros\Facades\Content\Taxonomies;
    use MM\Meros\Foundations\Testing\WordPressState;
    use MM\Meros\Testing\FeatureProvider;
    use MM\Meros\Testing\TestCase;

    final class TaxonomyTest extends TestCase {
        protected function setUp(): void {
            parent::setUp();
            WordPressState::$hooks = [];
            TaxonomyWordPressState::$taxonomies = [];
            TaxonomyWordPressState::$postTypes = ['post' => [], 'page' => []];
            TaxonomyWordPressState::$registrations = [];
            TaxonomyWordPressState::$events = [];
            TaxonomyWordPressState::$failRegistration = false;
            TaxonomyWordPressState::$capabilities = ['read_forms', 'edit_forms'];
            TaxonomyWordPressState::$posts = [];
            TaxonomyWordPressState::$meta = [];
            TaxonomyWordPressState::$admin = false;
            TaxonomyWordPressState::$screen = null;
        }

        public function test_standalone_taxonomy_registration_preserves_configuration_and_ownership(): void {
            $provider = new FeatureProvider($this->directory);
            Taxonomies::checkout($provider)->register(Genre::class, 'genres');
            $taxonomy = Taxonomies::checkout($provider)->makeFrom('genres');
            $taxonomy->description('Book genres')->postTypes(['post', 'page'])->postType('post');

            do_action('init');
            $taxonomy->register();

            $this->assertSame($provider, $taxonomy->getProvider());
            $this->assertSame($taxonomy, Taxonomies::get('genre'));
            $this->assertSame(['post', 'page'], TaxonomyWordPressState::$taxonomies['genre']['postTypes']);
            $this->assertSame(['genre'], TaxonomyWordPressState::$registrations);
            $args = TaxonomyWordPressState::$taxonomies['genre']['args'];
            $this->assertSame('Genres', $args['labels']['name']);
            $this->assertSame('Book genres', $args['description']);
            $this->assertTrue($args['hierarchical']);
            $this->assertTrue($args['show_in_rest']);
        }

        public function test_callback_taxonomy_uses_the_inferred_post_type_handle_and_preserves_raw_taxonomies(): void {
            $provider = new FeatureProvider($this->directory);
            $postType = PostTypes::checkout($provider)->makeFrom(Book::class);

            do_action('init');

            $this->assertSame(['book'], TaxonomyWordPressState::$taxonomies['reading-level']['postTypes']);
            $this->assertSame(['category'], TaxonomyWordPressState::$postTypes['book']['taxonomies']);
            $this->assertSame(['title', 'editor'], TaxonomyWordPressState::$postTypes['book']['supports']);
            $this->assertSame($provider, Taxonomies::get('reading-level')->getProvider());
            $this->assertSame('book', $postType->getHandle());
        }

        public function test_label_changes_refresh_generated_labels_without_losing_overrides(): void {
            $provider = new FeatureProvider($this->directory);
            $taxonomy = Taxonomies::checkout($provider)->make(function (Taxonomy $taxonomy) {
                $taxonomy->handle('genre')->labels(['menu_name' => 'Browse Genres']);
                $taxonomy->label('Genre');
            });
            $taxonomy->label('Book Genre', 'Book Genres');
            $taxonomy->register();

            $labels = TaxonomyWordPressState::$taxonomies['genre']['args']['labels'];
            $this->assertSame('Book Genres', $labels['name']);
            $this->assertSame('Add New Book Genre', $labels['add_new_item']);
            $this->assertSame('Browse Genres', $labels['menu_name']);
        }

        public function test_class_taxonomies_are_reused_and_associate_when_registered_before_post_types(): void {
            $provider = new FeatureProvider($this->directory);
            $first = PostTypes::checkout($provider)->make(['handle' => 'book']);
            $second = PostTypes::checkout($provider)->make(['handle' => 'film']);
            $taxonomy = $first->taxonomy(Genre::class);
            $this->assertSame($taxonomy, $second->taxonomy(Genre::class));
            $first->taxonomy(Genre::class);

            $taxonomy->register();
            $first->register();
            $second->register();

            $this->assertSame(['book', 'film'], $taxonomy->getPostTypes());
            $this->assertSame(['book', 'film'], TaxonomyWordPressState::$taxonomies['genre']['postTypes']);
            $this->assertSame(['genre'], TaxonomyWordPressState::$registrations);
        }

        public function test_existing_core_taxonomy_can_be_associated_after_post_type_registration(): void {
            TaxonomyWordPressState::$taxonomies['category'] = ['postTypes' => ['post'], 'args' => ['public' => true]];
            $provider = new FeatureProvider($this->directory);
            $postType = PostTypes::checkout($provider)->make(['handle' => 'book']);
            $postType->register();
            $taxonomy = $postType->taxonomy(function (Taxonomy $taxonomy) {
                $taxonomy->handle('category')->core()->private();
            });
            $taxonomy->register();

            $this->assertSame(['post', 'book'], TaxonomyWordPressState::$taxonomies['category']['postTypes']);
            $this->assertSame(['public' => true], TaxonomyWordPressState::$taxonomies['category']['args']);
            $this->assertSame([], TaxonomyWordPressState::$registrations);
        }

        public function test_taxonomy_hook_runs_after_post_types_even_when_taxonomy_is_created_first(): void {
            $provider = new FeatureProvider($this->directory);
            $taxonomy = Taxonomies::checkout($provider)->makeFrom(InferredTaxonomy::class);
            PostTypes::checkout($provider)->make(function (PostType $postType) {
                $postType->handle('book');
                $postType->taxonomy(InferredTaxonomy::class);
            });
            do_action('init');

            $this->assertSame('inferredtaxonomy', $taxonomy->getHandle());
            $this->assertSame(['book'], TaxonomyWordPressState::$taxonomies[$taxonomy->getHandle()]['postTypes']);
            $this->assertSame(['post:book', 'taxonomy:inferredtaxonomy'], TaxonomyWordPressState::$events);
        }

        /** @dataProvider invalidHandles */
        public function test_invalid_taxonomy_handles_fail_explicitly(string $handle): void {
            $provider = new FeatureProvider($this->directory);
            $taxonomy = Taxonomies::checkout($provider)->make(['handle' => $handle]);
            $this->expectException(\InvalidArgumentException::class);
            $taxonomy->register();
        }

        public static function invalidHandles(): array {
            return [[''], [str_repeat('a', 33)], ['invalid handle']];
        }

        public function test_wordpress_registration_errors_are_reported(): void {
            $provider = new FeatureProvider($this->directory);
            $taxonomy = Taxonomies::checkout($provider)->make(['handle' => str_repeat('a', 32)]);
            TaxonomyWordPressState::$failRegistration = true;
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Registration rejected');
            $taxonomy->register();
        }

        public function test_taxonomy_rejects_feature_classes_outside_the_contract(): void {
            $provider = new FeatureProvider($this->directory);
            $postType = PostTypes::checkout($provider)->make(['handle' => 'book']);
            $this->expectException(\InvalidArgumentException::class);
            $postType->taxonomy(Book::class);
        }

        public function test_forms_and_form_templates_share_the_non_hierarchical_form_tags_taxonomy(): void {
            $provider = new FeatureProvider($this->directory);
            $form = PostTypes::checkout($provider)->makeFrom(Form::class);
            $template = PostTypes::checkout($provider)->makeFrom(FormTemplate::class);

            do_action('init');

            $taxonomy = Taxonomies::get('form-tags');
            $this->assertInstanceOf(FormTags::class, $taxonomy);
            $this->assertSame(['form', 'form-template'], TaxonomyWordPressState::$taxonomies['form-tags']['postTypes']);
            $this->assertFalse(TaxonomyWordPressState::$taxonomies['form-tags']['args']['hierarchical']);
            $this->assertTrue(TaxonomyWordPressState::$taxonomies['form-tags']['args']['show_in_rest']);
            $this->assertTrue(TaxonomyWordPressState::$taxonomies['form-tags']['args']['show_admin_column']);
            $this->assertSame(['form-tags'], TaxonomyWordPressState::$registrations);
            $this->assertSame($taxonomy, $form->taxonomy(FormTags::class));
            $this->assertSame($taxonomy, $template->taxonomy(FormTags::class));
            $this->assertSame('meros-forms', TaxonomyWordPressState::$postTypes['form']['show_in_menu']);
            $this->assertSame('meros-forms', TaxonomyWordPressState::$postTypes['form-template']['show_in_menu']);
            $this->assertFalse(TaxonomyWordPressState::$postTypes['form-template']['public']);
            $this->assertTrue(TaxonomyWordPressState::$postTypes['form-template']['show_ui']);
            $this->assertFalse(TaxonomyWordPressState::$taxonomies['form-tags']['args']['show_in_menu']);
        }

        public function test_form_permissions_separate_reading_from_editing_and_allow_template_creation(): void {
            $provider = new FeatureProvider($this->directory);
            $template = PostTypes::checkout($provider)->makeFrom(FormTemplate::class, [
                'args' => ['capabilities' => ['edit_posts' => 'edit_templates']],
            ]);
            $form = PostTypes::checkout($provider)->makeFrom(Form::class);

            foreach ([$form, $template] as $postType) {
                $capabilities = $postType->getArg('capabilities');
                $this->assertSame('read_forms', $capabilities['edit_posts']);
                $this->assertSame('read_forms', $capabilities['read_post']);
                $this->assertSame($postType === $form ? 'edit_form' : 'edit_forms', $capabilities['edit_post']);
                $this->assertFalse($postType->getArg('map_meta_cap'));
            }

            foreach (['create_posts', 'delete_post', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts'] as $capability) {
                $this->assertSame($capability === 'delete_post' ? 'delete_form_template' : 'edit_forms', $template->getArg('capabilities')[$capability]);
                $this->assertSame($capability === 'delete_post' ? 'delete_form' : 'edit_forms', $form->getArg('capabilities')[$capability]);
            }

            $this->assertSame([
                'manage_terms' => 'read_forms',
                'edit_terms' => 'edit_forms',
                'delete_terms' => 'edit_forms',
                'assign_terms' => 'edit_forms',
            ], Taxonomies::get('form-tags')->getArg('capabilities'));
        }

        public function test_declared_templates_cannot_be_deleted_while_their_post_type_is_registered(): void {
            $provider = new FeatureProvider($this->directory);
            PostTypes::checkout($provider)->makeFrom(FormTemplate::class);
            TaxonomyWordPressState::$postTypes['event'] = [];
            TaxonomyWordPressState::$posts = [
                10 => (object) ['ID' => 10, 'post_type' => 'form-template'],
                11 => (object) ['ID' => 11, 'post_type' => 'form-template'],
                12 => (object) ['ID' => 12, 'post_type' => 'form-template'],
            ];
            TaxonomyWordPressState::$meta = [
                10 => ['_meros_form_template_owner' => 'event'],
                11 => ['_meros_form_template_owner' => 'unregistered'],
            ];

            $map = fn (int $postId): array => apply_filters('map_meta_cap', ['delete_form_template'], 'delete_post', 1, [$postId]);

            $this->assertSame(['do_not_allow'], $map(10));
            $this->assertSame(['edit_forms'], $map(11));
            $this->assertSame(['edit_forms'], $map(12));
        }

        public function test_readers_cannot_bulk_edit_but_managers_can_edit_forms_and_templates(): void {
            $provider = new FeatureProvider($this->directory);
            PostTypes::checkout($provider)->makeFrom(Form::class);
            PostTypes::checkout($provider)->makeFrom(FormTemplate::class);
            $actions = ['edit' => 'Edit', 'trash' => 'Trash', 'export' => 'Export'];

            foreach (['form', 'form-template'] as $postType) {
                do_action('current_screen', (object) ['base' => 'edit', 'post_type' => $postType, 'id' => 'edit-' . $postType]);
                TaxonomyWordPressState::$capabilities = ['read_forms'];
                $this->assertSame(['export' => 'Export'], apply_filters('bulk_actions-edit-' . $postType, $actions));
                TaxonomyWordPressState::$capabilities[] = 'edit_forms';
                $this->assertSame($actions, apply_filters('bulk_actions-edit-' . $postType, $actions));
            }
        }

        public function test_template_provider_label_is_limited_to_declared_templates(): void {
            $provider = new FeatureProvider($this->directory);
            PostTypes::checkout($provider)->makeFrom(FormTemplate::class);
            TaxonomyWordPressState::$postTypes['event'] = [];
            TaxonomyWordPressState::$meta = [10 => ['_meros_form_template_owner' => 'event']];
            $states = ['draft' => 'Draft'];

            $this->assertSame([
                'draft' => 'Draft',
                'meros_form_template_provider' => 'Provided by theme',
            ], apply_filters('display_post_states', $states, (object) ['ID' => 10, 'post_type' => 'form-template']));
            $this->assertSame($states, apply_filters('display_post_states', $states, (object) ['ID' => 11, 'post_type' => 'form-template']));
            $this->assertSame($states, apply_filters('display_post_states', $states, (object) ['ID' => 10, 'post_type' => 'form']));
        }

        public function test_theme_provided_form_is_only_excluded_from_the_main_forms_admin_list(): void {
            $provider = new FeatureProvider($this->directory);
            PostTypes::checkout($provider)->makeFrom(Form::class);
            global $wpdb;
            $originalWpdb = $wpdb;
            $wpdb = new class {
                public string $posts = 'wp_posts';
                public function prepare(string $sql, string $value): string {
                    return str_replace('%s', "'" . $value . "'", $sql);
                }
            };

            try {
                $formsScreen = (object) ['base' => 'edit', 'post_type' => 'form'];
                $cases = [
                    [true, true, 'form', $formsScreen, true],
                    [false, true, 'form', $formsScreen, false],
                    [true, false, 'form', $formsScreen, false],
                    [true, true, 'form-template', $formsScreen, false],
                    [true, true, 'form', (object) ['base' => 'post', 'post_type' => 'form'], false],
                    [true, true, 'form', (object) ['base' => 'edit', 'post_type' => 'form-template'], false],
                    [true, true, 'form', null, false],
                ];
                foreach ($cases as [$admin, $main, $postType, $screen, $excluded]) {
                    TaxonomyWordPressState::$admin = $admin;
                    TaxonomyWordPressState::$screen = $screen;
                    $query = $this->getMockBuilder(\WP_Query::class)
                        ->onlyMethods(['is_main_query', 'get'])
                        ->getMock();
                    $query->method('is_main_query')->willReturn($main);
                    $query->method('get')->with('post_type')->willReturn($postType);
                    $where = ' AND wp_posts.post_status = \'publish\'';
                    $this->assertSame(
                        $where . ($excluded ? " AND wp_posts.post_name <> 'f'" : ''),
                        apply_filters('posts_where', $where, $query)
                    );
                }
            } finally {
                $wpdb = $originalWpdb;
            }
        }

        public function test_theme_provided_form_is_labelled_read_only_without_labelling_other_forms(): void {
            $provider = new FeatureProvider($this->directory);
            PostTypes::checkout($provider)->makeFrom(Form::class);
            $states = ['private' => 'Private'];
            $this->assertSame([
                'private' => 'Private',
                'meros_form_host_provider' => 'Provided by theme (read-only)',
            ], apply_filters('display_post_states', $states, (object) ['post_type' => 'form', 'post_name' => 'f']));
            $this->assertSame($states, apply_filters('display_post_states', $states, (object) ['post_type' => 'form', 'post_name' => 'contact']));
            $this->assertSame($states, apply_filters('display_post_states', $states, (object) ['post_type' => 'post', 'post_name' => 'f']));
        }

        public function test_theme_provided_form_cannot_be_edited_or_removed_and_other_permissions_are_preserved(): void {
            $provider = new FeatureProvider($this->directory);
            PostTypes::checkout($provider)->makeFrom(Form::class);
            TaxonomyWordPressState::$posts = [
                1 => (object) ['post_type' => 'form', 'post_name' => 'f'],
                2 => (object) ['post_type' => 'form', 'post_name' => 'contact'],
                3 => (object) ['post_type' => 'form-template', 'post_name' => 'f'],
            ];

            foreach (['edit_post' => 'edit_form', 'delete_post' => 'delete_form', 'edit_form' => 'edit_form', 'delete_form' => 'delete_form'] as $requested => $required) {
                $this->assertSame(['do_not_allow'], apply_filters('map_meta_cap', [$required], $requested, 10, [1]));
                $this->assertSame(['edit_forms', 'extra_requirement'], apply_filters('map_meta_cap', [$required, 'extra_requirement'], $requested, 10, [2]));
                $this->assertSame(['do_not_allow'], apply_filters('map_meta_cap', ['do_not_allow'], $requested, 10, [2]));
            }

            $this->assertSame(['edit_forms'], apply_filters('map_meta_cap', ['edit_forms'], 'edit_post', 10, [3]));
            $this->assertSame(['read_forms'], apply_filters('map_meta_cap', ['read_forms'], 'read_post', 10, [1]));
            $this->assertSame(['edit_forms'], apply_filters('map_meta_cap', ['edit_forms'], 'edit_forms', 10, []));
            $this->assertSame(['do_not_allow'], apply_filters('map_meta_cap', ['edit_form'], 'edit_form', 10, [999]));
        }
    }

    class Genre extends Taxonomy {
        protected function configure(): void {
            $this->handle('genre')->label('Genre')->public()->hierarchical()->showInRest();
        }
    }

    class InferredTaxonomy extends Taxonomy {}

    class Book extends PostType {
        protected function configure(): void {
            $this->taxonomies(['category']);
            $this->taxonomy(function (Taxonomy $taxonomy) {
                $taxonomy->handle('reading-level')->label('Reading Level')->showInRest();
            });
        }
    }

    final class TaxonomyWordPressState {
        public static array $taxonomies = [];
        public static array $postTypes = [];
        public static array $registrations = [];
        public static array $events = [];
        public static bool $failRegistration = false;
        public static array $capabilities = [];
        public static array $posts = [];
        public static array $meta = [];
        public static bool $admin = false;
        public static ?object $screen = null;
    }

    final class TaxonomyRegistrationError {
        public function get_error_message(): string { return 'Registration rejected'; }
    }
}

namespace MM\Meros\App\Content {
    function is_admin(): bool {
        return \MM\Meros\Tests\Unit\TaxonomyWordPressState::$admin;
    }

    function get_current_screen(): ?object {
        return \MM\Meros\Tests\Unit\TaxonomyWordPressState::$screen;
    }

    function get_post(int $id): ?object {
        return \MM\Meros\Tests\Unit\TaxonomyWordPressState::$posts[$id] ?? null;
    }

    function get_post_meta(int $id, string $key, bool $single = false): mixed {
        return \MM\Meros\Tests\Unit\TaxonomyWordPressState::$meta[$id][$key] ?? '';
    }

    function post_type_exists(string $handle): bool {
        return isset(\MM\Meros\Tests\Unit\TaxonomyWordPressState::$postTypes[$handle]);
    }
}

namespace MM\Meros\Contracts\Features\Content\Concerns {
    function current_user_can(string $capability): bool {
        return in_array($capability, \MM\Meros\Tests\Unit\TaxonomyWordPressState::$capabilities, true);
    }
}

namespace MM\Meros\Contracts\Features\Content {
    use MM\Meros\Tests\Unit\TaxonomyRegistrationError;
    use MM\Meros\Tests\Unit\TaxonomyWordPressState;

    function taxonomy_exists(string $handle): bool {
        return isset(TaxonomyWordPressState::$taxonomies[$handle]);
    }

    function post_type_exists(string $handle): bool {
        return isset(TaxonomyWordPressState::$postTypes[$handle]);
    }

    function get_post_types(): array {
        return array_keys(TaxonomyWordPressState::$postTypes);
    }

    function register_post_type(string $handle, array $args): void {
        TaxonomyWordPressState::$events[] = 'post:' . $handle;
        TaxonomyWordPressState::$postTypes[$handle] = $args;
    }

    function register_taxonomy(string $handle, array $postTypes, array $args): object {
        if (TaxonomyWordPressState::$failRegistration) {
            return new TaxonomyRegistrationError();
        }
        TaxonomyWordPressState::$registrations[] = $handle;
        TaxonomyWordPressState::$events[] = 'taxonomy:' . $handle;
        TaxonomyWordPressState::$taxonomies[$handle] = ['postTypes' => $postTypes, 'args' => $args];
        return (object) ['name' => $handle];
    }

    function register_taxonomy_for_object_type(string $handle, string $postType): bool {
        if (!taxonomy_exists($handle) || !post_type_exists($postType)) {
            return false;
        }
        if (!in_array($postType, TaxonomyWordPressState::$taxonomies[$handle]['postTypes'], true)) {
            TaxonomyWordPressState::$taxonomies[$handle]['postTypes'][] = $postType;
        }
        return true;
    }

    function is_wp_error(mixed $result): bool {
        return $result instanceof TaxonomyRegistrationError;
    }
}

namespace {
    if (!class_exists('WP_Query')) {
        class WP_Query {
            public function is_main_query(): bool {
                return false;
            }

            public function get(string $name, mixed $default = ''): mixed {
                return $default;
            }
        }
    }
}
