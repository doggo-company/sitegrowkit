<?php

declare(strict_types=1);

namespace Tests\Unit\StaticExport;

use AgentCms\Core\StaticPublish\PublishFailed;
use AgentCms\Core\StaticPublish\SftpConnection;
use AgentCms\Core\StaticPublish\SftpRemote;
use phpseclib3\Crypt\EC;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeSftp;

/** 接続の守り。本物の SFTP で黙らせる試験は `scripts/static-publish-drill/guard.php` */
final class SftpRemoteTest extends TestCase
{
    private const MISSING = 'NET_SFTP_STATUS_NO_SUCH_FILE: No such file';

    private string $key;

    private FakeSftp $sftp;

    protected function setUp(): void
    {
        $this->key = (string) tempnam(sys_get_temp_dir(), 'sgk-key');
        file_put_contents($this->key, EC::createKey('Ed25519')->toString('OpenSSH'));
        $this->sftp = new FakeSftp;
    }

    protected function tearDown(): void
    {
        unlink($this->key);
    }

    public function test_a_different_host_key_is_refused_before_logging_in(): void
    {
        $this->remote();
        $this->assertContains('login', $this->sftp->calls);

        $this->sftp->calls = [];
        try {
            $this->remote(fingerprint: 'SHA256:'.str_repeat('A', 43));
            $this->fail('違う相手につないだ');
        } catch (PublishFailed $e) {
            $this->assertStringContainsString('ホスト鍵', $e->getMessage());
            $this->assertNotContains('login', $this->sftp->calls);
        }
    }

    /** @return array<string, array{string}> */
    public static function badRoots(): array
    {
        return ['空' => [''], 'いちばん上' => ['/'], '//' => ['//'], '相対' => ['site'], '..' => ['/srv/../etc'], '/.' => ['/.'], '途中の .' => ['/srv/./site']];
    }

    #[DataProvider('badRoots')]
    public function test_a_root_that_could_reach_the_top_is_refused(string $root): void
    {
        $this->expectException(PublishFailed::class);
        $this->expectExceptionMessage('root');
        $this->connection(root: $root);
    }

    public function test_a_root_with_dots_inside_a_name_is_accepted(): void
    {
        $this->assertSame('/srv/example.com/.site', $this->connection(root: '/srv/example.com/.site')->root);
    }

    /** 長さを渡さない get() は、黙った相手を上限より長く待つ */
    public function test_the_time_limit_is_set_and_reads_ask_for_the_exact_length(): void
    {
        $this->sftp->files['/srv/site/a.html'] = '12345';

        $this->assertSame('12345', $this->remote(timeout: 7)->read('a.html'));
        $this->assertContains('setTimeout 7', $this->sftp->calls);
        $this->assertContains('get /srv/site/a.html 5', $this->sftp->calls);
    }

    public function test_missing_and_disconnected_and_denied_are_told_apart(): void
    {
        $remote = $this->remote();
        $this->sftp->error = self::MISSING;
        $this->assertNull($remote->read('none.html'));

        // 切れる前の「無い」が残っていても、切れたことを「無い」と読まない
        $this->sftp->connected = false;
        $this->assertStringContainsString('切れました', $this->failure($remote));

        $this->sftp->connected = true;
        $this->sftp->error = 'NET_SFTP_STATUS_PERMISSION_DENIED: Permission denied';
        $this->assertStringContainsString('断られました', $this->failure($remote));
    }

    private function failure(SftpRemote $remote): string
    {
        try {
            $remote->read('none.html');
        } catch (PublishFailed $e) {
            return $e->getMessage();
        }

        return '失敗しなかった';
    }

    private function remote(?string $fingerprint = null, int $timeout = 30): SftpRemote
    {
        return SftpRemote::connect($this->connection($fingerprint, timeout: $timeout), $this->sftp);
    }

    private function connection(?string $fingerprint = null, string $root = '/srv/site', int $timeout = 30): SftpConnection
    {
        return new SftpConnection('fake.invalid', 22, 'site', $this->key, '', $fingerprint ?? $this->sftp->fingerprint(), $root, timeoutSeconds: $timeout);
    }
}
