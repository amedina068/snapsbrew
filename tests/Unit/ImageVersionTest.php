<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * The status command shows the version of the Docker image. The publish
 * workflow gives the version to the build, the image keeps it in APP_VERSION,
 * and the config reads it. These tests fail when one of the steps is missing.
 */
class ImageVersionTest extends TestCase
{
    public function test_the_config_reads_the_version_of_the_image(): void
    {
        $this->assertSame('1.2.3', $this->versionWith(['APP_VERSION' => '1.2.3']));
    }

    /**
     * docker-compose.image.yml uses SNAPSBREW_VERSION to select the image tag,
     * and the container gets the same .env. The value can be "latest", so the
     * version of the image must win.
     */
    public function test_the_image_tag_of_compose_does_not_replace_the_version_of_the_image(): void
    {
        $this->assertSame('1.2.3', $this->versionWith(['APP_VERSION' => '1.2.3', 'SNAPSBREW_VERSION' => 'latest']));
    }

    public function test_an_install_without_the_image_can_set_its_own_version(): void
    {
        $this->assertSame('1.2.3', $this->versionWith(['SNAPSBREW_VERSION' => '1.2.3']));
        $this->assertSame('dev', $this->versionWith([]));
    }

    public function test_the_image_keeps_the_version_of_the_build(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));
        $stages = preg_split('/^FROM /m', $dockerfile) ?: [];
        $image = (string) end($stages);

        $this->assertMatchesRegularExpression('/^ARG APP_VERSION=dev$/m', $image);
        $this->assertMatchesRegularExpression('/^ENV APP_VERSION=\$\{APP_VERSION\}$/m', $image);
    }

    public function test_the_publish_workflow_gives_the_version_to_the_build(): void
    {
        $workflow = (string) file_get_contents(base_path('.github/workflows/docker-publish.yml'));

        $this->assertMatchesRegularExpression(
            '/^\s+build-args: \|\n\s+APP_VERSION=\$\{\{ steps\.meta\.outputs\.version \}\}$/m',
            $workflow,
        );
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function versionWith(array $variables): ?string
    {
        $names = ['APP_VERSION', 'SNAPSBREW_VERSION'];
        $saved = [];

        foreach ($names as $name) {
            $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null];
            unset($_SERVER[$name], $_ENV[$name]);

            if (isset($variables[$name])) {
                $_SERVER[$name] = $_ENV[$name] = $variables[$name];
            }
        }

        try {
            return (require config_path('snapsbrew.php'))['version'] ?? null;
        } finally {
            foreach ($saved as $name => [$server, $env]) {
                unset($_SERVER[$name], $_ENV[$name]);

                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }

                if ($env !== null) {
                    $_ENV[$name] = $env;
                }
            }
        }
    }
}
