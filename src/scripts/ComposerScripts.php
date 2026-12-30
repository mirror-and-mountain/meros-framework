<?php

namespace MM\Meros\Scripts;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Script\Event;

class ComposerScripts {
    private static string $wordpressRoot = '';
    private static string $projectRoot = '';
    private static string $vendorRoot = '';
    private static string $frameworkRoot = '';

    private static function initialise(Composer $composer, IOInterface $io): void {
        self::$vendorRoot = realpath($composer->getConfig()->get('vendor-dir'));
        self::$projectRoot = realpath(dirname(self::$vendorRoot));
        self::$frameworkRoot = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src');

        $runningInMeros = getenv('MEROS_ENVIRONMENT') === 'true';
        if ($runningInMeros) {
            self::$wordpressRoot = realpath(dirname(self::$projectRoot, 3));
        }

        if (!is_dir(self::$vendorRoot) ||
            !is_dir(self::$projectRoot) ||
            !is_dir(self::$frameworkRoot)) {
            $io->write('<error>Cannot load meros dependencies. Aborting.</error>');
            exit(1);
        }
    }

    public static function postCreateProjectCmd(Event $event): void {
        $io = $event->getIO();
        $io->write('<info>Welcome to Meros!</info>');
        $io->write('Run ./.devcontainer/setup.sh from the project directory before starting the Dev Container.');
    }

    /**
     * Handles the post-autoload-dump event for Composer, setting up the local environment when WordPress isn't installed yet.
     *
     * @param Event $event
     *
     * @return void
     */
    public static function postAutoloadDump(Event $event): void {
        $composer = $event->getComposer();
        $io = $event->getIO();

        self::initialise($composer, $io);
        $runningInMeros = getenv('MEROS_ENVIRONMENT') === 'true';

        if ($runningInMeros === false) {
            return;
        }

        $environmentManager = EnvironmentManager::get('local_dev', self::$projectRoot);
        $wordpressInstalled =
            is_dir(self::$wordpressRoot) &&
            is_file(self::$wordpressRoot . DIRECTORY_SEPARATOR . 'wp-config.php');

        // Initialise local environment if WP not installed
        if ($wordpressInstalled === false) {
            self::configureWordpress($io, $environmentManager);
        }

        // Meros packages need no install step: they are discovered from each package's
        // `extra.meros.provider` entry at runtime, as Laravel discovers its own packages.
    }

    /**
     * Installs and configures WordPress in the specified environment.
     *
     * Sets up the Environments configuration file, installs WordPress,
     * and activates the Meros theme.
     *
     * @param IOInterface $io Composer IO interface for output.
     * @param object $environmentManager The environment manager instance.
     *
     * @return void
     */
    private static function configureWordpress(IOInterface $io, object $environmentManager): void {
        $io->write('<comment>Installing & Configuring WordPress...</comment>');

        $status = $environmentManager->create();
        if (! $status) {
            $io->write('<error>Failed to install and configure WordPress: ' . $environmentManager->getError() . '</error>');
        } else {
            $io->write('<info>WordPress installed and configured successfully.</info>');
        }
    }
}
