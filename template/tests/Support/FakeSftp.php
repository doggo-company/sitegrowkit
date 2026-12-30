<?php

declare(strict_types=1);

namespace Tests\Support;

use phpseclib3\Crypt\EC;
use phpseclib3\Net\SFTP;

/** つながずに返事だけを決められる SFTP。`SftpRemote` が返事をどう読み分けるかの試験用 */
final class FakeSftp extends SFTP
{
    public readonly string $hostKey;

    public bool $connected = true;

    public string $error = '';

    /** @var array<string, string> 絶対パス => 中身 */
    public array $files = [];

    /** 読み取りで、大きさの確認より短い中身を返す */
    public bool $cutsReadsShort = false;

    /** @var list<string> 実物のフォルダ（絶対パス） */
    public array $dirs = [];

    /** @var list<string> */
    public array $calls = [];

    public function __construct()
    {
        parent::__construct('fake.invalid');
        $this->hostKey = EC::createKey('Ed25519')->getPublicKey()->toString('OpenSSH', ['comment' => '']);
    }

    public function __destruct() {}

    public function fingerprint(): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', (string) base64_decode(explode(' ', $this->hostKey)[1], true), true)), '=');
    }

    public function setTimeout($timeout)
    {
        $this->calls[] = "setTimeout {$timeout}";
    }

    public function getServerPublicHostKey()
    {
        return $this->hostKey;
    }

    public function login($username, ...$args)
    {
        $this->calls[] = 'login';

        return true;
    }

    public function stat($filename)
    {
        return isset($this->files[$filename]) ? ['size' => strlen($this->files[$filename])] : false;
    }

    public function get($remote_file, $local_file = false, $offset = 0, $length = -1, $progressCallback = null)
    {
        $this->calls[] = "get {$remote_file} {$length}";

        $bytes = $this->files[$remote_file] ?? false;

        return $this->cutsReadsShort && is_string($bytes) ? substr($bytes, 0, -1) : $bytes;
    }

    public function lstat($filename)
    {
        return in_array($filename, $this->dirs, true) ? ['size' => 0, 'type' => 2] : false; // 2 = フォルダ
    }

    public function readlink($link)
    {
        return false;
    }

    public function mkdir($dir, $mode = -1, $recursive = false)
    {
        $this->calls[] = "mkdir {$dir}";

        return true;
    }

    public function posix_rename($oldname, $newname)
    {
        $this->calls[] = "posix_rename {$oldname} {$newname}";

        return true;
    }

    public function isConnected($level = 0)
    {
        return $this->connected;
    }

    public function getLastSFTPError()
    {
        return $this->error;
    }
}
