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
        $db->statement('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $db->statement('CREATE TABLE wp_terms (term_id INTEGER PRIMARY KEY, name TEXT, slug TEXT, term_group INTEGER)');
        $db->statement('CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT, description TEXT, parent INTEGER, count INTEGER)');
        $db->statement('CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER, term_order INTEGER)');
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
        self::assertSame(401, $this->request('/meros-api/posts/book', 'wrong')->getStatusCode());
        self::assertSame(403, $this->request('/meros-api/posts/page', 'test-key')->getStatusCode());
        self::assertSame(403, $this->request('/meros-api/posts/5', 'test-key')->getStatusCode());
        self::assertSame(404, $this->request('/meros-api/posts/unknown', 'test-key')->getStatusCode());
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
     * @return Response
     */
    private function request(string $uri, ?string $key = null): Response {
        $request = Request::create($uri, 'GET');
        if ($key !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $key);
        }
        $this->app->instance('request', $request);
        return $this->app['router']->dispatch($request);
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
}

namespace MM\Meros\Contracts\Features\Content {
    if (!function_exists(__NAMESPACE__ . '\\get_object_taxonomies')) {
        function get_object_taxonomies(string $handle): array { return []; }
    }
}

namespace MM\Meros\Contracts\Features\Data {
    if (!function_exists(__NAMESPACE__ . '\\get_post_meta')) {
        function get_post_meta(int $postId, string $key, bool $single): array {
            return \MM\Meros\Tests\Unit\MerosAPITest::$meta[$postId] ?? [];
        }
    }
}

namespace MM\Meros\Contracts\Features\Content\Concerns {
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
