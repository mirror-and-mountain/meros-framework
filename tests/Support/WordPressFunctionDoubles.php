<?php

namespace MM\Meros\Tests\Support {
    final class WordPressFunctionDoublesState
    {
        public static string $mode = 'api';
    }
}

namespace MM\Meros\Contracts\Features\Content\Concerns {
    use MM\Meros\Tests\Support\WordPressFunctionDoublesState;
    use MM\Meros\Tests\Unit\FormTemplateSelectionState;

    function wp_json_encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    function wp_slash(mixed $value): mixed
    {
        return $value;
    }

    function get_post_meta(int $postId, string $key = '', bool $single = false): mixed
    {
        if (WordPressFunctionDoublesState::$mode === 'forms') {
            return FormTemplateSelectionState::$meta[$postId][$key] ?? '';
        }

        $value = \MM\Meros\App\Models\PostMeta::where('post_id', $postId)->where('meta_key', $key)->value('meta_value');
        return $value === null ? '' : unserialize($value, ['allowed_classes' => false]);
    }

    function update_post_meta(int $postId, string $key, mixed $value): bool
    {
        if (WordPressFunctionDoublesState::$mode === 'forms') {
            FormTemplateSelectionState::$meta[$postId][$key] = $value;
            return true;
        }

        return \MM\Meros\Support\update_post_meta($postId, $key, $value);
    }

    function delete_post_meta(int $postId, string $key): bool
    {
        if (WordPressFunctionDoublesState::$mode === 'forms') {
            unset(FormTemplateSelectionState::$meta[$postId][$key]);
            return true;
        }

        return \MM\Meros\Support\delete_post_meta($postId, $key);
    }

    function metadata_exists(string $type, int $postId, string $key): bool
    {
        if (WordPressFunctionDoublesState::$mode === 'forms') {
            return array_key_exists($key, FormTemplateSelectionState::$meta[$postId] ?? []);
        }

        return \MM\Meros\App\Models\PostMeta::where('post_id', $postId)->where('meta_key', $key)->exists();
    }
}

namespace MM\Meros\Contracts\Features\Content {
    use MM\Meros\Tests\Support\WordPressFunctionDoublesState;

    function get_object_taxonomies(string $handle): array
    {
        if (WordPressFunctionDoublesState::$mode === 'taxonomy-model') {
            return \MM\Meros\Tests\Unit\TaxonomyModelTest::$associatedTaxonomies[$handle] ?? [];
        }

        return [];
    }
}

namespace MM\Meros\Contracts\Features\Components {
    use MM\Meros\Tests\Support\WordPressFunctionDoublesState;

    function wp_unslash(mixed $value): mixed
    {
        if (WordPressFunctionDoublesState::$mode !== 'repeater') {
            return $value;
        }

        return is_array($value) ? array_map(__FUNCTION__, $value) : stripslashes($value);
    }
}

namespace MM\Meros\Support {
    if (!function_exists(__NAMESPACE__ . '\admin_url')) {
        function admin_url(string $path): string
        {
            return 'https://meros.test/wp-admin/' . $path;
        }
    }

    if (!function_exists(__NAMESPACE__ . '\is_user_logged_in')) {
        function is_user_logged_in(): bool
        {
            return false;
        }
    }
}
