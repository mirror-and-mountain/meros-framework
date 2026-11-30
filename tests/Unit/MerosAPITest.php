<?php

namespace MM\Meros\Tests\Unit {

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use MM\Meros\Contracts\Features\Content\PostType;
use MM\Meros\Contracts\Features\Content\Concerns\UsesForms;
use MM\Meros\Contracts\Features\Content\Interfaces\FormHost;
use MM\Meros\Contracts\Features\Data\PostMeta;
use MM\Meros\Contracts\Features\Data\PostMetaContainer;
use MM\Meros\Facades\Content\PostTypes;
use MM\Meros\Facades\Data\PostMetaDefinitions;
use MM\Meros\Foundations\Testing\WordPressState;
use MM\Meros\Testing\FeatureProvider;
use MM\Meros\Testing\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Monolog\Handler\TestHandler;
use MM\Meros\App\Middleware\AuthenticateMerosAPI;
use MM\Meros\Support\MerosAPISchemas;
use MM\Meros\Facades\Components\Fields;
use MM\Meros\App\Components\Fields\Text;
use MM\Meros\App\Components\Fields\TextArea;
use MM\Meros\App\Components\Fields\Repeater;
use Illuminate\Routing\RouteCollection;
use MM\Meros\Contracts\Features\Automation\FlowAction;
use MM\Meros\Contracts\Features\Automation\FlowActionResponse;
use MM\Meros\Facades\Automation\FlowActions;
use MM\Meros\Support\FormActionsRunner;
use MM\Meros\Support\MerosAPITemplateStructure;

final class MerosAPITest extends TestCase {
    public static array $meta = [];
    private ?ConnectionResolverInterface $originalResolver;
    private FeatureProvider $provider;
    private PostType $book;
    private PostMetaContainer $container;

    /**
     * Configures isolated post data and API routes.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->app['config']->set('app.debug', true);
        $this->originalResolver = Model::getConnectionResolver();

        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'wp_']);
        $capsule->bootEloquent();

        $db = $capsule->getConnection();
        $db->statement('CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT, post_title TEXT)');

        foreach (['post_content', 'post_excerpt', 'post_name'] as $column) {
            $db->statement("ALTER TABLE wp_posts ADD COLUMN {$column} TEXT DEFAULT ''");
        }

        $db->statement('ALTER TABLE wp_posts ADD COLUMN post_parent INTEGER DEFAULT 0');
        $db->statement('ALTER TABLE wp_posts ADD COLUMN menu_order INTEGER DEFAULT 0');
        $db->statement('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $db->statement('CREATE TABLE wp_terms (term_id INTEGER PRIMARY KEY, name TEXT, slug TEXT, term_group INTEGER)');
        $db->statement('CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT, description TEXT, parent INTEGER, count INTEGER)');
        $db->statement('CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER, term_order INTEGER)');

        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $collate = 'utf8mb4_unicode_ci';

            /**
             * Executes transactions on the isolated WordPress database connection.
             *
             * @param string $sql The transaction statement.
             * @return int
             */
            public function query(string $sql): int {
                $db = Model::getConnectionResolver()->connection();

                match ($sql) {
                    'START TRANSACTION' => $db->beginTransaction(),
                    'COMMIT' => $db->commit(),
                    'ROLLBACK' => $db->rollBack(),
                };

                return 1;
            }
        };

        APIWriteState::$failMeta = false;
        $db->table('posts')->insert([
            ['ID' => 1, 'post_type' => 'book', 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'One'],
            ['ID' => 2, 'post_type' => 'book', 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'Two'],
            ['ID' => 3, 'post_type' => 'book', 'post_status' => 'draft', 'post_password' => '', 'post_title' => 'Draft'],
            ['ID' => 4, 'post_type' => 'book', 'post_status' => 'publish', 'post_password' => 'locked', 'post_title' => 'Locked'],
            ['ID' => 5, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'Page'],
        ]);

        $db->table('postmeta')->insert([
            'post_id' => 1, 'meta_key' => '_undeclared_secret', 'meta_value' => 'private',
        ]);

        self::$meta = [
            1 => ['visible' => 'first', 'hidden' => 'secret-one'],
            2 => ['visible' => 'second', 'hidden' => 'secret-two'],
        ];

        $this->provider = new FeatureProvider($this->directory);
        $this->book = PostTypes::checkout($this->provider)->make(['handle' => 'book']);
        PostTypes::checkout($this->provider)->make(['handle' => 'page']);

        $this->container = $this->book->meta(function (PostMetaContainer $container): void {
            $container->name('book_data');
            $container->add('string', fn (PostMeta $item) => $item->name('visible'));
            $container->add('string', fn (PostMeta $item) => $item->name('hidden')->showInMerosRest(false));
        });

        WordPressState::$options['meros_theme_settings'] = [
            'meros_api_keys' => ['reader' => Crypt::encryptString('test-key')],
            'meros_api_keys_configuration' => [
                ['meros_api_key_label' => 'reader', 'meros_api_key_scopes' => ['read_book']],
            ],
        ];

