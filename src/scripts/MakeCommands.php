<?php

namespace MM\Meros\Scripts;

use MM\Meros\Contracts\Features\Content\PostType;
use MM\Meros\Facades\Content\PostTypes;
use MM\Meros\Support\MerosAPISchemas;

final class MakeCommands {
    /**
     * Regenerates cached Meros API JSON Schemas.
     *
     * ## OPTIONS
     *
     * [<posttypehandle>]
     * : The post type to regenerate.
     *
     * [--all]
     * : Regenerate all exposed post types.
     *
     * ## EXAMPLES
     *
     * wp meros:make schema post
     * wp meros:make schema --all
     *
     * @subcommand schema
     * @when after_wp_load
     * @param array $args Positional arguments.
     * @param array $assoc_args Command options.
     * @return void
     */
    public function schema(array $args, array $assoc_args): void {
        if (isset($assoc_args['all']) && $args !== []) {
            \WP_CLI::error('Specify a post type or --all, not both.');
        }

        $types = isset($assoc_args['all']) ? PostTypes::all()->all() : [PostTypes::get($args[0] ?? '', null, false)];

        foreach ($types as $type) {
            if (!($type instanceof PostType) || !$type->isShownInMerosRest()) {
                if (isset($assoc_args['all'])) {
                    continue;
                }

                \WP_CLI::error('Post type not found or excluded from the Meros API.');
            }

            try {
                \WP_CLI::success(app(MerosAPISchemas::class)->publish($type));
            } catch (\Throwable $exception) {
                \WP_CLI::error($exception->getMessage());
            }
        }
    }
}
