<?php

declare(strict_types=1);

namespace AgentCms\Core\StaticPublish;

/** 接続の設定。鍵は**中身ではなく場所**で受け取り、設定にもログにも中身を残さない */
final readonly class SftpConnection
{
    public function __construct(
        public string $host,
        public int $port,
        public string $user,
        public string $keyPath,
        #[\SensitiveParameter] public string $keyPassphrase,
        /** `ssh-keygen -lf` が出す `SHA256:…`。違えばつながない */
        public string $hostFingerprint,
        public string $root,
    ) {
        foreach (['host' => $host, 'user' => $user, 'key_path' => $keyPath, 'host_fingerprint' => $hostFingerprint, 'root' => $root] as $name => $value) {
            if ($value === '') {
                throw new PublishFailed("SFTP の設定 {$name} が空です（AGENTCMS_STATIC_SFTP_*）");
            }
        }

        if ($root[0] !== '/' || trim($root, '/') === '' || str_contains($root, '..')) {
            throw new PublishFailed('SFTP の root は / より下の絶対パスで指定してください');
        }
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port];
    }
}