        Route::getRoutes()->refreshNameLookups();
        $apiRequest = Request::create('/meros-api/posts/book', 'GET');
        $apiRequest->headers->set('Accept', 'application/json');
        $this->app->instance('request', $apiRequest);
        require __DIR__ . '/../../src/routes/meros-api.php';
    }

    /**
     * Restores the model connection resolver.
     *
     * @return void
     */
    protected function tearDown(): void {
        if ($this->originalResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->originalResolver);
        }

        parent::tearDown();
    }

    /**
     * Requests must authenticate with a valid bearer key and the matching read scope.
     *
     * @return void
     */
    public function test_authentication_and_scopes_are_enforced(): void {
        $missing = $this->request('/meros-api/posts/book');
        self::assertSame(401, $missing->getStatusCode());
        self::assertSame('Bearer', $missing->headers->get('WWW-Authenticate'));
        self::assertSame('noindex, nofollow, noarchive', $missing->headers->get('X-Robots-Tag'));
        self::assertSame(401, $this->request('/meros-api/posts/book', 'wrong')->getStatusCode());
        self::assertSame(403, $this->request('/meros-api/posts/page', 'test-key')->getStatusCode());
        self::assertSame(403, $this->request('/meros-api/posts/5', 'test-key')->getStatusCode());
        self::assertSame(404, $this->request('/meros-api/posts/unknown', 'test-key')->getStatusCode());
    }

    /**
     * Post type exclusions override scopes already held by a key.
     *
     * @return void
     */
    public function test_hidden_post_types_cannot_be_read_even_with_existing_scopes(): void {
        $this->book->showInMerosRest(false);
        self::assertSame(404, $this->request('/meros-api/posts/book', 'test-key')->getStatusCode());
        self::assertSame(404, $this->request('/meros-api/posts/1', 'test-key')->getStatusCode());
        $this->allowWrites('book');
        self::assertSame(404, $this->request('/meros-api/posts/book', 'test-key', 'POST', '{"post_title":"Hidden"}')->getStatusCode());
        self::assertSame(404, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"post_title":"Hidden"}')->getStatusCode());
    }

    /**
     * Creation defaults to draft and partial updates preserve omitted and hidden values.
     *
     * @return void
     */
    public function test_write_scope_creates_drafts_and_updates_exposed_metadata(): void {
        self::assertSame(403, $this->request('/meros-api/posts/book', 'test-key', 'POST', '{"post_title":"New"}')->getStatusCode());
        $this->allowWrites('book');
        $created = $this->request('/meros-api/posts/book', 'test-key', 'POST', '{"post_title":"New","visible":"A"}');
        self::assertSame(201, $created->getStatusCode(), $created->getContent());
        $data = json_decode($created->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('draft', $data['post_status']);
        self::assertSame('A', $data['visible']);
        $id = $data['ID'];
        $updated = $this->request('/meros-api/posts/' . $id, 'test-key', 'POST', '{"post_excerpt":"Edited","visible":"B"}');
        self::assertSame(200, $updated->getStatusCode(), $updated->getContent());
        $data = json_decode($updated->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('New', $data['post_title']);
        self::assertSame('B', $data['visible']);
        self::assertSame('Edited', $data['post_excerpt']);
        self::assertSame(403, $this->request('/meros-api/posts/book', 'test-key')->getStatusCode());
        $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"visible":"changed"}');
        $stored = \MM\Meros\Support\get_post_meta(1, '_meros_book_data', true);
        self::assertSame('secret-one', $stored['hidden']);
    }

    /**
     * Invalid payloads and metadata failures do not partially mutate posts.
     *
     * @return void
     */
    public function test_write_validation_and_database_failures_preserve_existing_posts(): void {
        $this->allowWrites('book');
        foreach (['{"visible":23}', '{"hidden":"leak"}', '{"ID":9}', '{"post_type":"page"}', '{"post_status":"trash"}', '{"taxonomies":{"unknown":[1]}}'] as $body) {
            self::assertSame(422, $this->request('/meros-api/posts/1', 'test-key', 'POST', $body)->getStatusCode(), $body);
        }
        self::assertSame(400, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{broken')->getStatusCode());
        self::assertSame(400, $this->request('/meros-api/posts/1', 'test-key', 'POST', '[]')->getStatusCode());
        APIWriteState::$failMeta = true;
        $failed = $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"post_title":"Rolled back","visible":"new"}');
        self::assertSame(500, $failed->getStatusCode());
        self::assertSame('One', \MM\Meros\App\Models\Post::find(1)->post_title);
    }

    /**
     * Only existing terms in associated taxonomies can be assigned, replaced or cleared.
     *
     * @return void
     */
    public function test_taxonomy_assignments_validate_membership_and_replace_term_lists(): void {
        $this->allowWrites('book');
        $this->book->taxonomies(['genre']);
        $db = Model::getConnectionResolver()->connection();
        $db->table('terms')->insert(['term_id' => 10, 'name' => 'Fiction', 'slug' => 'fiction', 'term_group' => 0]);
        $db->table('term_taxonomy')->insert(['term_taxonomy_id' => 20, 'term_id' => 10, 'taxonomy' => 'genre', 'description' => '', 'parent' => 0, 'count' => 0]);
        $response = $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"taxonomies":{"genre":[10]}}');
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Fiction', $data['taxonomies']['genre'][0]['name']);
        self::assertSame(422, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"post_title":"Invalid","taxonomies":{"genre":[999]}}')->getStatusCode());
        self::assertSame('One', \MM\Meros\App\Models\Post::find(1)->post_title);
        self::assertSame(200, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"taxonomies":{"genre":[]}}')->getStatusCode());
        self::assertSame(0, $db->table('term_relationships')->count());
    }

    /**
     * Schemas are cached on first write and regeneration includes changed definitions.
     *
     * @return void
     */
    public function test_schema_cache_regeneration_and_current_visibility(): void {
        $this->allowWrites('book');
        $schemas = app(MerosAPISchemas::class);
        self::assertFileDoesNotExist($schemas->path($this->book));
        $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"visible":"changed"}');
        self::assertFileExists($schemas->path($this->book));
        $this->container->add('integer', fn (PostMeta $item) => $item->name('count'));
        self::assertSame(422, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"count":3}')->getStatusCode());
        $schemas->publish($this->book);
        self::assertSame(200, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"count":3}')->getStatusCode());
        $this->container->getItems(true)->first(fn (PostMeta $item) => $item->getName() === 'visible')->showInMerosRest(false);
        self::assertSame(422, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"visible":"hidden after cache"}')->getStatusCode());
    }

    /**
     * Metadata repeater schemas include every column and enforce required row values.
     *
     * @return void
     */
    public function test_metadata_repeater_values_are_validated_recursively(): void {
        Fields::checkout($this->provider)->register(Text::class, 'text');
        Fields::checkout($this->provider)->register(Repeater::class, 'repeater');
        $this->container->add('array', function (PostMeta $item): void {
            $item->name('contacts')->of('object');
            $item->field(Repeater::class, function (Repeater $field): void {
                $field->field('text', ['name' => 'email', 'required' => true]);
            });
        });
        $this->allowWrites('book');
        self::assertSame(422, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"contacts":[{}]}')->getStatusCode());
        self::assertSame(422, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"contacts":[{"email":42}]}')->getStatusCode());
        $response = $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"contacts":[{"email":"test@example.test"}]}');
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame(200, $this->request('/meros-api/posts/1', 'test-key', 'POST', '{"contacts":[]}')->getStatusCode());
        self::assertSame([], \MM\Meros\Support\get_post_meta(1, '_meros_book_data', true)['contacts']);
    }

    /**
     * Recursive component schemas validate field types and persist normalized form data.
     *
     * @return void
     */
    public function test_form_writes_validate_nested_fields_and_save_settings_and_actions(): void {
        $host = PostTypes::checkout($this->provider)->makeFrom(APIFormHost::class);
        Fields::checkout($this->provider)->register(Text::class, 'text');
        Fields::checkout($this->provider)->register(Repeater::class, 'repeater');
        $host->meta(function (PostMetaContainer $container): void {
            $container->name('form_host_settings');
            $container->add('string', fn (PostMeta $item) => $item->name('submit_button_text'));
            $container->add('string', fn (PostMeta $item) => $item->name('success_message')->default('Default success'));
            $container->add('string', fn (PostMeta $item) => $item->name('hidden_setting')->showInMerosRest(false));
        });
        $host->meta(function (PostMetaContainer $container): void {
            $container->name('form_actions');
            $container->add('array', fn (PostMeta $item) => $item->name('form_actions'));
        });
        $this->allowWrites('api-form-host');
        $payload = '{"post_title":"API Form","form_settings":{"submit_button_text":"Send","success_message":"Initial success"},"form_actions":[{"action":"send-email","action_label":"Notify"}],"form_structure":{"rows":[{"fields":[{"type":"text","name":"message","label":"Message"}]}]}}';
        $response = $this->request('/meros-api/posts/api-form-host', 'test-key', 'POST', $payload);
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Send', $body['form_settings']['submit_button_text']);
        self::assertSame('Initial success', $body['form_settings']['success_message']);
        self::assertSame('message', $body['form_structure']['rows'][0]['fields'][0]['name']);
        self::assertSame('Notify', $body['form_actions'][0]['action_label']);
        $storedSettings = \MM\Meros\Support\get_post_meta($body['ID'], '_meros_form_host_settings', true);
        $storedSettings['hidden_setting'] = 'Preserved hidden value';
        Model::getConnectionResolver()->connection()->table('postmeta')
            ->where('post_id', $body['ID'])->where('meta_key', '_meros_form_host_settings')
            ->update(['meta_value' => serialize($storedSettings)]);
        $replaced = $this->request('/meros-api/posts/' . $body['ID'], 'test-key', 'POST', '{"form_settings":{"submit_button_text":"Send again"}}');
        self::assertSame(200, $replaced->getStatusCode(), $replaced->getContent());
        $replacement = json_decode($replaced->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Send again', $replacement['form_settings']['submit_button_text']);
        self::assertSame('Default success', $replacement['form_settings']['success_message']);
        self::assertArrayNotHasKey('hidden_setting', $replacement['form_settings']);
        self::assertSame('Preserved hidden value', \MM\Meros\Support\get_post_meta($body['ID'], '_meros_form_host_settings', true)['hidden_setting']);
        $roundTrip = json_encode(['form_structure' => $body['form_structure']], JSON_THROW_ON_ERROR);
        $updated = $this->request('/meros-api/posts/' . $body['ID'], 'test-key', 'POST', $roundTrip);
        self::assertSame(200, $updated->getStatusCode(), $updated->getContent());
        self::assertSame($replacement['form_settings'], json_decode($updated->getContent(), true, 512, JSON_THROW_ON_ERROR)['form_settings']);
        $invalid = '{"form_structure":{"rows":[{"fields":[{"type":"unknown","name":"bad"}]}]}}';
        self::assertSame(422, $this->request('/meros-api/posts/' . $body['ID'], 'test-key', 'POST', $invalid)->getStatusCode());
        $schema = $host->getSchema();
        self::assertArrayHasKey('field-text', $schema['$defs']);
        self::assertArrayHasKey('field-repeater', $schema['$defs']);
    }

    /**
     * Direct fields use the component's automatic row layout on forms and groups.
     *
     * @return void
     */
    public function test_form_writes_build_automatic_rows_for_direct_fields(): void {
        Fields::checkout($this->provider)->register(Text::class, 'text');
        Fields::checkout($this->provider)->register(TextArea::class, 'textarea');
        Fields::checkout($this->provider)->register(APITwoPositionField::class, 'api-two-position');

        $host = PostTypes::checkout($this->provider)->makeFrom(APIFormHost::class);
        $this->allowWrites($host->getHandle());

        $fields = [
            ['type' => 'text', 'name' => 'one', 'label' => 'First'],
            ['type' => 'api-two-position', 'name' => 'two'],
            ['type' => 'textarea', 'name' => 'wide'],
            ['type' => 'text', 'name' => 'last'],
        ];

        $payload = ['post_title' => 'Smart rows', 'form_structure' => ['fields' => $fields]];
        $response = $this->request('/meros-api/posts/' . $host->getHandle(), 'test-key', 'POST', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame(201, $response->getStatusCode(), $response->getContent());

        $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $rows = $body['form_structure']['rows'];

        self::assertSame([['one', 'two'], ['wide'], ['last']], array_map(fn ($row) => array_column($row['fields'], 'name'), $rows));
        self::assertSame('First', $rows[0]['fields'][0]['label']);

        $payload = ['form_structure' => ['rows' => [['childGroup' => ['name' => 'details', 'title' => 'Details', 'fields' => $fields]]]]];
        $response = $this->request('/meros-api/posts/' . $body['ID'], 'test-key', 'POST', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame(200, $response->getStatusCode(), $response->getContent());

        $rows = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['form_structure']['rows'][0]['childGroup']['rows'];
        self::assertSame([['one', 'two'], ['wide'], ['last']], array_map(fn ($row) => array_column($row['fields'], 'name'), $rows));
        self::assertSame('First', $rows[0]['fields'][0]['label']);

        foreach ([
            ['form_structure' => ['rows' => [], 'fields' => []]],
            ['form_structure' => ['rows' => [['childGroup' => ['name' => 'details', 'rows' => [], 'fields' => []]]]]],
            ['form_structure' => ['fields' => [['type' => 'unknown', 'name' => 'invalid']]]],
            ['form_structure' => []],
        ] as $invalid) {
            $response = $this->request('/meros-api/posts/' . $body['ID'], 'test-key', 'POST', json_encode($invalid, JSON_THROW_ON_ERROR));
            self::assertSame(422, $response->getStatusCode(), $response->getContent());
        }

        $empty = $this->request('/meros-api/posts/' . $body['ID'], 'test-key', 'POST', '{"form_structure":{"fields":[]}}');
        self::assertSame(200, $empty->getStatusCode(), $empty->getContent());

        $emptyRows = json_decode($empty->getContent(), true, 512, JSON_THROW_ON_ERROR)['form_structure']['rows'];
        self::assertSame([], array_merge(...array_column($emptyRows, 'fields')));
    }

    /**
     * Direct template patches account for fields already occupying a row.
     *
     * @return void
     */
    public function test_smart_template_additions_respect_existing_row_capacity(): void {
        Fields::checkout($this->provider)->register(Text::class, 'text');
        Fields::checkout($this->provider)->register(APITwoPositionField::class, 'api-two-position');

        $host = PostTypes::checkout($this->provider)->makeFrom(APIMultipleTemplateHost::class);
        $this->allowWrites($host->getHandle());

        $payload = ['form_template' => 'restricted', 'post_title' => 'Smart template', 'form_structure' => ['fields' => [
            ['type' => 'text', 'name' => 'template_field'],
            ['type' => 'text', 'name' => 'second'],
        ]]];

        $created = $this->request('/meros-api/posts/' . $host->getHandle(), 'test-key', 'POST', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame(201, $created->getStatusCode(), $created->getContent());
        $id = json_decode($created->getContent(), true, 512, JSON_THROW_ON_ERROR)['ID'];

        $payload = ['form_structure' => ['fields' => [
            ['type' => 'text', 'name' => 'template_field'],
            ['type' => 'api-two-position', 'name' => 'wide'],
        ]]];

        $updated = $this->request('/meros-api/posts/' . $id, 'test-key', 'POST', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame(200, $updated->getStatusCode(), $updated->getContent());

        $rows = json_decode($updated->getContent(), true, 512, JSON_THROW_ON_ERROR)['form_structure']['rows'];
        self::assertSame([['template_field', 'second'], ['wide']], array_map(fn ($row) => array_column($row['fields'], 'name'), $rows));
    }

    /**
     * Creates from a selected template and enforces its component and setting locks.
     *
     * @return void
     */
    public function test_template_selection_merges_additions_and_enforces_locks(): void {
        Fields::checkout($this->provider)->register(Text::class, 'text');
        Fields::checkout($this->provider)->register(APITwoPositionField::class, 'api-two-position');

        $host = PostTypes::checkout($this->provider)->makeFrom(APIMultipleTemplateHost::class);

        $host->meta(function (PostMetaContainer $container): void {
            $container->name('form_host_settings');
            $container->add('string', fn (PostMeta $item) => $item->name('submit_button_text'));
            $container->add('string', fn (PostMeta $item) => $item->name('form_template'));
            $container->add('integer', fn (PostMeta $item) => $item->name('form_template_id'));
        });

        $host->meta(function (PostMetaContainer $container): void {
            $container->name('form_actions');
            $container->add('array', fn (PostMeta $item) => $item->name('form_actions'));
        });

        $this->allowWrites($host->getHandle());
        self::assertArrayHasKey('form_template', $host->getSchema()['properties']);

        $request = [
            'post_title' => 'Custom title',
            'form_template' => 'restricted',
            'form_structure' => ['fields' => [['type' => 'text', 'name' => 'additional', 'label' => 'Additional']]],
        ];

        $response = $this->request('/meros-api/posts/' . $host->getHandle(), 'test-key', 'POST', json_encode($request, JSON_THROW_ON_ERROR));
        self::assertSame(201, $response->getStatusCode(), $response->getContent());

        $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $postId = $body['ID'];
        self::assertSame('restricted', $host->getSelectedFormTemplateKey($postId));
        self::assertSame(['template_field', 'additional'], array_column(array_merge(...array_column($body['form_structure']['rows'], 'fields')), 'name'));
        self::assertSame('Original label', $body['form_structure']['rows'][0]['fields'][0]['label']);
        self::assertSame('inherited', $body['form_actions'][0]['action']);

        $replaceLocked = ['form_structure' => ['fields' => [['type' => 'text', 'name' => 'template_field', 'label' => 'Changed']]]];
        self::assertSame(422, $this->request('/meros-api/posts/' . $postId, 'test-key', 'POST', json_encode($replaceLocked, JSON_THROW_ON_ERROR))->getStatusCode());
        self::assertSame(422, $this->request('/meros-api/posts/' . $postId, 'test-key', 'POST', '{"form_actions":[]}')->getStatusCode());
        self::assertSame(422, $this->request('/meros-api/posts/' . $postId, 'test-key', 'POST', '{"form_settings":{"submit_button_text":"Override"}}')->getStatusCode());
        self::assertSame(422, $this->request('/meros-api/posts/' . $postId, 'test-key', 'POST', '{"form_template":"restricted"}')->getStatusCode());
        self::assertSame(422, $this->request('/meros-api/posts/' . $postId, 'test-key', 'POST', '{"form_settings":{"form_template":"no-additions"}}')->getStatusCode());
        self::assertSame(422, $this->request('/meros-api/posts/' . $postId, 'test-key', 'POST', '{"form_settings":{"form_template_id":42}}')->getStatusCode());

        $addition = ['form_structure' => ['rows' => [['fields' => [['type' => 'text', 'name' => 'later', 'label' => 'Later']]]]]];
        $updated = $this->request('/meros-api/posts/' . $postId, 'test-key', 'POST', json_encode($addition, JSON_THROW_ON_ERROR));
        self::assertSame(200, $updated->getStatusCode(), $updated->getContent());
        $fields = array_merge(...array_column(json_decode($updated->getContent(), true, 512, JSON_THROW_ON_ERROR)['form_structure']['rows'], 'fields'));
        self::assertSame(['template_field', 'additional', 'later'], array_column($fields, 'name'));
        self::assertSame('Original label', $fields[0]['label']);

        $group = ['form_structure' => ['rows' => [['childGroup' => ['name' => 'details', 'fields' => [
            ['type' => 'text', 'name' => 'one'],
            ['type' => 'text', 'name' => 'two'],
            ['type' => 'text', 'name' => 'three'],
            ['type' => 'text', 'name' => 'four'],
        ]]]]]];
        $updated = $this->request('/meros-api/posts/' . $postId, 'test-key', 'POST', json_encode($group, JSON_THROW_ON_ERROR));
        self::assertSame(200, $updated->getStatusCode(), $updated->getContent());
        $rows = json_decode($updated->getContent(), true, 512, JSON_THROW_ON_ERROR)['form_structure']['rows'];
        $groupRows = end($rows)['childGroup']['rows'];
        self::assertSame([['one', 'two', 'three'], ['four']], array_map(fn ($row) => array_column($row['fields'], 'name'), $groupRows));
        $group['form_structure']['rows'][0]['childGroup']['fields'] = [
            ['type' => 'text', 'name' => 'one'],
            ['type' => 'api-two-position', 'name' => 'wide'],
        ];
        $updated = $this->request('/meros-api/posts/' . $postId, 'test-key', 'POST', json_encode($group, JSON_THROW_ON_ERROR));
        self::assertSame(200, $updated->getStatusCode(), $updated->getContent());
        $rows = json_decode($updated->getContent(), true, 512, JSON_THROW_ON_ERROR)['form_structure']['rows'];
        $groupRows = end($rows)['childGroup']['rows'];
        self::assertSame([['one', 'two', 'three'], ['four'], ['wide']], array_map(fn ($row) => array_column($row['fields'], 'name'), $groupRows));

        $count = \MM\Meros\App\Models\Post::count();
        $request['form_template'] = 'missing';
        self::assertSame(422, $this->request('/meros-api/posts/' . $host->getHandle(), 'test-key', 'POST', json_encode($request, JSON_THROW_ON_ERROR))->getStatusCode());
        $request['form_template'] = 'no-additions';
        self::assertSame(422, $this->request('/meros-api/posts/' . $host->getHandle(), 'test-key', 'POST', json_encode($request, JSON_THROW_ON_ERROR))->getStatusCode());
        $request = ['form_template' => 'no-additions', 'post_title' => 'Forbidden title'];
        self::assertSame(422, $this->request('/meros-api/posts/' . $host->getHandle(), 'test-key', 'POST', json_encode($request, JSON_THROW_ON_ERROR))->getStatusCode());
        self::assertSame($count, \MM\Meros\App\Models\Post::count());
        $response = $this->request('/meros-api/posts/' . $host->getHandle(), 'test-key', 'POST', '{"form_template":"no-additions"}');
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($host->getFormTemplateTitle($body['ID']), $body['post_title']);
        self::assertSame(422, $this->request('/meros-api/posts/' . $body['ID'], 'test-key', 'POST', '{"post_title":"Forbidden title"}')->getStatusCode());
        $edit = ['form_structure' => ['rows' => [['fields' => [['type' => 'text', 'name' => 'template_field', 'label' => 'Permitted edit']]]]]];
        $edited = $this->request('/meros-api/posts/' . $body['ID'], 'test-key', 'POST', json_encode($edit, JSON_THROW_ON_ERROR));
        self::assertSame(200, $edited->getStatusCode(), $edited->getContent());
        self::assertSame('Permitted edit', json_decode($edited->getContent(), true, 512, JSON_THROW_ON_ERROR)['form_structure']['rows'][0]['fields'][0]['label']);
    }

    /**
     * Single declared templates are applied and inherited actions are copied automatically.
     *
     * @return void
     */
    public function test_single_template_is_applied_without_a_selector(): void {
        Fields::checkout($this->provider)->register(Text::class, 'text');
        $host = PostTypes::checkout($this->provider)->makeFrom(APIPayloadTemplateHost::class);
        $host->meta(function (PostMetaContainer $container): void {
            $container->name('form_actions');
            $container->add('array', fn (PostMeta $item) => $item->name('form_actions'));
        });
        $this->allowWrites($host->getHandle());
        $response = $this->request('/meros-api/posts/' . $host->getHandle(), 'test-key', 'POST', '{"post_title":"Automatic template"}');
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('inherited', $host->getSelectedFormTemplateKey($body['ID']));
        self::assertSame('Template message', $body['form_actions'][0]['message_value']);
        self::assertArrayHasKey('form_structure', $body);
    }

    /**
     * Nested group merges preserve positions and honor global and per-component locks.
     *
     * @return void
     */
    public function test_template_structure_merges_nested_components_without_bypassing_locks(): void {
        $rows = [['childGroup' => [
            'name' => 'details', 'title' => 'Details', '__properties_locked_by_template' => true,
            'rows' => [['fields' => [
                ['name' => 'locked', 'type' => 'text', 'label' => 'Keep', '__properties_locked_by_template' => true],
                ['name' => 'editable', 'type' => 'text', 'label' => 'Before'],
            ]]],
        ]]];
        $patch = [['childGroup' => [
            'name' => 'details',
            'rows' => [['fields' => [
                ['name' => 'editable', 'type' => 'text', 'label' => 'After'],
                ['name' => 'new', 'type' => 'text', 'label' => 'New'],
            ]]],
        ]]];
        $merged = (new MerosAPITemplateStructure($rows, $rows, ['allow_add_components' => true]))->merge($rows, $patch);
        $fields = $merged[0]['childGroup']['rows'][0]['fields'];
        self::assertSame(['locked', 'editable', 'new'], array_column($fields, 'name'));
        self::assertSame('After', $fields[1]['label']);
        self::assertSame('Details', $merged[0]['childGroup']['title']);

        foreach ([
            [['childGroup' => ['name' => 'details', 'title' => 'Changed', 'rows' => []]]],
            [['childGroup' => ['name' => 'details', 'rows' => [['fields' => [['name' => 'locked', 'type' => 'text', 'label' => 'Changed']]]]]]],
            [['childGroup' => ['name' => 'details', 'rows' => [['fields' => [['name' => 'locked', 'type' => 'text', '__properties_locked_by_template' => false]]]]]]],
            [['fields' => [['name' => 'locked', 'type' => 'text']]]],
        ] as $invalid) {
            try {
                (new MerosAPITemplateStructure($rows, $rows, []))->merge($rows, $invalid);
                self::fail('A locked or moved component was accepted.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                self::assertArrayHasKey('form_structure', $exception->errors());
            }

        }
        try {
            (new MerosAPITemplateStructure($rows, $rows, ['allow_add_components' => false]))->merge($rows, $patch);
            self::fail('An addition was accepted when additions are disabled.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('form_structure', $exception->errors());
        }

        $nested = [['fields' => [['name' => 'outer', 'type' => 'repeater', 'fields' => [
            ['name' => 'inner', 'type' => 'repeater', 'fields' => [
                ['name' => 'locked', 'type' => 'text', 'label' => 'Keep', '__properties_locked_by_template' => true],
                ['name' => 'editable', 'type' => 'text', 'label' => 'Before'],
            ]],
        ]]]]];
        $nestedPatch = [['fields' => [['name' => 'outer', 'type' => 'repeater', 'fields' => [
            ['name' => 'inner', 'type' => 'repeater', 'fields' => [
                ['name' => 'editable', 'type' => 'text', 'label' => 'After'],
            ]],
        ]]]]];
        $merged = (new MerosAPITemplateStructure($nested, $nested, ['allow_add_components' => false]))->merge($nested, $nestedPatch);
        $columns = $merged[0]['fields'][0]['fields'][0]['fields'];
        self::assertSame(['locked', 'editable'], array_column($columns, 'name'));
        self::assertSame('After', $columns[1]['label']);

        $nestedPatch[0]['fields'][0]['fields'][0]['fields'][] = ['name' => 'new', 'type' => 'text'];
        try {
            (new MerosAPITemplateStructure($nested, $nested, ['allow_add_components' => false]))->merge($nested, $nestedPatch);
            self::fail('A nested repeater column was added while additions are disabled.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('form_structure', $exception->errors());
        }
        $nestedPatch[0]['fields'][0]['fields'][0]['fields'] = [['name' => 'locked', 'type' => 'text', 'label' => 'Changed']];
        try {
            (new MerosAPITemplateStructure($nested, $nested, []))->merge($nested, $nestedPatch);
            self::fail('A locked nested repeater column was changed.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('form_structure', $exception->errors());
        }

        $repeater = [['fields' => [['name' => 'contacts', 'type' => 'repeater', 'fields' => [
            ['name' => 'email', 'type' => 'text', 'label' => 'Email'],
        ]]]]];
        $columnPatch = [['fields' => [['name' => 'contacts', 'type' => 'repeater', 'fields' => [
            ['name' => 'email', 'type' => 'text', 'label' => 'Updated'],
            ['name' => 'phone', 'type' => 'text', 'label' => 'Phone'],
        ]]]]];
        $merged = (new MerosAPITemplateStructure($repeater, $repeater, []))->merge($repeater, $columnPatch);
        self::assertSame(['email', 'phone'], array_column($merged[0]['fields'][0]['fields'], 'name'));
        try {
            (new MerosAPITemplateStructure($repeater, $repeater, ['allow_add_components' => false]))->merge($repeater, $columnPatch);
            self::fail('A repeater column was added while additions are disabled.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('form_structure', $exception->errors());
        }
    }

    /**
     * Template and post actions execute after their editor payloads are normalized.
     *
     * @return void
     */
    public function test_template_and_post_action_payloads_survive_storage_and_inspection(): void {
        $host = PostTypes::checkout($this->provider)->makeFrom(APIPayloadTemplateHost::class);
        Fields::checkout($this->provider)->register(Text::class, 'text');
        FlowActions::checkout($this->provider)->register(APIPayloadAction::class, 'api_payload_action');
        $host->meta(function (PostMetaContainer $container): void {
            $container->name('form_actions');
            $container->add('array', fn (PostMeta $item) => $item->name('form_actions'));
        });
        $actions = $host->getFormTemplateActions();
        $actions[] = [
            'action' => 'api_payload_action',
            'action_unique_id' => 'additional',
            'message_value' => 'Post message',
        ];
        $actions[] = [
            'action' => 'api_payload_action',
            'action_unique_id' => 'failure_only',
            'message_value' => 'Must be skipped',
            'run_when' => 'failure',
        ];
        $this->allowWrites($host->getHandle());
        $response = $this->request('/meros-api/posts/' . $host->getHandle(), 'test-key', 'POST', json_encode([
            'post_title' => 'Mixed action form',
            'form_actions' => $actions,
        ], JSON_THROW_ON_ERROR));
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        $postId = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['ID'];
        $normalized = $host->getFormActions($postId, true);
        self::assertArrayNotHasKey('__form_data', $normalized[0]);
        self::assertArrayNotHasKey('__form_data', $normalized[1]);
        APIPayloadAction::$inputs = [];
        $runner = new FormActionsRunner($postId, 999, $normalized, []);
        self::assertTrue($runner->run(), $runner->getLastError());
        self::assertSame([['message' => 'Template message'], ['message' => 'Post message']], APIPayloadAction::$inputs);
        self::assertSame(['success', 'success', 'skipped'], array_column($runner->getCompletedActions(), 'status'));

        APIPayloadAction::$inputs = [];
        $stored = $host->getFormActionsStorageValue($normalized, $postId)['form_actions'];
        $legacy = new FormActionsRunner($postId, 999, $stored, []);
        self::assertTrue($legacy->run(), $legacy->getLastError());
        self::assertSame([['message' => 'Template message'], ['message' => 'Post message']], APIPayloadAction::$inputs);

        APIPayloadAction::$inputs = [];
        $malformed = new FormActionsRunner($postId, 999, [[
            'action' => 'api_payload_action',
            'action_unique_id' => 'invalid',
            '__form_data' => false,
            'message_value' => 'Must not override an invalid editor payload',
        ]], []);
        self::assertFalse($malformed->run());
        self::assertStringContainsString('Invalid configuration for action', $malformed->getLastError());
        self::assertSame([], APIPayloadAction::$inputs);
    }

    /**
     * A write scope does not override a template's locked actions.
     *
     * @return void
     */
    public function test_template_action_locks_are_enforced_on_writes(): void {
        $host = PostTypes::checkout($this->provider)->makeFrom(APILockedFormHost::class);
        $host->meta(function (PostMetaContainer $container): void {
            $container->name('form_actions');
            $container->add('array', fn (PostMeta $item) => $item->name('form_actions'));
        });
        $this->allowWrites($host->getHandle());
        $response = $this->request('/meros-api/posts/api-locked-form-host', 'test-key', 'POST', '{"post_title":"Locked","form_actions":[]}');
        self::assertSame(422, $response->getStatusCode(), $response->getContent());
        self::assertSame(5, \MM\Meros\App\Models\Post::count());
    }

    /**
     * HTML navigation does not claim the API routes, leaving WordPress to render its 404.
     *
     * @return void
     */
    public function test_browser_navigation_defers_to_wordpress(): void {
        $this->app['router']->setRoutes(new RouteCollection());
        $request = Request::create('/meros-api/posts/1', 'GET');
        $request->headers->set('Accept', 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8');
        $this->app->instance('request', $request);
        require __DIR__ . '/../../src/routes/meros-api.php';
        self::assertCount(0, $this->app['router']->getRoutes());
    }

    /**
     * Write permissions do not authorize reads, and damaged key storage fails closed.
     *
     * @return void
     */
    public function test_write_only_and_invalid_key_storage_fail_closed(): void {
        WordPressState::$options['meros_theme_settings']['meros_api_keys_configuration'][0]['meros_api_key_scopes'] = ['write_book'];
        self::assertSame(403, $this->request('/meros-api/posts/book', 'test-key')->getStatusCode());

        unset(WordPressState::$options['meros_theme_settings']['meros_api_keys_configuration'][0]['meros_api_key_scopes']);
        self::assertSame(403, $this->request('/meros-api/posts/book', 'test-key')->getStatusCode());
        WordPressState::$options['meros_theme_settings']['meros_api_keys_configuration'][0]['meros_api_key_scopes'] = 'read_book';
        self::assertSame(500, $this->request('/meros-api/posts/book', 'test-key')->getStatusCode());

        WordPressState::$options['meros_theme_settings']['meros_api_keys']['reader'] = 'plaintext';
        self::assertSame(500, $this->request('/meros-api/posts/book', 'test-key')->getStatusCode());
        $otherEncrypter = new \Illuminate\Encryption\Encrypter(str_repeat('x', 32), 'AES-256-CBC');
        WordPressState::$options['meros_theme_settings']['meros_api_keys']['reader'] = $otherEncrypter->encryptString('test-key');
        self::assertSame(500, $this->request('/meros-api/posts/book', 'test-key')->getStatusCode());
    }

    /**
     * Each configured key receives only its own scopes.
     *
     * @return void
     */
    public function test_multiple_keys_have_independent_scopes(): void {
        WordPressState::$options['meros_theme_settings']['meros_api_keys']['writer'] = Crypt::encryptString('writer-key');
        WordPressState::$options['meros_theme_settings']['meros_api_keys_configuration'][] = [
            'meros_api_key_label' => 'writer', 'meros_api_key_scopes' => ['write_book'],
        ];
        self::assertSame(200, $this->request('/meros-api/posts/book', 'test-key')->getStatusCode());
        self::assertSame(403, $this->request('/meros-api/posts/book', 'writer-key')->getStatusCode());
    }

    /**
     * Request logging captures outcomes without credentials or payloads.
     *
     * @return void
     */
    public function test_requests_are_logged_without_sensitive_data(): void {
        $handler = new TestHandler();
        Log::channel('meros-api')->getLogger()->pushHandler($handler);
        $this->request('/meros-api/posts/book?api_key=query-secret');
        $this->request('/meros-api/posts/page', 'test-key');
        $this->request('/meros-api/posts/999', 'test-key');
        $this->request('/meros-api/posts/book', 'test-key');

        $request = Request::create('/meros-api/test-error', 'GET');
        $request->headers->set('Authorization', 'Bearer test-key');
        try {
            (new AuthenticateMerosAPI())->handle($request, function (): void {
                throw new \RuntimeException('sensitive-error-details');
            });
            self::fail('The downstream exception must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('sensitive-error-details', $exception->getMessage());
        }
        $records = array_values(array_filter($handler->getRecords(), fn ($record): bool => $record['message'] === 'Meros API request.'));
        self::assertCount(5, $records);
        self::assertSame([401, 403, 404, 200, 500], array_map(fn ($record): int => $record['context']['status'], $records));
        foreach ($records as $record) {
            self::assertSame(['method', 'path', 'status', 'duration_ms'], array_keys($record['context']));
            self::assertSame('GET', $record['context']['method']);
            self::assertGreaterThanOrEqual(0, $record['context']['duration_ms']);
            $context = json_encode($record['context'], JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('test-key', $context);
            self::assertStringNotContainsString('query-secret', $context);
            self::assertStringNotContainsString('sensitive-error-details', $context);
        }
    }

    /**
     * Listings paginate only accessible posts and inspect each post separately.
     *
     * @return void
     */
    public function test_listing_paginates_and_filters_sensitive_data(): void {
        $response = $this->request('/meros-api/posts/book?per_page=1&page=2', 'test-key');
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['page' => 2, 'per_page' => 1, 'total' => 2, 'total_pages' => 2], $body['pagination']);
        self::assertSame(2, $body['data'][0]['ID']);
        self::assertSame('second', $body['data'][0]['visible']);
        self::assertArrayNotHasKey('hidden', $body['data'][0]);
        self::assertArrayNotHasKey('post_password', $body['data'][0]);
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $all = json_decode($this->request('/meros-api/posts/book', 'test-key')->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['first', 'second'], array_column($all['data'], 'visible'));
        self::assertArrayNotHasKey('_undeclared_secret', $all['data'][0]);
        self::assertSame(400, $this->request('/meros-api/posts/book?per_page=101', 'test-key')->getStatusCode());
        self::assertSame(400, $this->request('/meros-api/posts/book?page=0', 'test-key')->getStatusCode());
        $empty = json_decode($this->request('/meros-api/posts/book?page=999999', 'test-key')->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $empty['data']);
    }

    /**
     * ID routes exclude drafts and password-protected posts.
     *
     * @return void
     */
    public function test_single_post_uses_inspection_and_publication_rules(): void {
        $response = $this->request('/meros-api/posts/1', 'test-key');
        $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('first', $body['visible']);
        self::assertArrayNotHasKey('hidden', $body);
        self::assertArrayNotHasKey('post_password', $body);
        self::assertSame(404, $this->request('/meros-api/posts/3', 'test-key')->getStatusCode());
        self::assertSame(404, $this->request('/meros-api/posts/4', 'test-key')->getStatusCode());
        self::assertSame(404, $this->request('/meros-api/posts/999', 'test-key')->getStatusCode());
    }

    /**
     * Visibility filtering is opt-in to inspect and honors per-container definitions.
     *
     * @return void
     */
    public function test_inspect_and_definition_register_preserve_visibility_rules(): void {
        $visible = PostMetaDefinitions::checkout($this->provider)->forMerosRest($this->container);
        self::assertSame(['visible'], $visible->map(fn (PostMeta $item) => $item->getName())->all());
        $internal = $this->book->inspect(1, true);
        self::assertSame('secret-one', $internal['hidden']);
        self::assertSame('private', $internal['_undeclared_secret']);
        $filtered = $this->book->inspect(1, true, true);
        self::assertArrayNotHasKey('hidden', $filtered);
        self::assertArrayNotHasKey('_undeclared_secret', $filtered);
    }

    /**
     * Raw form metadata is normalized in both API routes and internal inspection.
     *
     * @return void
     */
    public function test_form_metadata_is_exposed_without_containers_and_normalized(): void {
        $host = PostTypes::checkout($this->provider)->makeFrom(APIFormHost::class);
        $db = Model::getConnectionResolver()->connection();
        $db->table('posts')->where('ID', 1)->update(['post_type' => 'api-form-host']);
        $db->table('postmeta')->insert([
            ['post_id' => 1, 'meta_key' => '_meros_form_structure', 'meta_value' => serialize(['rows' => ['first']])],
            ['post_id' => 1, 'meta_key' => '__meros_form_structure', 'meta_value' => serialize(['rows' => ['legacy']])],
            ['post_id' => 1, 'meta_key' => '__meros_form_settings', 'meta_value' => serialize(['submit_button_text' => 'Send'])],
            ['post_id' => 1, 'meta_key' => '__meros_form_actions', 'meta_value' => serialize(['form_actions' => [
                ['action' => 'send-email', '__form_data' => '{"action_label":"Notify"}'],
            ]])],
        ]);
        WordPressState::$options['meros_theme_settings']['meros_api_keys_configuration'][0]['meros_api_key_scopes'] = ['read_api-form-host'];

        $single = json_decode($this->request('/meros-api/posts/1', 'test-key')->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $listing = json_decode($this->request('/meros-api/posts/api-form-host', 'test-key')->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($single, $listing['data'][0]);
        self::assertSame(['rows' => ['first']], $single['form_structure']);
        self::assertSame(['submit_button_text' => 'Send'], $single['form_settings']);
        self::assertSame([['action' => 'send-email', 'action_label' => 'Notify']], $single['form_actions']);
        self::assertArrayNotHasKey('_undeclared_secret', $single);
        $internal = $host->inspect(1, true);
        foreach (['_meros_form_structure', '__meros_form_structure', '__meros_form_settings', '__meros_form_actions'] as $alias) {
            self::assertArrayNotHasKey($alias, $single);
            self::assertArrayNotHasKey($alias, $internal);
        }
        self::assertSame($single['form_structure'], $host->getFormStructure(1, true));
    }

    /**
     * Newly added action rows do not prevent unrelated form metadata from loading.
     *
     * @return void
     */
    public function test_unconfigured_action_rows_do_not_break_form_inspection(): void {
        $host = PostTypes::checkout($this->provider)->makeFrom(APIFormHost::class);
        $db = Model::getConnectionResolver()->connection();
        $db->table('posts')->where('ID', 1)->update(['post_type' => $host->getHandle()]);
        $db->table('postmeta')->insert([
            ['post_id' => 1, 'meta_key' => '_meros_form_structure', 'meta_value' => serialize(['rows' => []])],
            ['post_id' => 1, 'meta_key' => '_meros_form_actions', 'meta_value' => serialize(['form_actions' => [
                ['action' => 'send_an_email', 'action_unique_id' => 'pending', '__form_data' => ''],
                ['action' => 'send_an_email', 'action_unique_id' => 'whitespace', '__form_data' => '   '],
                ['action' => 'send_an_email', 'action_unique_id' => 'configured', '__form_data' => '{"email_subject_value":"Configured"}'],
            ]])],
        ]);
        $actions = $host->getFormActions(1, true);
        self::assertSame([
            ['action' => 'send_an_email', 'action_unique_id' => 'pending'],
            ['action' => 'send_an_email', 'action_unique_id' => 'whitespace'],
            ['action' => 'send_an_email', 'action_unique_id' => 'configured', 'email_subject_value' => 'Configured'],
        ], $actions);
        self::assertSame(['rows' => []], $host->getFormStructure(1, true));
    }

    /**
     * Corrupt non-empty action configurations fail explicitly instead of disappearing.
     *
     * @return void
     */
    public function test_malformed_action_configuration_is_reported_during_inspection(): void {
        $host = PostTypes::checkout($this->provider)->makeFrom(APIFormHost::class);
        $db = Model::getConnectionResolver()->connection();
        $db->table('posts')->where('ID', 1)->update(['post_type' => $host->getHandle()]);
        $db->table('postmeta')->insert([
            'post_id' => 1,
            'meta_key' => '_meros_form_actions',
            'meta_value' => serialize(['form_actions' => [['action' => 'send_an_email', '__form_data' => '{invalid']]]),
        ]);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid configuration for form action: send_an_email.');
        $host->getFormActions(1, true);
    }

    /**
     * Normalizing container-backed settings and actions does not reveal hidden fields.
     *
     * @return void
     */
    public function test_normalized_form_containers_honor_api_visibility(): void {
        $host = PostTypes::checkout($this->provider)->makeFrom(APIFormHost::class);
        $host->meta(function (PostMetaContainer $container): void {
            $container->name('form_host_settings');
            $container->add('string', fn (PostMeta $item) => $item->name('submit_button_text'));
            $container->add('string', fn (PostMeta $item) => $item->name('secret')->showInMerosRest(false));
        });
        $host->meta(function (PostMetaContainer $container): void {
            $container->name('form_actions');
            $container->add('array', fn (PostMeta $item) => $item->name('form_actions')->showInMerosRest(false));
        });
        $db = Model::getConnectionResolver()->connection();
        $db->table('posts')->where('ID', 1)->update(['post_type' => 'api-form-host']);
        $db->table('postmeta')->insert([
            ['post_id' => 1, 'meta_key' => '_meros_form_host_settings', 'meta_value' => serialize(['submit_button_text' => 'Send', 'secret' => 'private'])],
            ['post_id' => 1, 'meta_key' => '_meros_form_actions', 'meta_value' => serialize(['form_actions' => [['action' => 'private-action']]])],
            ['post_id' => 1, 'meta_key' => '__meros_form_structure', 'meta_value' => serialize(['rows' => []])],
        ]);
        $filtered = $host->inspect(1, true, true);
        self::assertSame(['submit_button_text' => 'Send'], $filtered['form_settings']);
        self::assertSame(['rows' => []], $filtered['form_structure']);
        self::assertSame([], $filtered['form_actions']);
        self::assertArrayNotHasKey('_meros_form_host_settings', $filtered);
        $internal = $host->inspect(1, true);
        self::assertSame('private', $internal['form_settings']['secret']);
        self::assertSame([['action' => 'private-action']], $internal['form_actions']);
    }

    /**
     * Dispatches a request through the registered route and middleware.
     *
     * @param string $uri The request URI.
     * @param string|null $key The optional bearer key.
     * @param string $method The HTTP method.
     * @param string|null $body The raw JSON body.
     * @return Response
     */
    private function request(string $uri, ?string $key = null, string $method = 'GET', ?string $body = null): Response {
        $request = Request::create($uri, $method, [], [], [], $body === null ? [] : ['CONTENT_TYPE' => 'application/json'], $body);
        if ($key !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $key);
        }
        $this->app->instance('request', $request);
        return $this->app['router']->dispatch($request);
    }

    /**
     * Gives the configured test key a write-only scope.
     *
     * @param string $type The post type handle.
     * @return void
     */
    private function allowWrites(string $type): void {
        WordPressState::$options['meros_theme_settings']['meros_api_keys_configuration'][0]['meros_api_key_scopes'] = ['write_' . $type];
    }
}

final class APITwoPositionField extends Text {
    protected static int $occupiesRowPositions = 2;

    /**
     * Configures a distinct field type for row-width testing.
     *
     * @return void
     */
    protected function configure(): void {
        parent::configure();
        $this->type('api-two-position');
    }
}

class APIFormHost extends PostType implements FormHost {
    use UsesForms;

    /**
     * Configures a form host without admin-only metadata containers.
     *
     * @return void
     */
    protected function configure(): void {
        $this->handle('api-form-host');
        $this->hasForm();
    }
}

final class APIMultipleTemplateHost extends PostType implements FormHost {
    use UsesForms;

    /**
     * Declares two templates with different component permissions.
     *
     * @return void
     */
    protected function configure(): void {
        $this->handle('api-multiple-template-host');
        $template = fn (\MM\Meros\Contracts\Features\Components\Form $form) => $form->field('text', ['name' => 'template_field', 'label' => 'Original label']);
        $this->hasForm()
            ->withTemplate('Restricted', $template, [['action' => 'inherited']], [
                'allow_add_components' => true,
                'allow_edit_field_properties' => false,
                'allow_remove_components' => false,
                'allow_move_components' => false,
                'allow_actions_overrides' => false,
                'allow_edit_submit_button_text' => false,
            ])
            ->withTemplate('No Additions', $template, [], ['allow_add_components' => false, 'allow_edit_form_title' => false]);
    }
}

final class APIPayloadTemplateHost extends PostType implements FormHost {
    use UsesForms;

    /**
     * Declares a template action that can be combined with post-specific actions.
     *
     * @return void
     */
    protected function configure(): void {
        $this->handle('api-payload-template-host');
        $this->hasForm()->withTemplate('Inherited', fn (\MM\Meros\Contracts\Features\Components\Form $form) => $form, [[
            'action' => 'api_payload_action',
            'action_unique_id' => 'inherited',
            'message_value' => 'Template message',
            'error_behaviour' => 'stop_and_show_error',
        ]]);
    }
}

final class APIPayloadAction extends FlowAction {
    public static array $inputs = [];

    /**
     * Configures an input without sending email or invoking external services.
     *
     * @return void
     */
    protected function configure(): void {
        $this->name('api_payload_action');
        $this->addInput('message', 'string', required: true, outsideRepeater: true);
    }

    /**
     * Captures the parsed input for the integration assertions.
     *
     * @param array $input The validated action input.
     * @return FlowActionResponse
     */
    public function run(array $input): FlowActionResponse {
        self::$inputs[] = $input;
        return new FlowActionResponse($input);
    }
}

final class APIWriteState {
    public static bool $failMeta = false;
}

class APILockedFormHost extends PostType implements FormHost {
    use UsesForms;

    /**
     * Configures a single template with immutable actions.
     *
     * @return void
     */
    protected function configure(): void {
        $this->handle('api-locked-form-host');
        $this->hasForm()->withTemplate('Locked', fn (\MM\Meros\Contracts\Features\Components\Form $form) => $form, [], ['allow_actions_overrides' => false]);
    }
}
}

namespace MM\Meros\Contracts\Features\Content {
    if (!function_exists(__NAMESPACE__ . '\\get_object_taxonomies')) {
        function get_object_taxonomies(string $handle): array { return []; }
    }
}

namespace MM\Meros\Contracts\Features\Data {
    if (!function_exists(__NAMESPACE__ . '\\get_post_meta')) {
        function get_post_meta(int $postId, string $key, bool $single): array {
            $value = \MM\Meros\App\Models\PostMeta::where('post_id', $postId)->where('meta_key', $key)->value('meta_value');
            if ($value !== null) {
                return unserialize($value, ['allowed_classes' => false]);
            }
            return \MM\Meros\Tests\Unit\MerosAPITest::$meta[$postId] ?? [];
        }
    }
}

namespace MM\Meros\Contracts\Features\Content\Concerns {
    /**
     * Encodes normalized action configuration for the editor.
     *
     * @param mixed $value The configuration.
     * @return string
     */
    function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }

    /**
     * Writes form selection and action metadata to the isolated database.
     *
     * @param int $postId The post ID.
     * @param string $key The metadata key.
     * @param mixed $value The metadata value.
     * @return bool
     */
    function update_post_meta(int $postId, string $key, mixed $value): bool {
        return \MM\Meros\Support\update_post_meta($postId, $key, $value);
    }

    /**
     * Removes form metadata from the isolated database.
     *
     * @param int $postId The post ID.
     * @param string $key The metadata key.
     * @return bool
     */
    function delete_post_meta(int $postId, string $key): bool {
        return \MM\Meros\Support\delete_post_meta($postId, $key);
    }

    /**
     * Provides the isolated equivalent of WordPress input slashing.
     *
     * @param mixed $value The value to slash.
     * @return mixed
     */
    function wp_slash(mixed $value): mixed { return $value; }

    /**
     * Reads form metadata from the isolated test database.
     *
     * @param int $postId The post ID.
     * @param string $key The storage key.
     * @param bool $single Whether to return a single value.
     * @return mixed
     */
    function get_post_meta(int $postId, string $key, bool $single): mixed {
        $value = \MM\Meros\App\Models\PostMeta::where('post_id', $postId)->where('meta_key', $key)->value('meta_value');
        return $value === null ? '' : unserialize($value, ['allowed_classes' => false]);
    }

    /**
     * Checks for metadata in the isolated test database.
     *
     * @param string $type The object type.
     * @param int $postId The post ID.
     * @param string $key The storage key.
     * @return bool
     */
    function metadata_exists(string $type, int $postId, string $key): bool {
        return \MM\Meros\App\Models\PostMeta::where('post_id', $postId)->where('meta_key', $key)->exists();
    }
}

namespace MM\Meros\Support {
    use Illuminate\Database\Eloquent\Model;
    use MM\Meros\Tests\Unit\APIWriteState;

    /**
     * Returns the isolated admin URL used during component initialization.
     *
     * @param string $path The admin path.
     * @return string
     */
    function admin_url(string $path): string { return 'https://meros.test/wp-admin/' . $path; }

    /**
     * API component definitions are initialized without a WordPress user session.
     *
     * @return bool
     */
    function is_user_logged_in(): bool { return false; }

    /**
     * Identifies WordPress error results.
     *
     * @param mixed $value The result.
     * @return bool
     */
    function is_wp_error(mixed $value): bool { return $value instanceof \WP_Error; }

    /**
     * Post caches are not used by the isolated database.
     *
     * @param int $postId The post ID.
     * @return void
     */
    function clean_post_cache(int $postId): void {}

    /**
     * Term caches are not used by the isolated database.
     *
     * @param int $postId The post ID.
     * @param string $postType The post type.
     * @return void
     */
    function clean_object_term_cache(int $postId, string $postType): void {}

    /**
     * Inserts a post using the isolated WordPress database.
     *
     * @param array $data The post properties.
     * @param bool $error Whether to return WordPress errors.
     * @return int
     */
    function wp_insert_post(array $data, bool $error): int {
        return Model::getConnectionResolver()->connection()->table('posts')->insertGetId(array_merge([
            'post_title' => '', 'post_content' => '', 'post_excerpt' => '', 'post_name' => '', 'post_password' => '',
        ], $data));
    }

    /**
     * Updates the specified post in the isolated database.
     *
     * @param array $data The partial post properties.
     * @param bool $error Whether to return WordPress errors.
     * @return int
     */
    function wp_update_post(array $data, bool $error): int {
        $id = $data['ID'];
        unset($data['ID']);
        if ($data !== []) {
            Model::getConnectionResolver()->connection()->table('posts')->where('ID', $id)->update($data);
        }
        return $id;
    }

    /**
     * Writes a serialized container value or simulates a storage failure.
     *
     * @param int $postId The post ID.
     * @param string $key The storage key.
     * @param mixed $value The metadata value.
     * @return bool
     */
    function update_post_meta(int $postId, string $key, mixed $value): bool {
        if (APIWriteState::$failMeta) {
            return false;
        }
        Model::getConnectionResolver()->connection()->table('postmeta')->updateOrInsert(
            ['post_id' => $postId, 'meta_key' => $key], ['meta_value' => serialize($value)]
        );
        return true;
    }

    /**
     * Reads a serialized test container value.
     *
     * @param int $postId The post ID.
     * @param string $key The storage key.
     * @param bool $single Whether to return one value.
     * @return mixed
     */
    function get_post_meta(int $postId, string $key, bool $single): mixed {
        $value = Model::getConnectionResolver()->connection()->table('postmeta')->where('post_id', $postId)->where('meta_key', $key)->value('meta_value');
        return $value === null ? '' : unserialize($value, ['allowed_classes' => false]);
    }

    /**
     * Removes a legacy storage alias.
     *
     * @param int $postId The post ID.
     * @param string $key The metadata key.
     * @return bool
     */
    function delete_post_meta(int $postId, string $key): bool {
        Model::getConnectionResolver()->connection()->table('postmeta')->where('post_id', $postId)->where('meta_key', $key)->delete();
        return true;
    }

    /**
     * Provides the test equivalent of WordPress's input slashing.
     *
     * @param mixed $value The input value.
     * @return mixed
     */
    function wp_slash(mixed $value): mixed { return $value; }

    /**
     * These fixtures do not register additional WordPress metadata sanitizers.
     *
     * @param string $key The metadata key.
     * @param mixed $value The value.
     * @param string $objectType The object kind.
     * @param string $subtype The post type.
     * @return mixed
     */
    function sanitize_meta(string $key, mixed $value, string $objectType, string $subtype): mixed { return $value; }

    /**
     * Checks for a taxonomy in the test database.
     *
     * @param string $taxonomy The taxonomy handle.
     * @return bool
     */
    function taxonomy_exists(string $taxonomy): bool {
        return Model::getConnectionResolver()->connection()->table('term_taxonomy')->where('taxonomy', $taxonomy)->exists();
    }

    /**
     * Resolves a term only within its specified taxonomy.
     *
     * @param int $id The term ID.
     * @param string $taxonomy The taxonomy handle.
     * @return object|null
     */
    function get_term(int $id, string $taxonomy): ?object {
        return Model::getConnectionResolver()->connection()->table('term_taxonomy')->where('term_id', $id)->where('taxonomy', $taxonomy)->first();
    }

    /**
     * Replaces one taxonomy's assignments without modifying other taxonomies.
     *
     * @param int $postId The post ID.
     * @param array $ids Existing term IDs.
     * @param string $taxonomy The taxonomy handle.
     * @param bool $append Whether to append assignments.
     * @return array
     */
    function wp_set_object_terms(int $postId, array $ids, string $taxonomy, bool $append): array {
        $db = Model::getConnectionResolver()->connection();
        $taxonomyIds = $db->table('term_taxonomy')->where('taxonomy', $taxonomy)->pluck('term_taxonomy_id');
        $db->table('term_relationships')->where('object_id', $postId)->whereIn('term_taxonomy_id', $taxonomyIds)->delete();
        foreach ($ids as $id) {
            $taxonomyId = $db->table('term_taxonomy')->where('taxonomy', $taxonomy)->where('term_id', $id)->value('term_taxonomy_id');
            $db->table('term_relationships')->insert(['object_id' => $postId, 'term_taxonomy_id' => $taxonomyId, 'term_order' => 0]);
        }
        return $ids;
    }

    /**
     * Resolves an existing parent post in the isolated database.
     *
     * @param int $id The post ID.
     * @return object|null
     */
    function get_post(int $id): ?object {
        return Model::getConnectionResolver()->connection()->table('posts')->where('ID', $id)->first();
    }
}

namespace MM\Meros\Contracts\Features\Components {
    /**
     * Component inputs in these tests are already unslashed.
     *
     * @param mixed $value The component property.
     * @return mixed
     */
    function wp_unslash(mixed $value): mixed { return $value; }
}
