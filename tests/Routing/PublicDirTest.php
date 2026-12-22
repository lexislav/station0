<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Station0\Bootstrap;

/** Bootstrap::publicDir() / preparePaths(): the web root may be `www/` instead of `public/`. */
final class PublicDirTest extends TestCase
{
    private string $root;
    private mixed $env;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/s0-public-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/writable/cache', 0775, true);
        $this->env = $_ENV['PUBLIC_DIR'] ?? null;
        unset($_ENV['PUBLIC_DIR']);
        putenv('PUBLIC_DIR');
    }

    protected function tearDown(): void
    {
        if ($this->env === null) {
            unset($_ENV['PUBLIC_DIR']);
        } else {
            $_ENV['PUBLIC_DIR'] = $this->env;
        }
        putenv('PUBLIC_DIR');
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function config(array $paths = []): array
    {
        return ['paths' => $paths + [
            'projectRoot' => $this->root,
            'cache'       => $this->root . '/writable/cache',
            'sessions'    => $this->root . '/writable/sessions',
            'logs'        => $this->root . '/writable/logs',
        ]];
    }

    private function frontController(string $dir): void
    {
        @mkdir($this->root . '/' . $dir, 0775, true);
        file_put_contents($this->root . '/' . $dir . '/index.php', '<?php');
    }

    public function testDefaultsToPublicWithoutAnyWebRoot(): void
    {
        self::assertSame($this->root . '/public', Bootstrap::publicDir($this->config()));
    }

    public function testFindsWwwHoldingTheFrontController(): void
    {
        $this->frontController('www');
        self::assertSame($this->root . '/www', Bootstrap::publicDir($this->config()));

        $this->frontController('public');
        self::assertSame($this->root . '/public', Bootstrap::publicDir($this->config()), 'public/ is tried first');
    }

    public function testEnvAndConfigWin(): void
    {
        $this->frontController('public');
        $_ENV['PUBLIC_DIR'] = 'www/';
        self::assertSame($this->root . '/www', Bootstrap::publicDir($this->config()));

        $_ENV['PUBLIC_DIR'] = '/srv/web';
        self::assertSame('/srv/web', Bootstrap::publicDir($this->config()));

        self::assertSame($this->root . '/htdocs', Bootstrap::publicDir($this->config(['public' => 'htdocs'])));
        self::assertSame('/var/www/html', Bootstrap::publicDir($this->config(['public' => '/var/www/html/'])));
    }

    public function testPreparePathsFillsPublicAndKeepsARenamedWebRootRenamed(): void
    {
        $this->frontController('www');
        $config = Bootstrap::preparePaths($this->config());

        self::assertSame($this->root . '/www', $config['paths']['public']);
        self::assertDirectoryExists($this->root . '/writable/logs');
        self::assertDirectoryExists($this->root . '/writable/sessions');
        self::assertDirectoryDoesNotExist($this->root . '/public');
    }

    /** An old config may still name the pre page-local upload folder: ignored, and never touched. */
    public function testPathsUploadsIsIgnored(): void
    {
        $this->frontController('public');
        $uploads = $this->root . '/public/uploads';
        $config  = $this->config(['uploads' => $uploads]);

        self::assertSame($this->root . '/public', Bootstrap::preparePaths($config)['paths']['public']);
        self::assertDirectoryDoesNotExist($uploads);

        mkdir($uploads);
        file_put_contents($uploads . '/old.jpg', 'x');
        Bootstrap::preparePaths($config);
        self::assertFileExists($uploads . '/old.jpg');
    }
}
