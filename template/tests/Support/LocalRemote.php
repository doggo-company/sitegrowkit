<?php

declare(strict_types=1);

namespace Tests\Support;

use AgentCms\Core\StaticPublish\PublishFailed;
use AgentCms\Core\StaticPublish\RemoteFiles;
use AgentCms\Core\StaticPublish\RemoteRefused;
use Closure;
use Illuminate\Filesystem\Filesystem;

/**
 * 手元のフォルダを公開先に見立てる。`$cutAt` 番目の操作で「切れる」。
 *
 * 切れ方は 3 つ: before = 届かない / half = 書きかけが残る / after = 済んだが返事が来ない。
 */
final class LocalRemote implements RemoteFiles
{
    public int $operations = 0;

    /** @var list<string> */
    public array $log = [];

    /** 書き込みの中身を壊す（照合が効いているかの試験用） */
    public ?Closure $corrupt = null;

    /** この操作だけを断る。接続は切れない（権限が無い・容量が無いとき） */
    public ?string $refuse = null;

    private bool $closed = false;

    public function __construct(
        private readonly string $root,
        private readonly ?int $cutAt = null,
        private readonly string $how = 'before',
    ) {}

    public function read(string $path): ?string
    {
        return $this->step("read {$path}", fn (): ?string => is_file($this->at($path)) ? (string) file_get_contents($this->at($path)) : null);
    }

    public function write(string $path, string $bytes): void
    {
        $bytes = $this->corrupt === null ? $bytes : ($this->corrupt)($path, $bytes);
        $put = function (string $part) use ($path): void {
            (new Filesystem)->ensureDirectoryExists(dirname($this->at($path)));
            file_put_contents($this->at($path), $part);
        };
        $this->step("write {$path}", static fn () => $put($bytes), static fn () => $put(substr($bytes, 0, intdiv(strlen($bytes), 2))));
    }

    public function replace(string $from, string $to): void
    {
        $this->step("replace {$to}", function () use ($from, $to): bool {
            (new Filesystem)->ensureDirectoryExists(dirname($this->at($to)));

            return rename($this->at($from), $this->at($to));
        });
    }

    public function delete(string $path): void
    {
        $this->step("delete {$path}", fn (): bool => (is_file($this->at($path)) || is_link($this->at($path))) && unlink($this->at($path)));
    }

    public function link(string $target, string $link): void
    {
        $this->step("link {$link}", fn (): bool => symlink($target, $this->at($link)));
    }

    public function readLink(string $link): ?string
    {
        return $this->step("readLink {$link}", fn (): ?string => match (true) {
            is_link($this->at($link)) => (string) readlink($this->at($link)),
            file_exists($this->at($link)) => throw new PublishFailed("{$link} が実物のフォルダかファイルです"),
            default => null,
        });
    }

    public function names(string $dir): array
    {
        return $this->step("names {$dir}", fn (): array => is_dir($this->at($dir)) ? array_values(array_diff(scandir($this->at($dir)) ?: [], ['.', '..'])) : []);
    }

    public function removeEmptyDir(string $dir): void
    {
        $this->step("removeEmptyDir {$dir}", fn (): bool => is_dir($this->at($dir)) && count(scandir($this->at($dir)) ?: []) === 2 && rmdir($this->at($dir)));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    private function step(string $what, Closure $do, ?Closure $half = null): mixed
    {
        if ($this->closed) {
            throw new PublishFailed('接続が切れています');
        }

        $this->log[] = $what;

        if ($what === $this->refuse) {
            throw new RemoteRefused("断られました（{$what}）");
        }

        if (++$this->operations !== $this->cutAt) {
            return $do();
        }

        $this->closed = true;

        if ($this->how === 'after') {
            $do();
        } elseif ($this->how === 'half' && $half !== null) {
            $half();
        }

        throw new PublishFailed("切れました（{$what}）");
    }

    private function at(string $path): string
    {
        return $this->root.'/'.$path;
    }
}
