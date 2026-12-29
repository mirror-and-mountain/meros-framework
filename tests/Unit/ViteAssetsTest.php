<?php

namespace MM\Meros\Tests\Unit;

use Illuminate\Support\Facades\Blade;
use MM\Meros\Contracts\Provider;
use MM\Meros\Facades\Framework;
use MM\Meros\Foundations\Testing\WordPressState;
use MM\Meros\Support\ViteAssets;
use MM\Meros\Testing\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

final class ViteAssetsTest extends TestCase {
    /**
     * @dataProvider assetLocations
     */
    public function test_renders_theme_and_package_assets(string $location, string $entry): void {
        WordPressState::$theme = $this->directory . '/theme';
        $package = 'vendor/mirror-and-mountain/meros-portal';
        $root = $location === 'theme' ? 'theme' : ($location === 'installed' ? 'theme/' . $package : 'checkouts/meros-portal');
        $assetsPath = ($location === 'theme' ? '' : 'src/') . 'resources/assets/vite/';
        $build = $root . '/' . $assetsPath . 'build';
        $this->writeFile($build . '/.vite/manifest.json', json_encode([
            $entry => ['file' => 'assets/app.js', 'css' => ['assets/app.css']],
        ], JSON_THROW_ON_ERROR));

        if ($location === 'symlinked') {
            $this->files->ensureDirectoryExists($this->directory . '/theme/vendor/mirror-and-mountain');
            symlink($this->directory . '/' . $root, $this->directory . '/theme/' . $package);
        }

        $url = 'https://meros.test/theme/' . ($location === 'theme' ? '' : $package . '/') . $assetsPath . 'build/assets/';
        $html = (new ViteAssets())->render($this->directory . '/' . $root . '/' . $entry, $this->directory . '/' . $build);

        self::assertSame('<link rel="stylesheet" href="' . $url . 'app.css"><script type="module" src="' . $url . 'app.js"></script>', $html);
        self::assertStringNotContainsString($this->directory, $html);
    }

    public static function assetLocations(): array {
        return [
            'theme' => ['theme', 'resources/assets/vite/src/index.js'],
            'installed package' => ['installed', 'src/resources/assets/vite/src/index.js'],
            'symlinked package' => ['symlinked', 'src/resources/assets/vite/src/index.js'],
        ];
    }

    public function test_reused_helper_loads_each_build_manifest(): void {
        WordPressState::$theme = $this->directory . '/theme';
        $assets = new ViteAssets();
        foreach (['first', 'second'] as $name) {
            $build = 'theme/' . $name . '/build';
            $entry = $name . '/src/index.js';
            $this->writeFile($build . '/.vite/manifest.json', json_encode([
                $entry => ['file' => $name . '.js'],
            ], JSON_THROW_ON_ERROR));

            $html = $assets->render($this->directory . '/theme/' . $entry, $this->directory . '/' . $build);

            self::assertSame('<script type="module" src="https://meros.test/theme/' . $name . '/build/' . $name . '.js"></script>', $html);
        }
    }

    public function test_cached_directive_resolves_assets_at_render_time(): void {
        WordPressState::$theme = $this->directory . '/theme';
        $framework = (new ReflectionClass(\MM\Meros\App\Framework::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Provider::class, 'path'))->setValue($framework, WordPressState::$theme . '/src/');
        (new ReflectionProperty(Provider::class, 'defaultPreferences'))->setValue($framework, [
            'vite_assets_path' => 'resources/assets/vite',
        ]);
        Framework::swap($framework);
        $build = 'theme/src/resources/assets/vite/build';
        $manifest = $build . '/.vite/manifest.json';
        $this->writeFile('theme/src/resources/assets/vite/src/index.js', '');
        $this->writeFile($manifest, json_encode([
            'src/resources/assets/vite/src/index.js' => ['file' => 'first.js'],
        ], JSON_THROW_ON_ERROR));
        $this->writeFile('view.blade.php', '@viteAssets("framework")');
        $this->app['view']->addNamespace('vite-test', $this->directory);

        self::assertStringNotContainsString('first.js', Blade::compileString('@viteAssets("framework")'));
        self::assertStringContainsString('/first.js', $this->app['view']->make('vite-test::view')->render());

        $this->writeFile($manifest, json_encode([
            'src/resources/assets/vite/src/index.js' => ['file' => 'second.js'],
        ], JSON_THROW_ON_ERROR));

        self::assertStringContainsString('/second.js', $this->app['view']->make('vite-test::view')->render());
    }

    public function test_missing_entry_fails_instead_of_rendering_an_invalid_script_url(): void {
        WordPressState::$theme = $this->directory . '/theme';
        $build = 'theme/resources/assets/vite/build';
        $this->writeFile($build . '/.vite/manifest.json', '{}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Vite entry [resources/assets/vite/src/index.js] not found');

        (new ViteAssets())->render($this->directory . '/theme/resources/assets/vite/src/index.js', $this->directory . '/' . $build);
    }
}

namespace MM\Meros\Support;

function get_stylesheet_directory_uri(): string {
    return 'https://meros.test/theme';
}
